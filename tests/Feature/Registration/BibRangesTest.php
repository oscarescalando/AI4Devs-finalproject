<?php

declare(strict_types=1);

use App\Actions\Events\UpdateEvent;
use App\Actions\Imports\AnalyzeImportFile;
use App\Actions\Registration\CreateEntry;
use App\Actions\Registration\NextEntryBib;
use App\Livewire\Events\EntryManager;
use App\Models\Account;
use App\Models\BibRange;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Wave;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * RF-29 (ISSUE-063 heredada, TQ-055, plan TQ-054) — Dorsales automáticos
 * por rango: cada carrera (la distancia) puede definir un bloque
 * [bib_from, bib_to]; el siguiente dorsal libre se calcula DENTRO del
 * bloque (saltando las ocupadas del evento — la unicidad es del evento,
 * INV-03) y el rango agotado se rechaza con mensaje accionable. Sin rango,
 * el comportamiento global (MAX+1) no cambia. Alcanza al alta individual,
 * a la sugerencia del gestor y al importador.
 */
uses(RefreshDatabase::class);

function rangeAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function rangeEvent(): Event
{
    $suffix = strtolower(str()->random(6));

    return Event::query()->create([
        'name' => "Rangos $suffix",
        'slug' => "rangos-$suffix",
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
}

function rangeRace(Event $event, string $name): Race
{
    return Race::query()->create(['event_id' => $event->id, 'name' => $name]);
}

function rangeEntry(Event $event, Race $race, int $bib): Entry
{
    $suffix = str()->random(8);

    return Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->firstOrCreate(['event_id' => $event->id, 'name' => 'M 30-39'])->id,
        'race_id' => $race->id,
        'wave_id' => Wave::query()->firstOrCreate(
            ['race_id' => $race->id, 'name' => 'General'],
            ['scheduled_start_at' => '2026-12-05 08:00:00.000', 'actual_start_at' => null],
        )->id,
        'person_id' => Person::query()->create([
            'document' => "V-$suffix",
            'first_name' => 'Nombre'.$suffix,
            'last_name' => 'Apellido'.$suffix,
            'birthdate' => '1990-01-01',
            'gender' => 'M',
        ])->id,
        'team_id' => null,
        'bib' => $bib,
        'status' => 'registered',
    ]);
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Siguiente dorsal: dentro del rango, saltando ocupadas
|--------------------------------------------------------------------------
*/

it('el siguiente dorsal respeta el rango de la carrera y salta las ocupadas del evento', function () {
    $event = rangeEvent();
    $race21 = rangeRace($event, '21K');
    $race10 = rangeRace($event, '10K');
    BibRange::query()->create(['race_id' => $race21->id, 'bib_from' => 100, 'bib_to' => 200]);

    expect(app(NextEntryBib::class)($event->ulid, $race21->ulid))->toBe(100)
        // Una ocupada dentro del bloque (aunque sea de OTRA carrera) se salta:
        // la unicidad es del evento (INV-03).
        ->and(app(NextEntryBib::class)($event->ulid, $race10->ulid))->toBe(1);

    rangeEntry($event, $race10, 100);

    expect(app(NextEntryBib::class)($event->ulid, $race21->ulid))->toBe(101)
        // Sin rango y sin carrera: la secuencia global no cambia (MAX+1).
        ->and(app(NextEntryBib::class)($event->ulid))->toBe(101)
        // Carrera sin rango: también la secuencia global.
        ->and(app(NextEntryBib::class)($event->ulid, $race10->ulid))->toBe(101);
});

it('el rango agotado se rechaza con mensaje accionable', function () {
    $event = rangeEvent();
    $race21 = rangeRace($event, '21K');
    BibRange::query()->create(['race_id' => $race21->id, 'bib_from' => 100, 'bib_to' => 101]);
    rangeEntry($event, $race21, 100);
    rangeEntry($event, $race21, 101);

    app(NextEntryBib::class)($event->ulid, $race21->ulid);
})->throws(ValidationException::class);

it('el alta asigna el dorsal del rango de su carrera cuando no viene', function () {
    $event = rangeEvent();
    $race21 = rangeRace($event, '21K');
    BibRange::query()->create(['race_id' => $race21->id, 'bib_from' => 500, 'bib_to' => 600]);
    $suffix = str()->random(8);
    $person = Person::query()->create([
        'document' => "V-$suffix",
        'first_name' => 'Nombre'.$suffix,
        'last_name' => 'Apellido'.$suffix,
        'birthdate' => '1996-01-01',
        'gender' => 'M',
    ]);
    Category::query()->firstOrCreate(['event_id' => $event->id, 'name' => 'M 30-39']);

    $entry = app(CreateEntry::class)($event->ulid, [
        'person_ulid' => $person->ulid,
        'race_ulid' => $race21->ulid,
        'wave_ulid' => Wave::query()->firstOrCreate(
            ['race_id' => $race21->id, 'name' => 'General'],
            ['scheduled_start_at' => '2026-12-05 08:00:00.000', 'actual_start_at' => null],
        )->ulid,
        'bib' => null,
    ]);

    expect($entry->bib)->toBe(500);
});

/*
|--------------------------------------------------------------------------
| Sugerencia del gestor: cambia con la carrera, respeta la edición manual
|--------------------------------------------------------------------------
*/

it('el gestor sugiere el dorsal del rango al elegir la carrera y respeta la edición manual', function () {
    $event = rangeEvent();
    $race21 = rangeRace($event, '21K');
    $race10 = rangeRace($event, '10K');
    BibRange::query()->create(['race_id' => $race21->id, 'bib_from' => 100, 'bib_to' => 200]);
    rangeEntry($event, $race10, 1);

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('startCreate');

    // Sin carrera elegida: sugerencia global (MAX+1).
    $component->assertSet('form.bib', '2');

    // Al elegir la carrera con rango, la sugerencia salta al bloque.
    $component->set('form.race_ulid', $race21->ulid)
        ->assertSet('form.bib', '100');

    // Una edición manual manda: cambiar de carrera NO la pisa.
    $component->set('form.bib', '555')
        ->set('form.race_ulid', $race10->ulid)
        ->assertSet('form.bib', '555');
});

/*
|--------------------------------------------------------------------------
| Importador: la secuencia del archivo arranca en el rango
|--------------------------------------------------------------------------
*/

it('el importador propone dorsales dentro del rango de la carrera', function () {
    $event = rangeEvent();
    $race21 = rangeRace($event, '21K');
    BibRange::query()->create(['race_id' => $race21->id, 'bib_from' => 100, 'bib_to' => 200]);
    rangeEntry($event, $race21, 100); // la primera del bloque ya ocupada
    $wave = Wave::query()->firstOrCreate(
        ['race_id' => $race21->id, 'name' => 'General'],
        ['scheduled_start_at' => '2026-12-05 08:00:00.000', 'actual_start_at' => null],
    );

    $csv = "document,first_name,last_name,gender,birthdate\n"
        ."V-1000001,NombreUno,ApellidoUno,M,1995-01-01\n"
        ."V-1000002,NombreDos,ApellidoDos,M,1996-01-01\n";
    Storage::disk('local')->put('import/bib-ranges-test.csv', $csv);
    $path = Storage::disk('local')->path('import/bib-ranges-test.csv');

    $analysis = app(AnalyzeImportFile::class)($event->ulid, $race21->ulid, $path, [
        'document' => 0, 'first_name' => 1, 'last_name' => 2, 'gender' => 3, 'birthdate' => 4, 'bib' => null, 'team' => null,
    ]);

    Storage::disk('local')->delete('import/bib-ranges-test.csv');

    expect($analysis['rows'][0]['bib'])->toBe(101)
        ->and($analysis['rows'][0]['bib_auto'])->toBeTrue()
        ->and($analysis['rows'][1]['bib'])->toBe(102);
});

/*
|--------------------------------------------------------------------------
| Edición del rango en el gestor de eventos
|--------------------------------------------------------------------------
*/

it('el gestor de eventos guarda el rango por carrera', function () {
    $event = rangeEvent();
    $race = rangeRace($event, '21K');

    app(UpdateEvent::class)($event->ulid, [
        'name' => $event->name,
        'slug' => $event->slug,
        'date' => '2026-12-05',
        'status' => 'live',
        'races' => [
            ['id' => (string) $race->id, 'name' => '21K', 'bib_from' => 100, 'bib_to' => 200],
        ],
    ]);

    expect(BibRange::query()->where('race_id', $race->id)->first())
        ->not->toBeNull()
        ->bib_from->toBe(100)
        ->bib_to->toBe(200);

    // Quitar el rango (ambos vacíos) elimina la fila: vuelta a la secuencia global.
    app(UpdateEvent::class)($event->ulid, [
        'name' => $event->name,
        'slug' => $event->slug,
        'date' => '2026-12-05',
        'status' => 'live',
        'races' => [
            ['id' => (string) $race->id, 'name' => '21K', 'bib_from' => null, 'bib_to' => null],
        ],
    ]);

    expect(BibRange::query()->where('race_id', $race->id)->exists())->toBeFalse();
});

it('rechaza un rango con desde mayor que hasta', function () {
    $event = rangeEvent();
    $race = rangeRace($event, '21K');

    app(UpdateEvent::class)($event->ulid, [
        'name' => $event->name,
        'slug' => $event->slug,
        'date' => '2026-12-05',
        'status' => 'live',
        'races' => [
            ['id' => (string) $race->id, 'name' => '21K', 'bib_from' => 300, 'bib_to' => 200],
        ],
    ]);
})->throws(ValidationException::class);

/*
|--------------------------------------------------------------------------
| Migración reversible (G6)
|--------------------------------------------------------------------------
*/

it('la migración de bib_ranges es reversible: down elimina la tabla', function () {
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_29_000002_create_bib_ranges_table.php'])->assertExitCode(0);

    expect(Schema::hasTable('bib_ranges'))->toBeFalse();

    $this->artisan('migrate')->assertExitCode(0);

    expect(Schema::hasTable('bib_ranges'))->toBeTrue();

    $this->artisan('migrate:fresh')->assertExitCode(0);
});
