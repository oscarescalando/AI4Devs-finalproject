<?php

declare(strict_types=1);

namespace App\Actions\Start;

use App\Models\Entry;
use App\Models\Event;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-165 (TQ-042, heredada ISSUE-052) — Deshace el check-in de una
 * inscripción: anula `checked_in_at` (vuelve a Pendiente). Reversible por
 * diseño: confirmar de nuevo siempre es posible mientras el evento no esté
 * cerrado (su clasificación es oficial: reabrirlo es la vía, ISSUE-077).
 *
 * La anulación exige que haya confirmación previa — desmarcar lo no
 * confirmado es un error de negocio consumible como toast, no una
 * excepción cruda. Respuesta sin PII: dorsal y nombre público (INV-06).
 * La auditoría del ciclo la dan los propios timestamps más `updated_at`
 * (mismo diferido documentado que UndoWaveStart en TQ-013).
 */
final readonly class UncheckInEntry
{
    /**
     * @return array{ulid: string, bib: int, athlete: string}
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

        if ($entry->checked_in_at === null) {
            throw ValidationException::withMessages([
                'entry' => __('ui.events.checkin_err_not_confirmed', ['bib' => (int) $entry->bib]),
            ]);
        }

        $entry->fill(['checked_in_at' => null])->save();

        return [
            'ulid' => $entry->ulid,
            'bib' => (int) $entry->bib,
            'athlete' => $this->athlete($entry),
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
