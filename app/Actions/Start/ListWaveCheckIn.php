<?php

declare(strict_types=1);

namespace App\Actions\Start;

use App\Models\Entry;
use App\Models\Event;
use App\Models\Wave;
use App\Support\FormatClock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-165 (TQ-042) — Lista de check-in de UNA oleada del tablero de
 * salidas: inscritos paginados server-side de 10 en 10 con búsqueda «q»
 * por dorsal EXACTO (si lo tecleado es numérico) o nombre parcial del
 * atleta/equipo — el LIKE escapa los comodines del usuario (mismo patrón
 * que ListEntries, acotado a la oleada). La fila sale sin PII: dorsal,
 * nombre público (menores con iniciales, INV-06) y la hora del check-in.
 *
 * La página JAMÁS alimenta contadores: confirmados/finalizados los calcula
 * ListWaveBoard sobre el TOTAL de la oleada (RF-16).
 */
final readonly class ListWaveCheckIn
{
    private const PER_PAGE = 10;

    /**
     * @return LengthAwarePaginator<int, array{ulid: string, bib: int, athlete: string, checked_in: string|null}>
     */
    public function __invoke(Event $event, string $waveUlid, string $query = ''): LengthAwarePaginator
    {
        /** @var Wave|null $wave */
        $wave = Wave::query()
            ->whereRelation('race', 'event_id', $event->id)
            ->where('ulid', $waveUlid)
            ->first();

        if ($wave === null) {
            throw ValidationException::withMessages([
                'wave' => __('ui.events.start_err_missing'),
            ]);
        }

        $q = trim($query);
        $escaped = str_replace(['%', '_', '\\'], ['\\%', '\\_', '\\\\'], $q);
        $bib = ctype_digit($q) ? (int) $q : null;

        /** @var LengthAwarePaginator<int, array{ulid: string, bib: int, athlete: string, checked_in: string|null}> $entries */
        $entries = $wave->entries()
            ->with(['person', 'team'])
            ->when($q !== '', function (Builder $inner) use ($escaped, $bib): Builder {
                return $inner->where(function (Builder $scope) use ($escaped, $bib): Builder {
                    if ($bib !== null) {
                        $scope->where('entries.bib', $bib);
                    }

                    return $scope
                        ->orWhereHas('person', fn (Builder $person): Builder => $person
                            ->where('first_name', 'like', '%'.$escaped.'%')
                            ->orWhere('last_name', 'like', '%'.$escaped.'%')
                            ->orWhereRaw('CONCAT(first_name, \' \', last_name) LIKE ?', ['%'.$escaped.'%']))
                        ->orWhereHas('team', fn (Builder $team): Builder => $team
                            ->where('name', 'like', '%'.$escaped.'%'));
                });
            })
            ->orderBy('bib')
            ->paginate(self::PER_PAGE)
            ->through(fn (Entry $entry): array => [
                'ulid' => (string) $entry->ulid,
                'bib' => (int) $entry->bib,
                'athlete' => $entry->person !== null ? $entry->person->publicName() : ($entry->team->name ?? ''),
                'checked_in' => $entry->checked_in_at !== null
                    ? FormatClock::timeOfDay($entry->checked_in_at, $event->timezone)
                    : null,
            ]);

        return $entries;
    }
}
