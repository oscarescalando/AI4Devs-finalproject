<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\BibRange;
use App\Models\Event;
use App\Models\Race;
use App\Support\Ui\EventStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Actualiza un evento y sincroniza sus carreras en la MISMA transacción
 * (TQ-025/ISSUE-160): upsert por id (nombre), alta de las nuevas y baja de
 * las retiradas SOLO si no tienen inscripciones (ni oleadas: sus FK son
 * restrict) — si tienen, error de negocio claro y ningún cambio persistido.
 * Resuelve por ULID público (ADR-015) y valida en el servidor.
 */
final readonly class UpdateEvent
{
    private const RACE_RULES = [
        'races' => ['nullable', 'array'],
        // El id debe tener regla para SOBREVIVIR a validate() (validated()
        // descarta subclaves sin regla): sin él, la fila se trataría como
        // nueva y la carrera se recrearía con otro id (bug preexistente
        // destapado por TQ-055).
        'races.*.id' => ['nullable'],
        'races.*.name' => ['required', 'string', 'max:50', 'distinct'],
        // Bloque de dorsales por carrera (RF-29, TQ-055): ambos o ninguno;
        // desde <= hasta se comprueba tras la validación con las parejas.
        'races.*.bib_from' => ['nullable', 'integer', 'min:1', 'max:99999', 'required_with:races.*.bib_to'],
        'races.*.bib_to' => ['nullable', 'integer', 'min:1', 'max:99999', 'required_with:races.*.bib_from'],
    ];

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function __invoke(string $ulid, array $data): Event
    {
        $event = Event::query()
            ->with('races')
            ->where('ulid', $ulid)
            ->firstOrFail();

        $validated = Validator::make($data, [
            'name' => [
                'required',
                'string',
                'max:150',
                Rule::unique('events', 'name')->ignore($event->id),
            ],
            'slug' => [
                'required',
                'string',
                'max:150',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('events', 'slug')->ignore($event->id),
            ],
            'date' => ['required', 'date'],
            'status' => ['required', 'string', Rule::in(EventStatus::STATUSES)],
            ...self::RACE_RULES,
        ])->validate();

        return DB::transaction(function () use ($event, $validated): Event {
            $event->update([
                'name' => trim((string) $validated['name']),
                'slug' => trim((string) $validated['slug']),
                'date' => $validated['date'],
                'status' => (string) $validated['status'],
            ]);

            $this->syncRaces($event, $this->raceRows($validated));

            return $event->refresh();
        });
    }

    /**
     * Sincroniza las carreras del formulario contra la base: las filas con id
     * se renombran (si el id pertenece al evento), las nuevas se crean y las
     * ausentes se eliminan solo cuando nadie las referencia.
     *
     * @param  list<array{id: string|null, name: string, bib_from: int|null, bib_to: int|null}>  $rows
     */
    private function syncRaces(Event $event, array $rows): void
    {
        /** @var Collection<int, Race> $originals */
        $originals = $event->races->keyBy('id');

        $keptIds = [];
        foreach ($rows as $row) {
            $name = trim((string) $row['name']);
            $rawId = $row['id'];
            $id = ($rawId !== null && $rawId !== '') ? (int) $rawId : null;

            if ($id !== null && $originals->has($id)) {
                $race = $originals->get($id);
                $race?->update(['name' => $name]);
                $this->syncRange($race, $row['bib_from'], $row['bib_to']);
                $keptIds[] = $id;

                continue;
            }

            $race = $event->races()->create(['name' => $name]);
            $this->syncRange($race, $row['bib_from'], $row['bib_to']);
        }

        foreach ($originals as $race) {
            if (in_array($race->id, $keptIds, true)) {
                continue;
            }

            if ($race->entries()->exists()) {
                throw ValidationException::withMessages([
                    'races' => 'La carrera «'.$race->name.'» tiene inscripciones: no se puede retirar del evento.',
                ]);
            }

            if ($race->waves()->exists()) {
                throw ValidationException::withMessages([
                    'races' => 'La carrera «'.$race->name.'» tiene oleadas configuradas: retira sus oleadas primero.',
                ]);
            }

            $race->delete();
        }
    }

    /**
     * Filas de carrera del payload validado, sin filas que no sean arrays.
     *
     * @param  array<string, mixed>  $validated
     * @return list<array{id: string|null, name: string, bib_from: int|null, bib_to: int|null}>
     */
    private function raceRows(array $validated): array
    {
        $rows = [];
        foreach (array_is_list($validated['races'] ?? null) ? $validated['races'] : [] as $race) {
            if (is_array($race)) {
                $rows[] = [
                    'id' => is_scalar($race['id'] ?? null) ? (string) $race['id'] : null,
                    'name' => (string) ($race['name'] ?? ''),
                    'bib_from' => isset($race['bib_from']) && is_scalar($race['bib_from']) ? (int) $race['bib_from'] : null,
                    'bib_to' => isset($race['bib_to']) && is_scalar($race['bib_to']) ? (int) $race['bib_to'] : null,
                ];
            }
        }

        // Parejas coherentes (la validación no cruza campos con comodines).
        foreach ($rows as $row) {
            if ($row['bib_from'] !== null && $row['bib_to'] !== null && $row['bib_from'] > $row['bib_to']) {
                throw ValidationException::withMessages([
                    'races' => __('ui.events.race_err_bib_order', ['race' => $row['name']]),
                ]);
            }
        }

        return $rows;
    }

    /**
     * Rango de dorsales de la carrera (RF-29, TQ-055): sin pareja → sin
     * rango (vuelta a la secuencia global del evento); con pareja → una
     * fila por carrera (UNIQUE race_id).
     */
    private function syncRange(?Race $race, ?int $from, ?int $to): void
    {
        if ($race === null) {
            return;
        }

        if ($from === null || $to === null) {
            BibRange::query()->where('race_id', $race->id)->delete();

            return;
        }

        BibRange::query()->updateOrCreate(
            ['race_id' => $race->id],
            ['bib_from' => $from, 'bib_to' => $to],
        );
    }
}
