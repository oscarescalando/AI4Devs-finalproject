<?php

declare(strict_types=1);

namespace App\Actions\Registration;

use App\Models\BibRange;
use App\Models\Entry;
use App\Models\Race;
use Illuminate\Validation\ValidationException;

/**
 * Dorsal sugerido para la próxima inscripción (ISSUE-162/TQ-030; rangos por
 * carrera en RF-29/TQ-055). Sin rango: MAX(bib)+1 del evento (1 si aún no
 * hay inscripciones), como siempre. Con rango en la carrera: el siguiente
 * libre DENTRO de [bib_from, bib_to], saltando las ocupadas del EVENTO
 * (la unicidad es del evento, INV-03) — y si el bloque está agotado, se
 * rechaza con mensaje accionable en vez de pisar el espacio ajeno.
 *
 * Es una SUGERENCIA que el operador puede editar; la unicidad real (INV-03)
 * la custodia la base y la vuelve a validar CreateEntry al guardar.
 */
final readonly class NextEntryBib
{
    public function __invoke(string $eventUlid, ?string $raceUlid = null): int
    {
        $taken = Entry::query()
            ->whereRelation('event', 'ulid', $eventUlid)
            ->pluck('bib')
            ->map(static fn ($bib): int => (int) $bib)
            ->all();

        $range = null;

        if ($raceUlid !== null && $raceUlid !== '') {
            $range = BibRange::query()
                ->whereRelation('race', 'ulid', $raceUlid)
                ->first();
        }

        if ($range === null) {
            return (count($taken) > 0 ? max($taken) : 0) + 1;
        }

        $bib = $range->bib_from;

        while (in_array($bib, $taken, true)) {
            $bib++;
        }

        if ($bib > $range->bib_to) {
            $race = Race::query()->where('ulid', $raceUlid)->first();
            $raceName = $race !== null ? $race->name : '';

            throw ValidationException::withMessages([
                'bib' => __('ui.events.entry_err_bib_range', [
                    'race' => $raceName,
                    'from' => $range->bib_from,
                    'to' => $range->bib_to,
                ]),
            ]);
        }

        return $bib;
    }
}
