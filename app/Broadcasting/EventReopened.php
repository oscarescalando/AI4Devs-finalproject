<?php

declare(strict_types=1);

namespace App\Broadcasting;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * `event.reopened` (ISSUE-164 fase 1, TQ-037) — el cierre se revirtió:
 * ReopenEvent pasÓ events.status de closed a live y forzó el recálculo
 * síncrono (la clasificación volvió a `provisional`) ANTES de emitir esto.
 *
 * Calco del dual de EventClosed (ISSUE-163) con las reglas de ADR-013:
 *
 * · Persistir antes de emitir: se despacha desde ReopenEvent DESPUÉS de
 *   guardar el estado y reescribir los resultados provisionales.
 * · Cola y afterCommit: implements ShouldBroadcast (el BroadcastEvent va a
 *   la cola `broadcast`) y ShouldDispatchAfterCommit (rollback = nada
 *   emitido).
 * · Canal: DOS variantes. La ops (`$public = false`) va al privado
 *   `event.{ulid}.ops`; la pública (`$public = true`) va al canal ABIERTO
 *   `event.{ulid}.public` con el MISMO subconjunto SIN PII {eventUlid, seq,
 *   reopenedAt} (INV-06 por construcción). La pública es la señal para que
 *   el leaderboard/kiosco salga del modo OFICIAL sin esperar al sondeo.
 *
 * `seq` queda en null como en event.closed: el versionado fino de la
 * clasificación vive en `results.updated`.
 *
 * ShouldRescue (INV-08): broadcast best-effort — un fallo al encolar no
 * tumba la reapertura que ya persistió; las pantallas tienen el sondeo.
 */
final class EventReopened implements ShouldBroadcast, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /** Cola dedicada de broadcast (ADR-013: el request nunca bloquea por el WS). */
    public string $queue = 'broadcast';

    /**
     * @param  string  $eventUlid  ULID público del evento (ADR-015)
     * @param  int  $reopenedAtMs  hora de la reapertura en milisegundos de época
     *                             (mismo convenio ms de server_now, RF-42)
     * @param  int|null  $seq  secuencia de resync (null: sin contrato, ver results.updated)
     * @param  bool  $public  true = variante de canal público sin PII
     */
    public function __construct(
        public readonly string $eventUlid,
        public readonly int $reopenedAtMs,
        public readonly ?int $seq = null,
        public readonly bool $public = false,
    ) {}

    /**
     * @return list<Channel|PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->public
            ? [new Channel("event.{$this->eventUlid}.public")]
            : [new PrivateChannel("event.{$this->eventUlid}.ops")];
    }

    public function broadcastAs(): string
    {
        return 'event.reopened';
    }

    /**
     * Payload sin PII (INV-06): identificadores públicos y la hora en ms —
     * idéntico en ops y pública (no hay detalle operativo que agregar).
     *
     * @return array<string, int|string|null>
     */
    public function broadcastWith(): array
    {
        return [
            'eventUlid' => $this->eventUlid,
            'seq' => $this->seq,
            'reopenedAt' => $this->reopenedAtMs,
        ];
    }
}
