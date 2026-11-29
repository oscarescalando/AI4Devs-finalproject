<?php

declare(strict_types=1);

namespace App\Actions\Registration\Adjustment;

use App\Actions\Registration\FindEntry;
use App\Jobs\Results\RecalculateEventResultsJob;
use App\Models\EntryAdjustment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 1 (TQ-037) — Borrado FÍSICO de un ajuste por inscripción:
 * no hay baja lógica (no existe tal columna y sobra) porque el motor suma
 * exactamente las filas presentes de entry_adjustments — quitar el ajuste
 * del net ES borrar la fila. Tras el borrado dispara el job de recálculo
 * afterCommit (mismo patrón que CorrectTimingMark, INV-08).
 *
 * Guardas: solo en evento NO cerrado — con la clasificación oficial el net
 * no se toca (reabrir con ReopenEvent para corregir).
 */
final readonly class DeleteAdjustment
{
    /**
     * @return EntryAdjustment la fila eliminada (para el toast de la pantalla)
     *
     * @throws ValidationException
     */
    public function __invoke(string $eventUlid, string $entryUlid, string $adjustmentUlid): EntryAdjustment
    {
        $entry = app(FindEntry::class)($eventUlid, $entryUlid);

        if ($entry === null) {
            throw ValidationException::withMessages([
                'entry' => __('ui.events.adjust_err_missing'),
            ]);
        }

        if ($entry->event->status === 'closed') {
            throw ValidationException::withMessages([
                'entry' => __('ui.events.adjust_err_closed'),
            ]);
        }

        /** @var EntryAdjustment|null $adjustment el ULID se cruza con la inscripción: nunca el de otra. */
        $adjustment = $entry->adjustments()->where('ulid', $adjustmentUlid)->first();

        if ($adjustment === null) {
            throw ValidationException::withMessages([
                'adjustment' => __('ui.events.adjust_err_not_found'),
            ]);
        }

        $event = $entry->event;

        DB::transaction(function () use ($adjustment): void {
            $adjustment->delete(); // fila física: el motor ya no la suma
        });

        // Recalculo tras el commit: el borrado nunca bloquea (INV-08).
        RecalculateEventResultsJob::dispatch($event->id)->afterCommit();

        return $adjustment;
    }
}
