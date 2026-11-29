<?php

declare(strict_types=1);

namespace App\Actions\Start;

use App\Models\Event;
use App\Models\Wave;
use App\Support\EffectiveMarks;
use App\Support\FormatClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * ISSUE-132 (TQ-013, versión mínima F1) — Oleadas del tablero de salidas:
 * ordenadas por hora programada (empate por id), con la real, el estado
 * derivado (Pendiente/Iniciada) y los inscritos como TOTAL de la oleada —
 * withCount sobre todos sus entries, jamás una página (RF-16). Las horas
 * llegan formateadas en la zona del evento (spec/09-ui-estilo.md §8).
 *
 * `is_next` marca la PRIMERA oleada sin salida real: la única que la
 * pantalla habilita para «Marcar salida» (RF-15, ISSUE-133).
 *
 * ISSUE-165 (TQ-042): cada oleada gana Confirmados (entries con
 * `checked_in_at`) y Finalizados (= con llegada EFECTIVA, derivada por
 * EffectiveMarks::firstArrivals: duplicadas y anuladas no suman). Ambos
 * con withCount filtrado sobre TODOS los entries de la oleada (RF-16):
 * la lista paginada de check-in jamás alimenta estos contadores.
 */
final readonly class ListWaveBoard
{
    /**
     * @return list<array{
     *     ulid: string,
     *     name: string,
     *     race: string,
     *     scheduled: string|null,
     *     actual: string|null,
     *     differs: bool,
     *     entries_total: int,
     *     entries_confirmed: int,
     *     entries_finished: int,
     *     status: string,
     *     is_next: bool
     * }>
     */
    public function __invoke(Event $event): array
    {
        // Inscripciones con primera llegada efectiva del evento (MIN de las
        // no anuladas, reasignaciones incluidas): el mismo «finalizado» que
        // consume el motor — las marcas crudas jamás (ISSUE-165).
        /** @var list<int> $arrived */
        $arrived = EffectiveMarks::firstArrivals($event->id)->pluck('entry_id')->all();

        /** @var Collection<int, Wave> $waves */
        $waves = Wave::query()
            ->whereRelation('race', 'event_id', $event->id)
            ->with('race')
            ->withCount('entries')
            ->withCount(['entries as entries_confirmed' => fn (Builder $inner): Builder => $inner
                ->whereNotNull('entries.checked_in_at')])
            ->withCount(['entries as entries_finished' => fn (Builder $inner): Builder => $inner
                ->whereIn('entries.id', $arrived)])
            ->orderBy('scheduled_start_at')
            ->orderBy('id')
            ->get();

        $rows = [];
        $seenPending = false;

        foreach ($waves as $wave) {
            $hasActual = $wave->actual_start_at !== null;
            $differs = $hasActual
                && $wave->scheduled_start_at !== null
                && $wave->actual_start_at->getTimestampMs() !== $wave->scheduled_start_at->getTimestampMs();

            $rows[] = [
                'ulid' => $wave->ulid,
                'name' => $wave->name ?? __('ui.events.start_wave_fallback'),
                'race' => $wave->race->name,
                'scheduled' => $wave->scheduled_start_at !== null
                    ? FormatClock::timeOfDay($wave->scheduled_start_at, $event->timezone)
                    : null,
                'actual' => $hasActual
                    ? FormatClock::timeOfDay($wave->actual_start_at, $event->timezone)
                    : null,
                'differs' => $differs,
                'entries_total' => (int) $wave->entries_count,
                'entries_confirmed' => (int) $wave->getAttribute('entries_confirmed'),
                'entries_finished' => (int) $wave->getAttribute('entries_finished'),
                'status' => $hasActual ? 'started' : 'pending',
                'is_next' => ! $hasActual && ! $seenPending,
            ];

            $seenPending = $seenPending || ! $hasActual;
        }

        return $rows;
    }
}
