<?php

declare(strict_types=1);

namespace App\Actions\Ops;

use App\Models\Event;
use App\Models\Result;
use App\Models\TimingMark;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

/**
 * Métricas de operación del evento (RNF-24, TQ-053): números REALES
 * derivados del sistema para el panel del operador del día de carrera.
 * Cero cálculo en pantalla (ADR-011): todo sale de aquí.
 *
 *  - marks_last_1h / marks_last_24h: llegadas registradas en la ventana.
 *  - last_mark_age: segundos desde la marca más reciente (null sin marcas):
 *    el pulso del cronometraje — si crece con la carrera abierta, algo pasa.
 *  - recalc_pending: inscripciones con marca SIN fila en `results` — el
 *    motor va por detrás (la señal de "resultados desactualizados").
 *  - queue_depth: profundidad de la cola por defecto (global, no del
 *    evento: broadcast y recálculo comparten la infraestructura).
 */
final readonly class GetOpsMetrics
{
    /**
     * @return array{marks_last_1h: int, marks_last_24h: int, last_mark_age: int|null, recalc_pending: int, queue_depth: int}
     */
    public function __invoke(Event $event): array
    {
        $last1h = TimingMark::query()
            ->where('event_id', $event->id)
            ->where('captured_at', '>=', now()->subHour())
            ->count();

        $last24h = TimingMark::query()
            ->where('event_id', $event->id)
            ->where('captured_at', '>=', now()->subDay())
            ->count();

        $last = TimingMark::query()
            ->where('event_id', $event->id)
            ->max('captured_at');

        $lastAge = null;

        if (is_string($last) && $last !== '') {
            // captured_at se escribe en la zona del evento; se interpreta igual.
            $lastAge = max(0, (int) round(now()->diffInSeconds(CarbonImmutable::parse($last))));
        }

        $recalcPending = (int) TimingMark::query()
            ->where('event_id', $event->id)
            ->whereNotIn('entry_id', Result::query()->select('entry_id'))
            ->selectRaw('COUNT(DISTINCT entry_id) AS pending')
            ->value('pending');

        return [
            'marks_last_1h' => $last1h,
            'marks_last_24h' => $last24h,
            'last_mark_age' => $lastAge,
            'recalc_pending' => $recalcPending,
            'queue_depth' => (int) Queue::size(),
        ];
    }
}
