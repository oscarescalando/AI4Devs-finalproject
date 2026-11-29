<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Actions\Results\RecalculateEventResults;
use App\Broadcasting\EventReopened;
use App\Models\Event;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 1 (TQ-037) — Reversibilidad del cierre: pasa un evento
 * `closed` de vuelta a `live` (el estado operable del esquema desde el que
 * se cierra) y fuerza el recálculo SÍNCRONO en la MISMA transacción — al
 * estado live el motor escribe results `provisional` (RecalculateEventResults
 * decide por estado), así el reopen DEJA de mostrar OFICIAL en el instante
 * en que responde, igual que el cierre oficializa al suyo (simetría con
 * CloseEvent, ISSUE-163/TQ-034; INV-07).
 *
 * Guardas: SOLO un evento cerrado puede reabrirse — cualquier otro estado
 * recibe el error accionable con su etiqueta. La autorización es la misma
 * del cierre: `results.publish` (la valida la pantalla del hub, matriz
 * ISSUE-159: organizer/superadmin; official no publica ni reabre).
 *
 * Emisión: `event.reopened` (EventReopened) en sus DOS variantes de canal
 * (ops y pública sin PII) DENTRO de la transacción —
 * ShouldDispatchAfterCommit las retiene hasta el commit (rollback = nada
 * emitido, ADR-013). La pública saca al leaderboard/kiosco del modo
 * OFICIAL sin esperar al sondeo de 15 s.
 */
final readonly class ReopenEvent
{
    /**
     * @return array{status: string, results: int} estado resultante y número
     *                                             de resultados provisionales reescritos
     *
     * @throws ValidationException
     */
    public function __invoke(Event $event): array
    {
        if ($event->status !== 'closed') {
            throw ValidationException::withMessages([
                'event' => __('ui.events.reopen_err_not_closed', ['status' => __('ui.events.status.'.$event->status)]),
            ]);
        }

        $written = DB::transaction(function () use ($event): int {
            $event->forceFill(['status' => 'live'])->save();

            // Síncrono a propósito: el recálculo lee el estado NUEVO (live)
            // y reescribe results como provisional en la MISMA transacción
            // — si revienta, la reapertura revierte completa.
            $written = (new RecalculateEventResults)($event->id);

            $this->announce($event->ulid);

            return $written;
        });

        return ['status' => 'live', 'results' => $written];
    }

    /**
     * Emisión de la reapertura (calco del dual de CloseEvent::announce):
     * variante ops y variante pública con el mismo payload sin PII.
     * ShouldDispatchAfterCommit retiene ambas hasta el commit.
     */
    private function announce(string $eventUlid): void
    {
        $reopenedAtMs = (int) CarbonImmutable::now(config('app.timezone'))->getTimestampMs();

        EventReopened::dispatch(
            eventUlid: $eventUlid,
            reopenedAtMs: $reopenedAtMs,
        );

        EventReopened::dispatch(
            eventUlid: $eventUlid,
            reopenedAtMs: $reopenedAtMs,
            public: true,
        );
    }
}
