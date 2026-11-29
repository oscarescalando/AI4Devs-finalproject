<?php

declare(strict_types=1);

namespace App\Actions\Start;

use App\Models\Entry;
use App\Models\Event;
use App\Support\FormatClock;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-165 (TQ-042, heredada ISSUE-052) — Confirma el check-in de una
 * inscripción: pone `checked_in_at` con el AHORA del servidor (jamás una
 * hora del cliente), sobre el entry del evento indicado por su ULID.
 *
 * Idempotente: re-confirmar una inscripción ya confirmada ACTUALIZA la
 * marca (última confirmación gana) y devuelve éxito con `already` para que
 * la pantalla lo distinga con un toast informativo — el día de carrera un
 * doble clic o una segunda pasada por el arco no puede romper la operación.
 *
 * Guardas de negocio: la inscripción debe existir en el evento y el evento
 * NO puede estar cerrado (su clasificación es oficial: reabrirlo es la vía,
 * ISSUE-077). La respuesta via sin PII: dorsal y nombre público (INV-06).
 */
final readonly class CheckInEntry
{
    /**
     * @return array{ulid: string, bib: int, athlete: string, checked_in: string, already: bool}
     */
    public function __invoke(Event $event, string $entryUlid): array
    {
        /** @var Entry|null $entry */
        $entry = Entry::query()
            ->where('event_id', $event->id)
            ->where('ulid', $entryUlid)
            ->first();

        if ($entry === null) {
            throw ValidationException::withMessages([
                'entry' => __('ui.events.checkin_err_missing'),
            ]);
        }

        if ($event->status === 'closed') {
            throw ValidationException::withMessages([
                'entry' => __('ui.events.checkin_err_closed'),
            ]);
        }

        $already = $entry->checked_in_at !== null;

        $now = CarbonImmutable::now(config('app.timezone'));

        $entry->fill(['checked_in_at' => $now])->save();

        return [
            'ulid' => $entry->ulid,
            'bib' => (int) $entry->bib,
            'athlete' => $this->athlete($entry),
            'checked_in' => FormatClock::timeOfDay($now, $event->timezone),
            'already' => $already,
        ];
    }

    /**
     * Nombre público del atleta (menores con iniciales, INV-06) o el del
     * equipo (XOR, INV-05): lo único que sale en toasts y filas.
     */
    private function athlete(Entry $entry): string
    {
        $entry->loadMissing(['person', 'team']);

        if ($entry->person !== null) {
            return $entry->person->publicName();
        }

        return $entry->team->name ?? '';
    }
}
