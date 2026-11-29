<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\BibRange;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Crea un evento con sus carreras en la MISMA transacción (TQ-025/ISSUE-160):
 * el evento nace con el estado inicial del esquema (events.status DEFAULT
 * 'live') — el selector de estado solo existe al editar. La validación vive
 * en el servidor y es la única fuente de verdad; la UI la pinta bajo el
 * campo. Sin borrado: los eventos se cierran, no se eliminan (DEFER de
 * TQ-025: con inscripciones rompe las FK restrict).
 */
final readonly class CreateEvent
{
    /**
     * Carreras: el esquema real (2026_11_24_000002) solo tiene `name` (50) —
     * la distancia y el tipo viajan dentro del nombre («21K», «Trail 12K»,
     * «OCR 8K»), sin columnas propias.
     */
    private const RACE_RULES = [
        'races' => ['nullable', 'array'],
        'races.*.id' => ['nullable'],
        'races.*.name' => ['required', 'string', 'max:50', 'distinct'],
        // Bloque de dorsales por carrera (RF-29, TQ-055): ambos o ninguno.
        'races.*.bib_from' => ['nullable', 'integer', 'min:1', 'max:99999', 'required_with:races.*.bib_to'],
        'races.*.bib_to' => ['nullable', 'integer', 'min:1', 'max:99999', 'required_with:races.*.bib_from'],
    ];

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function __invoke(array $data): Event
    {
        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:150', 'unique:events,name'],
            'slug' => [
                'required',
                'string',
                'max:150',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                'unique:events,slug',
            ],
            'date' => ['required', 'date'],
            'timezone' => ['sometimes', 'string', 'max:64', 'timezone'],
            ...self::RACE_RULES,
        ])->validate();

        return DB::transaction(function () use ($validated): Event {
            $event = Event::query()->create([
                'name' => trim((string) $validated['name']),
                'slug' => trim((string) $validated['slug']),
                'date' => $validated['date'],
                // Sin estado en el alta: aplica el default del esquema.
                'timezone' => $validated['timezone'] ?? 'America/Caracas',
            ]);

            foreach ($this->raceRows($validated) as $row) {
                $race = $event->races()->create(['name' => $row['name']]);

                if ($row['bib_from'] !== null && $row['bib_to'] !== null) {
                    BibRange::query()->create([
                        'race_id' => $race->id,
                        'bib_from' => $row['bib_from'],
                        'bib_to' => $row['bib_to'],
                    ]);
                }
            }

            return $event;
        });
    }

    /**
     * Filas de carrera normalizadas (trim, sin filas vacías) con su bloque
     * de dorsales opcional (RF-29, TQ-055): ambos o ninguno y desde <= hasta.
     *
     * @param  array<string, mixed>  $validated
     * @return list<array{name: string, bib_from: int|null, bib_to: int|null}>
     */
    private function raceRows(array $validated): array
    {
        $rows = [];
        foreach (array_is_list($validated['races'] ?? null) ? $validated['races'] : [] as $race) {
            if (! is_array($race) || trim((string) ($race['name'] ?? '')) === '') {
                continue;
            }

            $rows[] = [
                'name' => trim((string) $race['name']),
                'bib_from' => isset($race['bib_from']) && is_scalar($race['bib_from']) ? (int) $race['bib_from'] : null,
                'bib_to' => isset($race['bib_to']) && is_scalar($race['bib_to']) ? (int) $race['bib_to'] : null,
            ];
        }

        foreach ($rows as $row) {
            if ($row['bib_from'] !== null && $row['bib_to'] !== null && $row['bib_from'] > $row['bib_to']) {
                throw ValidationException::withMessages([
                    'races' => __('ui.events.race_err_bib_order', ['race' => $row['name']]),
                ]);
            }
        }

        return $rows;
    }
}
