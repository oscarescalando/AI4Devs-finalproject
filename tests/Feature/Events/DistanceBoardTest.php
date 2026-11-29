<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Person;
use App\Models\Race;
use App\Models\Region;
use App\Models\Team;
use App\Models\TimingMark;
use App\Models\Wave;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/**
 * ISSUE-127 (TQ-041) — Pantalla de Distancias: render por rol (events.view),
 * una tarjeta por carrera con oleadas (hora programada H:i:s.v en la zona
 * del evento), categorías EN USO con su marca de equipos, KPIs de inscritos
 * TOTALES (withCount) y llegadas EFECTIVAS — una por inscripción con
 * primera llegada válida (EffectiveMarks), nunca COUNT de marcas crudas —
 * y la edición delegada al gestor de eventos (?edit) solo con events.manage.
 */
uses(RefreshDatabase::class);

function distancesAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function makeDistanceEvent(string $name = 'VuelaCaracas 21K'): Event
{
    return Event::query()->create([
        'name' => $name,
        'slug' => Str::slug($name).'-'.Str::lower((string) Str::ulid()),
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
}

function seedDistanceRace(Event $event, string $name): Race
{
    return Race::query()->create(['event_id' => $event->id, 'name' => $name]);
}

/**
 * Oleada con hora programada escrita como pared del evento (Caracas), como
 * la siembra de WaveManagerTest: la pantalla la devuelve en H:i:s.v local.
 */
function seedDistanceWave(Race $race, string $name, string $caracasAt): void
{
    Wave::query()->create([
        'race_id' => $race->id,
        'name' => $name,
        'scheduled_start_at' => CarbonImmutable::parse($caracasAt, 'America/Caracas')
            ->setTimezone(config('app.timezone')),
    ]);
}

function seedDistanceCategory(Event $event, string $name, bool $forTeams = false): Category
{
    return Category::query()->create([
        'event_id' => $event->id,
        'name' => $name,
        'for_teams' => $forTeams,
        'min_age' => 18,
        'max_age' => null,
    ]);
}

function seedDistanceEntry(Event $event, Race $race, Category $category, int $bib): Entry
{
    return Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => $category->id,
        'race_id' => $race->id,
        'wave_id' => Wave::query()->where('race_id', $race->id)->firstOrFail()->id,
        'person_id' => Person::factory()->create()->id,
        'team_id' => null,
        'bib' => $bib,
        'status' => 'registered',
    ]);
}

/**
 * Marca asignada a una inscripción: la que el motor contaría como llegada.
 */
function seedDistanceMark(Event $event, Entry $entry, string $at): TimingMark
{
    return TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entry->id,
        'client_mark_id' => (string) str()->uuid(),
        'captured_at' => CarbonImmutable::parse($at),
        'device_time_ms' => CarbonImmutable::parse($at)->getTimestampMs(),
        'source' => 'station',
    ]);
}

/**
 * Evento con dos carreras: 21K con 12 inscritos (General) y 4 marcas sobre
 * 3 inscripciones (una duplicada — 3 llegadas efectivas); 10K con 4
 * individuales (General) + 1 equipo (Relevo Mixto, for_teams) y 1 llegada.
 * Una categoría sin inscripciones (Fantasma) no debe pintarse en ninguna.
 */
function seedDistanceBoard(): Event
{
    $event = makeDistanceEvent();
    $general = seedDistanceCategory($event, 'General');
    seedDistanceCategory($event, 'Fantasma');

    $race21k = seedDistanceRace($event, '21K');
    seedDistanceWave($race21k, 'Élite', '2026-12-05 07:00:00');
    $entries21k = [];
    foreach (range(101, 112) as $bib) {
        $entries21k[] = seedDistanceEntry($event, $race21k, $general, $bib);
    }
    seedDistanceMark($event, $entries21k[0], '2026-12-05 08:10:00.000');
    seedDistanceMark($event, $entries21k[0], '2026-12-05 08:12:00.000'); // duplicada
    seedDistanceMark($event, $entries21k[1], '2026-12-05 08:20:00.000');
    seedDistanceMark($event, $entries21k[2], '2026-12-05 08:30:00.000');

    $race10k = seedDistanceRace($event, '10K');
    seedDistanceWave($race10k, 'Única', '2026-12-05 07:30:00');
    $entries10k = [];
    foreach (range(201, 204) as $bib) {
        $entries10k[] = seedDistanceEntry($event, $race10k, $general, $bib);
    }
    $region = Region::query()->create(['name' => 'Distrito Capital']);
    $organization = Organization::query()->create(['region_id' => $region->id, 'name' => 'Club Prueba']);
    $team = Team::query()->create(['organization_id' => $organization->id, 'name' => 'Relevo Prueba']);
    $teamCategory = seedDistanceCategory($event, 'Relevo Mixto', true);
    Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => $teamCategory->id,
        'race_id' => $race10k->id,
        'wave_id' => Wave::query()->where('race_id', $race10k->id)->firstOrFail()->id,
        'person_id' => null,
        'team_id' => $team->id,
        'bib' => 205,
        'status' => 'registered',
    ]);
    seedDistanceMark($event, $entries10k[0], '2026-12-05 08:05:00.000');

    return $event;
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Acceso (la UI oculta; el servidor autoriza — ADR-011)
|--------------------------------------------------------------------------
*/

it('muestra el mapa de distancias al organizador y al superadmin', function (string $role) {
    $event = makeDistanceEvent();

    $this->actingAs(distancesAccount($role))
        ->get(route('events.distances', $event->ulid))
        ->assertOk()
        ->assertSee('Distancias')
        ->assertSee($event->name);
})->with(['organizer', 'superadmin']);

it('rechaza con 403 a roles sin events.view', function () {
    $event = makeDistanceEvent();

    $this->actingAs(distancesAccount('timekeeper'))
        ->get(route('events.distances', $event->ulid))
        ->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Contenido por distancia
|--------------------------------------------------------------------------
*/

it('pinta cada distancia con oleadas, categorías en uso y KPIs de inscritos y llegadas', function () {
    $event = seedDistanceBoard();

    $response = $this->actingAs(distancesAccount('organizer'))
        ->get(route('events.distances', $event->ulid));

    $response->assertOk()
        ->assertSee('21K')
        ->assertSee('10K')
        // Oleadas como chips con la hora programada H:i:s.v de Caracas.
        ->assertSee('Élite')
        ->assertSee('07:00:00.000')
        ->assertSee('07:30:00.000');

    $html = $response->getContent();

    // Inscritos TOTALES por carrera (>10 en la 21K valida el conteo real:
    // 12 y 5, no una página ni un subconjunto).
    expect($html)->toContain('<span class="kpi-value">12</span>')
        ->and($html)->toContain('<span class="kpi-value">5</span>')
        // Llegadas efectivas: 3 en la 21K (la duplicada no suma) y 1 en la 10K.
        ->and($html)->toContain('<span class="kpi-value">3</span>')
        ->and($html)->toContain('<span class="kpi-value">1</span>')
        // Categorías en uso con la marca de equipos (badge info).
        ->and($html)->toContain('General')
        ->and($html)->toContain('Relevo Mixto')
        ->and($html)->toContain('badge-info')
        // La categoría sin inscripciones no se pinta en ninguna carrera.
        ->and($html)->not->toContain('Fantasma');
});

it('muestra el vacío accionable en un evento sin carreras', function () {
    $event = makeDistanceEvent('Ruta Sin Carreras');

    $this->actingAs(distancesAccount('organizer'))
        ->get(route('events.distances', $event->ulid))
        ->assertOk()
        ->assertSee('Este evento no tiene carreras')
        ->assertSee('Añade carreras (distancias) desde el editor del evento.');
});

/*
|--------------------------------------------------------------------------
| Edición delegada al gestor de eventos (la UI oculta; el servidor autoriza)
|--------------------------------------------------------------------------
*/

it('enlaza al gestor de eventos solo con events.manage', function () {
    $event = seedDistanceBoard();
    $editUrl = route('events.index', ['edit' => $event->ulid]);

    // admin ve eventos (events.view) pero no los gestiona: sin enlace.
    $html = $this->actingAs(distancesAccount('admin'))
        ->get(route('events.distances', $event->ulid))
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain($editUrl);

    $organizer = $this->actingAs(distancesAccount('organizer'))
        ->get(route('events.distances', $event->ulid))
        ->assertOk()
        ->getContent();

    expect($organizer)->toContain($editUrl);
});

it('el hub enlaza la pantalla de distancias', function () {
    $event = seedDistanceBoard();

    $html = $this->actingAs(distancesAccount('organizer'))
        ->get(route('events.show', $event->ulid))
        ->assertOk()
        ->getContent();

    expect($html)->toContain("/events/{$event->ulid}/distances");
});
