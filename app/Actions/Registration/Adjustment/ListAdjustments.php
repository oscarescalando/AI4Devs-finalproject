<?php

declare(strict_types=1);

namespace App\Actions\Registration\Adjustment;

use App\Actions\Registration\FindEntry;
use App\Models\EntryAdjustment;
use App\Support\FormatClock;
use App\Support\FormatDate;
use App\Support\FormatDuration;
use Carbon\Carbon;

/**
 * ISSUE-164 fase 1 (TQ-037) — Contexto de ajustes de UNA inscripción para
 * el modal del gestor: la ficha pública de la inscripción (dorsal y nombre
 * público, INV-06) más su historial de ajustes (tipo, delta, motivo y
 * cuándo), la suma acumulada que el motor aplica al net y si el evento ya
 * cerró — con la clasificación oficial, el alta y el borrado se bloquean.
 *
 * El esquema de entry_adjustments (migración 000003) NO tiene columna de
 * autoría: no hay «quién» que listar en v1 (ver AddAdjustment).
 */
final readonly class ListAdjustments
{
    /**
     * @return array{
     *     ulid: string,
     *     bib: int,
     *     athlete: string|null,
     *     closed: bool,
     *     total_ms: int,
     *     total: string,
     *     adjustments: list<array{ulid: string, type: string, delta_ms: int, delta: string, reason: string, when: string}>
     * }|null null si la inscripción no es del evento
     */
    public function __invoke(string $eventUlid, string $entryUlid): ?array
    {
        $entry = app(FindEntry::class)($eventUlid, $entryUlid);

        if ($entry === null) {
            return null;
        }

        // La relación del evento siempre resuelve (FK event_id NOT NULL).
        $timezone = $entry->event->timezone;

        $adjustments = $entry->adjustments()
            ->orderByDesc('id')
            ->get()
            ->map(fn (EntryAdjustment $row): array => [
                'ulid' => $row->ulid,
                'type' => $row->type,
                'delta_ms' => (int) $row->delta_ms,
                'delta' => $this->delta((int) $row->delta_ms),
                'reason' => $row->reason,
                'when' => $this->when($row->created_at, $timezone),
            ])
            ->all();

        $totalMs = (int) $entry->adjustments()->sum('delta_ms');

        return [
            'ulid' => $entry->ulid,
            'bib' => $entry->bib,
            'athlete' => $entry->person?->publicName() ?? $entry->team?->name,
            'closed' => $entry->event->status === 'closed',
            'total_ms' => $totalMs,
            'total' => $this->delta($totalMs),
            'adjustments' => array_values($adjustments),
        ];
    }

    /** Delta con signo explícito y décimas (mono tabular en pantalla). */
    private function delta(int $ms): string
    {
        $text = FormatDuration::fromMs($ms, true);

        return $ms > 0 ? '+'.$text : $text;
    }

    /** Fecha y hora del ajuste en la zona del evento («—» si el modelo no la trae). */
    private function when(?Carbon $at, ?string $timezone): string
    {
        if ($at === null) {
            return '—';
        }

        return FormatDate::date($at).' '.FormatClock::timeOfDay($at, $timezone);
    }
}
