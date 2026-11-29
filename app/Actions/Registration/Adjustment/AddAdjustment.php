<?php

declare(strict_types=1);

namespace App\Actions\Registration\Adjustment;

use App\Actions\Registration\FindEntry;
use App\Jobs\Results\RecalculateEventResultsJob;
use App\Models\EntryAdjustment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 1 (TQ-037) — Alta de un ajuste acumulable por inscripción:
 * penalty/bonus/historical con motivo obligatorio y delta_ms CON SIGNO que
 * el motor SUMA al net (RecalculateEventResults: net = llegada − salida +
 * Σ entry_adjustments.delta_ms). La UI capta SEGUNDOS con hasta un decimal
 * y signo (penal +30, bono −10.5) y aquí se convierten a ms enteros.
 *
 * Guardas: solo en evento NO cerrado — con la clasificación oficial no se
 * toca el net (reabrir con ReopenEvent para corregir). El ajuste se acumula:
 * no hay tope de filas, el motor suma lo que hay.
 *
 * El esquema de entry_adjustments (migración 000003) NO tiene columna de
 * autoría (a diferencia de timing_mark_corrections): el «quién» del ajuste
 * queda fuera de v1 — añadirlo exige migración, aplazado a ISSUE-164.
 *
 * Tras el alta dispara el job de recálculo afterCommit (mismo patrón que
 * CorrectTimingMark, INV-08): el cambio nunca bloquea al operador.
 */
final readonly class AddAdjustment
{
    private const TYPES = ['penalty', 'bonus', 'historical'];

    /** Tope sano del delta: 24 h en ms. */
    private const MAX_MS = 86_400_000;

    /**
     * @param  string  $seconds  delta en segundos con signo, hasta un decimal («30», «-10.5»)
     *
     * @throws ValidationException
     */
    public function __invoke(string $eventUlid, string $entryUlid, string $type, string $seconds, string $reason): EntryAdjustment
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

        $type = trim($type);
        $seconds = trim($seconds);
        $reason = trim($reason);

        if (! in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessages([
                'type' => __('ui.events.adjust_err_type'),
            ]);
        }

        // Segundos con signo, hasta un decimal: «30», «-10.5», «+45.0»…
        if (! preg_match('/^[+-]?\d{1,6}(\.\d{1})?$/', $seconds)) {
            throw ValidationException::withMessages([
                'seconds' => __('ui.events.adjust_err_seconds'),
            ]);
        }

        $deltaMs = (int) round(((float) $seconds) * 1000);

        if ($deltaMs === 0) {
            throw ValidationException::withMessages([
                'seconds' => __('ui.events.adjust_err_seconds'),
            ]);
        }

        if (abs($deltaMs) > self::MAX_MS) {
            throw ValidationException::withMessages([
                'seconds' => __('ui.events.adjust_err_seconds_range'),
            ]);
        }

        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages([
                'reason' => __('ui.events.adjust_err_reason'),
            ]);
        }

        $event = $entry->event;

        $adjustment = DB::transaction(function () use ($entry, $type, $deltaMs, $reason): EntryAdjustment {
            /** @var EntryAdjustment $created */
            $created = EntryAdjustment::query()->create([
                'ulid' => strtolower((string) Str::ulid()),
                'entry_id' => $entry->id,
                'type' => $type,
                'delta_ms' => $deltaMs,
                'reason' => $reason,
            ]);

            return $created;
        });

        // Recalculo tras el commit: el ajuste nunca bloquea (INV-08).
        RecalculateEventResultsJob::dispatch($event->id)->afterCommit();

        return $adjustment;
    }
}
