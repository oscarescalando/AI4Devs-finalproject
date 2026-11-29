<?php

declare(strict_types=1);

namespace App\Actions\Events;

use App\Models\Event;
use App\Support\EffectiveMarks;
use App\Support\FormatClock;
use Illuminate\Support\Facades\DB;

/**
 * Mapa de distancias (carreras) del evento (TQ-041/ISSUE-127): pantalla de
 * LECTURA — una fila por carrera con sus oleadas, las categorías aplicables
 * y los KPI de inscritos/llegadas. La distancia vive en el nombre de la
 * carrera (TQ-025: `races` no tiene columna numérica), así que la edición
 * queda delegada al gestor de eventos y aquí no se escribe nada.
 *
 * «Categorías aplicables»: el esquema no relaciona categorías con carreras
 * (cuelgan del evento, migración 000002), de modo que TODAS aplican a toda
 * distancia en principio; la pantalla muestra las que están EN USO en esa
 * carrera (con al menos una inscripción), que es la información que
 * diferencia una distancia de otra. Igual de honestos con las llegadas: no
 * se cuentan marcas crudas sino EFECTIVAS — una por inscripción con llegada
 * válida — reusando la derivación única de EffectiveMarks::firstArrivals
 * (la misma «arrival» del motor), nunca un COUNT de timing_marks que las
 * anuladas/duplicadas inflarían.
 */
final readonly class ListEventDistances
{
    /**
     * @return array{name: string, rows: list<array{
     *     ulid: string,
     *     name: string,
     *     waves: list<array{ulid: string, name: string, scheduled: string|null}>,
     *     categories: list<array{name: string, for_teams: bool}>,
     *     entries_total: int,
     *     arrivals: int,
     * }>}
     */
    public function __invoke(Event $event): array
    {
        $races = $event->races()
            ->withCount('entries')
            ->with(['waves' => function ($query): void {
                $query->orderBy('scheduled_start_at')->orderBy('id');
            }])
            ->orderBy('id')
            ->get();

        $categoriesByRace = $this->categoriesByRace($event->id);
        $arrivalsByRace = $this->arrivalsByRace($event->id);

        $rows = [];
        foreach ($races as $race) {
            $waves = [];
            foreach ($race->waves as $wave) {
                $waves[] = [
                    'ulid' => $wave->ulid,
                    'name' => $wave->name ?? __('ui.events.start_wave_fallback'),
                    'scheduled' => $wave->scheduled_start_at !== null
                        ? FormatClock::timeOfDay($wave->scheduled_start_at, $event->timezone)
                        : null,
                ];
            }

            $rows[] = [
                'ulid' => $race->ulid,
                'name' => $race->name,
                'waves' => $waves,
                'categories' => $categoriesByRace[$race->id] ?? [],
                'entries_total' => (int) $race->entries_count,
                'arrivals' => (int) ($arrivalsByRace[$race->id] ?? 0),
            ];
        }

        return ['name' => $event->name, 'rows' => $rows];
    }

    /**
     * Categorías en uso por carrera: el join entries→categories agrupado
     * deja una fila por (carrera, categoría) con su marca for_teams, en el
     * mismo orden del editor de categorías (individuales primero).
     *
     * @return array<int, list<array{name: string, for_teams: bool}>>
     */
    private function categoriesByRace(int $eventId): array
    {
        $rows = DB::query()
            ->from('entries AS e')
            ->join('categories AS c', 'c.id', '=', 'e.category_id')
            ->where('e.event_id', $eventId)
            ->groupBy('e.race_id', 'c.id', 'c.name', 'c.for_teams', 'c.min_age')
            ->orderBy('e.race_id')
            ->orderBy('c.for_teams')
            ->orderBy('c.min_age')
            ->orderBy('c.name')
            ->selectRaw('e.race_id AS race_id, c.name AS name, c.for_teams AS for_teams')
            ->get();

        $byRace = [];
        foreach ($rows as $row) {
            $byRace[(int) $row->race_id][] = [
                'name' => (string) $row->name,
                'for_teams' => (bool) $row->for_teams,
            ];
        }

        return $byRace;
    }

    /**
     * Llegadas efectivas por carrera: una por inscripción con primera
     * llegada válida (EffectiveMarks::firstArrivals — anuladas fuera,
     * reasignadas al destino), contadas sobre las entries de cada carrera.
     *
     * @return array<int, int>
     */
    private function arrivalsByRace(int $eventId): array
    {
        return DB::query()
            ->fromSub(EffectiveMarks::firstArrivals($eventId), 'fa')
            ->join('entries AS e', 'e.id', '=', 'fa.entry_id')
            ->where('e.event_id', $eventId)
            ->groupBy('e.race_id')
            ->selectRaw('e.race_id AS race_id, COUNT(*) AS total')
            ->pluck('total', 'race_id')
            ->all();
    }
}
