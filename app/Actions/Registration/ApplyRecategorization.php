<?php

declare(strict_types=1);

namespace App\Actions\Registration;

use App\Jobs\Results\RecalculateEventResultsJob;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 2 (TQ-038, hereda ISSUE-131) — Recategorización en bloque
 * confirmada: mueve category_id de las inscripciones que la previsualización
 * marcó como cambio (PreviewRecategorization, única fuente de la regla
 * CategoryMatch) dentro de UNA transacción, agrupando un UPDATE por
 * categoría destino. Las filas «sin categoría» (target null) quedan
 * INTACTAS: la regla vigente no las cubre y se resuelven ajustando rangos
 * o creando la categoría que falta — nunca borrando la que tienen.
 *
 * Guardas accionables: evento cerrado (con clasificación oficial no se
 * recategoriza; reabrir con ReopenEvent) y cero cambios (nada que
 * recategorizar). Tras el commit dispara el job de recálculo afterCommit
 * (mismo patrón que los ajustes y correcciones, INV-08): la categoría
 * participa del leaderboard y la versión nueva queda en cola sin
 * bloquear al operador.
 */
final readonly class ApplyRecategorization
{
    /**
     * @return int número de inscripciones recategorizadas
     *
     * @throws ValidationException
     */
    public function __invoke(string $eventUlid): int
    {
        $event = Event::query()->where('ulid', $eventUlid)->firstOrFail();

        if ($event->status === 'closed') {
            throw ValidationException::withMessages([
                'recategorize' => __('ui.events.recategorize_err_closed'),
            ]);
        }

        // La regla se evalúa AQUÍ, en el servidor, al ejecutar: la pantalla
        // solo informa (ADR-011) y lo que ella mostró puede haber envejecido.
        $preview = app(PreviewRecategorization::class)($eventUlid);

        /** @var array<int, list<string>> $targets ULIDs a mover por categoría destino */
        $targets = [];

        foreach ($preview['rows'] as $row) {
            if ($row['changes'] && $row['target_id'] !== null) {
                $targets[(int) $row['target_id']][] = $row['ulid'];
            }
        }

        if ($targets === []) {
            throw ValidationException::withMessages([
                'recategorize' => __('ui.events.recategorize_err_nothing'),
            ]);
        }

        $count = DB::transaction(function () use ($event, $targets): int {
            $count = 0;

            foreach ($targets as $targetId => $ulids) {
                $count += (int) $event->entries()->whereIn('ulid', $ulids)->update(['category_id' => $targetId]);
            }

            return $count;
        });

        // Recalculo tras el commit: la categoría toca la clasificación (INV-08).
        RecalculateEventResultsJob::dispatch($event->id)->afterCommit();

        return $count;
    }
}
