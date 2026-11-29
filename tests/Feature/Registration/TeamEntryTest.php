<?php

declare(strict_types=1);

use App\Actions\Registration\CreateEntry;
use App\Livewire\Events\EntryManager;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Person;
use App\Models\Race;
use App\Models\Region;
use App\Models\Team;
use App\Models\Wave;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase final (TQ-039) — Inscripciones de equipo: el mismo gestor
 * conmuta Individual/Equipo; el sujeto es un equipo del directorio (UNA fila
 * por evento: guarda de negocio, porque el UNIQUE event+person no aplica con
 * person_id null), la categoría sale SOLO de las for_teams del evento (auto
 * con exactamente una, select obligatorio con varias, error accionable con
 * cero) y el listado muestra el nombre del equipo con badge y sin PII de sus
 * integrantes (INV-06). El CHECK persona XOR equipo (INV-05) queda probado
 * en la base: team_id set y person_id null.
 */
uses(RefreshDatabase::class);

function teamAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function makeTeamEvent(string $name = 'Equipos 21K'): Event
{
    return Event::query()->create([
        'name' => $name,
        'slug' => Str::slug($name).'-'.Str::lower((string) Str::ulid()),
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'registration',
    ]);
}

/** N categorías for_teams (nombres únicos) + una individual de control. */
function seedTeamCategories(Event $event, int $forTeams = 1): void
{
    Category::query()->create([
        'event_id' => $event->id,
        'name' => 'M 30-39',
        'for_teams' => false,
        'min_age' => 30,
        'max_age' => 39,
    ]);

    foreach ($forTeams > 0 ? range(1, $forTeams) : [] as $i) {
        Category::query()->create([
            'event_id' => $event->id,
            'name' => $forTeams === 1 ? 'Relevo Mixto' : 'Relevo '.$i,
            'for_teams' => true,
            'min_age' => 18,
            'max_age' => null,
        ]);
    }
}

/**
 * @return array{0: Race, 1: Wave}
 */
function seedTeamRaceWave(Event $event): array
{
    $race = Race::query()->create(['event_id' => $event->id, 'name' => '21K']);
    $wave = Wave::query()->create([
        'race_id' => $race->id,
        'name' => 'General',
        'scheduled_start_at' => null,
        'actual_start_at' => null,
    ]);

    return [$race, $wave];
}

function makeDirectoryTeam(string $name, string $organization = 'Club Prueba'): Team
{
    $region = Region::query()->create(['name' => 'Región '.$name]);
    $org = Organization::query()->create(['region_id' => $region->id, 'name' => $organization]);

    return Team::query()->create(['organization_id' => $org->id, 'name' => $name]);
}

/** Inscripción de equipo ya existente (sembrado directo, como el seeder). */
function seedTeamEntry(Event $event, Team $team, Category $category, Race $race, Wave $wave, int $bib, string $status = 'registered'): Entry
{
    return Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => $category->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => null,
        'team_id' => $team->id,
        'bib' => $bib,
        'status' => $status,
    ]);
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Alta de equipo: sujeto, CHECK XOR y categoría for_teams
|--------------------------------------------------------------------------
*/

it('crea la inscripción de equipo con person_id null (CHECK XOR) y la categoría automática cuando hay una sola for_teams', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1); // una for_teams + una individual de control
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Ávila Relevo Mixto');
    $this->actingAs(teamAccount('organizer'));

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertDispatched('close-entry-modal');

    $entry = Entry::query()->sole();

    expect($entry->team_id)->toBe($team->id)
        ->and($entry->person_id)->toBeNull() // CHECK persona XOR equipo (INV-05)
        ->and($entry->category->name)->toBe('Relevo Mixto') // la for_teams, no la individual
        ->and($entry->bib)->toBe(500)
        ->and($entry->status)->toBe('registered');
});

it('con varias for_teams exige elegir categoría y persiste la elegida', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 2);
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Guaros Relevo');
    $chosen = Category::query()->where('event_id', $event->id)->where('for_teams', true)->orderByDesc('name')->firstOrFail();
    $this->actingAs(teamAccount('organizer'));

    // Sin elegir: error bajo el select, nada creado.
    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('save')
        ->assertHasErrors(['form.category_ulid'])
        ->assertSee('varias categorías de equipo');

    expect(Entry::query()->count())->toBe(0);

    // Con la elegida: esa y solo esa queda persistida.
    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.category_ulid', $chosen->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('save')
        ->assertHasNoErrors();

    expect(Entry::query()->sole()->category_id)->toBe($chosen->id);
});

it('sin categorías for_teams el alta falla con error accionable y no crea nada', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 0);
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Andes Relevo');
    $this->actingAs(teamAccount('organizer'));

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('save')
        ->assertHasErrors(['form.team_ulid'])
        ->assertSee('no tiene categorías de equipo');

    expect(Entry::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Equipo único por evento (guarda de negocio: UNIQUE event+person no aplica)
|--------------------------------------------------------------------------
*/

it('rechaza el equipo duplicado en el evento con error claro, también con la inscripción cancelada', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1);
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Zulia Relevo');
    $category = Category::query()->where('event_id', $event->id)->where('for_teams', true)->sole();
    seedTeamEntry($event, $team, $category, $race, $wave, 101);
    $this->actingAs(teamAccount('organizer'));

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('save')
        ->assertHasErrors(['form.team_ulid'])
        ->assertSee('Zulia Relevo ya tiene una inscripción en este evento');

    expect(Entry::query()->count())->toBe(1);

    // Cancelada también bloquea: se reactiva, no se re-inscribe (paralelo a INV-04).
    Entry::query()->sole()->update(['status' => 'cancelled']);

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '501')
        ->call('save')
        ->assertHasErrors(['form.team_ulid'])
        ->assertSee('reactívala');

    expect(Entry::query()->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Dorsal compartido (INV-03): comportamiento REAL del UNIQUE (event, bib)
|--------------------------------------------------------------------------
| Un equipo ocupa UN dorsal como fila única: no existe la inscripción «varias
| filas de un equipo compartiendo dorsal» — la segunda fila del mismo equipo
| la bloquea la guarda de negocio (test anterior) y cualquier OTRA fila
| (persona u otro equipo) con el mismo dorsal la bloquea el UNIQUE
| (event_id, bib) de la base, que se traduce a error de campo claro.
*/

it('un equipo ocupa un dorsal como fila única: el UNIQUE (event, bib) impide que otra fila lo use', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1);
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Merida Relevo');
    $other = makeDirectoryTeam('Otro Relevo', 'Otro Club');
    $category = Category::query()->where('event_id', $event->id)->where('for_teams', true)->sole();
    seedTeamEntry($event, $team, $category, $race, $wave, 300);
    $this->actingAs(teamAccount('organizer'));

    // Por la Action: otro equipo con el mismo dorsal → error bajo el campo.
    $action = app(CreateEntry::class);

    try {
        $action($event->ulid, [
            'team_ulid' => $other->ulid,
            'race_ulid' => $race->ulid,
            'wave_ulid' => $wave->ulid,
            'bib' => 300,
        ]);

        $this->fail('Se esperaba ValidationException por dorsal ocupado.');
    } catch (ValidationException $e) {
        expect($e->errors()['bib'] ?? [])->not->toBeEmpty()
            ->and($e->errors()['bib'][0])->toBe('El dorsal 300 ya está usado en este evento.');
    }

    // Por la base (carrera fina entre operadores): el UNIQUE (event, bib)
    // custodia el dorsal a nivel BD también para filas de equipo.
    expect(fn () => Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => $category->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => null,
        'team_id' => $other->id,
        'bib' => 300,
    ]))->toThrow(UniqueConstraintViolationException::class);

    expect(Entry::query()->count())->toBe(1); // el equipo original, intacto
});

/*
|--------------------------------------------------------------------------
| Autorización (la UI oculta; el servidor autoriza — ADR-011)
|--------------------------------------------------------------------------
*/

it('el servidor rechaza inscribir equipos sin entries.manage aunque la UI se salte', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1);
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Avila Relevo');
    $this->actingAs(teamAccount('official')); // entries.view sin manage

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('changeMode', 'team')
        ->set('form.team_ulid', $team->ulid)
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('save')
        ->assertForbidden();

    expect(Entry::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Modal: toggle, picker de equipos y listado sin PII
|--------------------------------------------------------------------------
*/

it('el toggle cambia a modo equipo y suelta a la persona elegida sin tocar carrera, oleada ni dorsal', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1);
    [$race, $wave] = seedTeamRaceWave($event);
    $person = Person::query()->create([
        'document' => 'V-7000001',
        'first_name' => 'Nombre',
        'last_name' => 'Apellido',
        'birthdate' => '1990-01-01',
        'gender' => 'M',
    ]);

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->set('form.race_ulid', $race->ulid)
        ->set('form.wave_ulid', $wave->ulid)
        ->set('form.bib', '500')
        ->call('selectPerson', $person->ulid)
        ->call('changeMode', 'team')
        ->assertSet('mode', 'team')
        ->assertSet('form.person_ulid', '')
        ->assertSet('selected', null)
        ->assertSet('form.team_ulid', '')
        ->assertSet('selectedTeam', null)
        // La parte común del formulario viaja con el cambio de modo.
        ->assertSet('form.race_ulid', $race->ulid)
        ->assertSet('form.wave_ulid', $wave->ulid)
        ->assertSet('form.bib', '500')
        ->call('changeMode', 'person')
        ->assertSet('mode', 'person')
        ->assertSet('form.team_ulid', '');
});

it('el picker busca equipos por nombre, muestra la organización y fija al elegido', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1);
    $team = makeDirectoryTeam('Ávila Relevo Mixto', 'Corredores del Ávila');

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid]);

    $component->call('changeMode', 'team')
        ->assertSee(__('ui.events.entry_mode_team'))
        ->set('teamQuery', 'Relevo Mix')
        ->assertSee('Ávila Relevo Mixto')
        ->assertSee('Corredores del Ávila')
        ->call('selectTeam', $team->ulid)
        ->assertSet('form.team_ulid', $team->ulid)
        ->assertSet('selectedTeam.name', 'Ávila Relevo Mixto')
        ->assertSet('selectedTeam.organization', 'Corredores del Ávila')
        ->call('changeTeam')
        ->assertSet('form.team_ulid', '')
        ->assertSet('selectedTeam', null);
});

it('el listado muestra el nombre del equipo con badge y sin PII de sus integrantes', function () {
    $event = makeTeamEvent();
    seedTeamCategories($event, 1);
    [$race, $wave] = seedTeamRaceWave($event);
    $team = makeDirectoryTeam('Ávila Relevo Mixto');
    $member = Person::query()->create([
        'document' => 'V-7100001',
        'first_name' => 'Integrante',
        'last_name' => 'Reservado',
        'birthdate' => '1990-01-01',
        'gender' => 'F',
    ]);
    $team->persons()->attach($member->id);
    $category = Category::query()->where('event_id', $event->id)->where('for_teams', true)->sole();
    seedTeamEntry($event, $team, $category, $race, $wave, 101);

    $html = (string) $this->actingAs(teamAccount('organizer'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    expect($html)
        ->toContain('Ávila Relevo Mixto')
        ->toContain(__('ui.events.entry_team_badge')) // badge «Equipo» en la columna del atleta
        // Sin PII del integrante (INV-06): ni nombre ni documento.
        ->not->toContain('Integrante Reservado')
        ->not->toContain('V-7100001');

    // La búsqueda «q» también encuentra filas de equipo por su nombre.
    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->set('q', 'Relevo Mixto')
        ->assertSee('Ávila Relevo Mixto');
});
