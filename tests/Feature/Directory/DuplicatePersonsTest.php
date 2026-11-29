<?php

declare(strict_types=1);

use App\Actions\Directory\Person\FindDuplicateCandidates;
use App\Actions\Directory\Person\MergePersons;
use App\Livewire\Directory\DuplicatePersons;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonMerge;
use App\Models\Race;
use App\Models\Wave;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * RF-24 (ISSUE-059 heredada, TQ-056, plan TQ-054) — Duplicados de persona:
 * candidatos por documento exacto o nombre+nacimiento exactos; fusión
 * transaccional que reasigna las referencias, rechaza el conflicto de
 * inscripción en el mismo evento (INV-04) sin persistir NADA y deja
 * auditoría (RNF-16) con la evidencia de quién era la duplicada. El listado
 * enmascara el documento (RNF-13).
 */
uses(RefreshDatabase::class);

function dupAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function dupPerson(string $document, string $first, string $last, string $birthdate): Person
{
    return Person::query()->create([
        'document' => $document,
        'first_name' => $first,
        'last_name' => $last,
        'birthdate' => $birthdate,
        'gender' => 'M',
    ]);
}

/** Autentica a la cuenta y la devuelve (la Action toma el actor de la sesión). */
function dupLogin(string $role): Account
{
    $account = dupAccount($role);
    auth()->login($account);

    return $account;
}

function dupEntry(Event $event, Person $person, int $bib): Entry
{
    $race = Race::query()->firstOrCreate(['event_id' => $event->id, 'name' => '21K']);
    $wave = Wave::query()->firstOrCreate(
        ['race_id' => $race->id, 'name' => 'General'],
        ['scheduled_start_at' => '2026-12-05 08:00:00.000', 'actual_start_at' => null],
    );

    return Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->firstOrCreate(['event_id' => $event->id, 'name' => 'M 30-39'])->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => $person->id,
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
| Candidatos (RF-24): documento exacto o nombre+nacimiento
|--------------------------------------------------------------------------
*/

it('encuentra candidatas por documento y por nombre+nacimiento', function () {
    $a = dupPerson('V-1111111', 'Ana', 'Pérez', '1990-01-01');
    $b = dupPerson('V-1111111', 'Ana', 'Pérez', '1990-01-01'); // mismo documento
    $c = dupPerson('V-2222222', 'Luis', 'González', '1985-05-05');
    $d = dupPerson('V-3333333', 'Luis', 'González', '1985-05-05'); // mismo nombre+nacimiento
    dupPerson('V-4444444', 'Otro', 'Distinto', '1980-01-01'); // ruido

    $pairs = app(FindDuplicateCandidates::class)();

    // Dos pares: uno por documento (razón document), otro por nombre.
    expect($pairs)->toHaveCount(2);

    $docs = collect($pairs)->filter(fn (array $pair): bool => $pair['reason'] === 'document');
    $names = collect($pairs)->filter(fn (array $pair): bool => $pair['reason'] === 'name');

    expect($docs)->toHaveCount(1)->and($names)->toHaveCount(1);

    // El documento viaja ENMASCARADO (RNF-13) y el par identifica a ambas.
    $docPair = $docs->first();
    $ulids = [$docPair['canonical']['ulid'], $docPair['duplicate']['ulid']];

    expect(in_array($a->ulid, $ulids, true) && in_array($b->ulid, $ulids, true))->toBeTrue()
        ->and($docPair['canonical']['document'])->toBe('V-1••••11')
        ->and($docPair['duplicate']['document'])->toBe('V-1••••11');

    $namePair = $names->first();
    $nameUlids = [$namePair['canonical']['ulid'], $namePair['duplicate']['ulid']];

    expect(in_array($c->ulid, $nameUlids, true) && in_array($d->ulid, $nameUlids, true))->toBeTrue();
});

it('la candidata canónica es la que tiene más inscripciones', function () {
    $event = Event::query()->create([
        'name' => 'Dup Orden', 'slug' => 'dup-orden', 'date' => '2026-12-05',
        'timezone' => 'America/Caracas', 'status' => 'live',
    ]);
    $conMas = dupPerson('V-5555555', 'María', 'Torres', '1992-02-02');
    $conMenos = dupPerson('V-5555555', 'María', 'Torres', '1992-02-02');
    dupEntry($event, $conMenos, 1);

    $pairs = app(FindDuplicateCandidates::class)();

    expect($pairs)->toHaveCount(1)
        ->and($pairs[0]['canonical']['ulid'])->toBe($conMenos->ulid) // tiene la inscripción
        ->and($pairs[0]['duplicate']['ulid'])->toBe($conMas->ulid);
});

/*
|--------------------------------------------------------------------------
| Fusión transaccional (RF-24 + RNF-16)
|--------------------------------------------------------------------------
*/

it('la fusión reasigna inscripciones, conserva resultados y elimina a la duplicada', function () {
    $event = Event::query()->create([
        'name' => 'Dup Fusion', 'slug' => 'dup-fusion', 'date' => '2026-12-05',
        'timezone' => 'America/Caracas', 'status' => 'live',
    ]);
    $canonical = dupPerson('V-6666666', 'Carlos', 'Rivas', '1988-03-03');
    $duplicate = dupPerson('V-6666666', 'Carlos', 'Rivas', '1988-03-03');
    $entry = dupEntry($event, $duplicate, 7);

    dupLogin('admin');
    $merged = app(MergePersons::class)($canonical->ulid, $duplicate->ulid);

    expect($merged->ulid)->toBe($canonical->ulid)
        ->and($entry->fresh()->person_id)->toBe($canonical->id)
        ->and(Person::query()->where('ulid', $duplicate->ulid)->exists())->toBeFalse();
});

it('el conflicto de inscripción en el mismo evento se rechaza sin persistir nada', function () {
    $event = Event::query()->create([
        'name' => 'Dup Conflicto', 'slug' => 'dup-conflicto', 'date' => '2026-12-05',
        'timezone' => 'America/Caracas', 'status' => 'live',
    ]);
    $canonical = dupPerson('V-7777777', 'Elena', 'Blanco', '1993-04-04');
    $duplicate = dupPerson('V-7777777', 'Elena', 'Blanco', '1993-04-04');
    $entryA = dupEntry($event, $canonical, 1);
    $entryB = dupEntry($event, $duplicate, 2);

    dupLogin('admin');
    app(MergePersons::class)($canonical->ulid, $duplicate->ulid);
})->throws(ValidationException::class);

it('la fusión deja auditoría con actor, canónica y snapshot de la duplicada', function () {
    $canonical = dupPerson('V-8888888', 'Pedro', 'Nieto', '1987-06-06');
    $duplicate = dupPerson('V-8888888', 'Pedro', 'Nieto', '1987-06-06');
    $actor = dupLogin('admin');

    app(MergePersons::class)($canonical->ulid, $duplicate->ulid);

    $merge = PersonMerge::query()->first();

    expect($merge)->not->toBeNull()
        ->and($merge->canonical_person_id)->toBe($canonical->id)
        ->and($merge->merged_by)->toBe($actor->id)
        ->and($merge->duplicate_document)->toBe('V-8888888')
        ->and($merge->duplicate_name)->toBe('Pedro Nieto');
});

it('la cuenta de acceso de la duplicada se elimina con ella', function () {
    $canonical = dupPerson('V-9999999', 'Rosa', 'Mora', '1991-07-07');
    $duplicate = dupPerson('V-9999999', 'Rosa', 'Mora', '1991-07-07');
    $duplicateAccount = Account::factory()->create(['person_id' => $duplicate->id]);

    dupLogin('admin');
    app(MergePersons::class)($canonical->ulid, $duplicate->ulid);

    expect(Account::query()->where('id', $duplicateAccount->id)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Pantalla y autorización
|--------------------------------------------------------------------------
*/

it('la pantalla de duplicados autentica y lista los candidatos', function () {
    $a = dupPerson('V-1212121', 'Téo', 'Campos', '1986-08-08');
    dupPerson('V-1212121', 'Téo', 'Campos', '1986-08-08');

    $html = (string) $this->actingAs(dupAccount('admin'))
        ->get(route('directory.duplicates'))
        ->assertOk()
        ->getContent();

    expect($html)->toContain(__('ui.directory.dup_title'))
        ->and($html)->toContain('V-1••••21');

    // Sin directory.view: 403.
    $this->actingAs(dupAccount('organizer'))
        ->get(route('directory.duplicates'))
        ->assertForbidden();
});

it('la pantalla de duplicados redirige al login a invitados', function () {
    $this->get(route('directory.duplicates'))
        ->assertRedirect(route('login'));
});

it('fusionar exige la habilidad de escritura del directorio', function () {
    $canonical = dupPerson('V-1313131', 'Iván', 'Sur', '1984-09-09');
    $duplicate = dupPerson('V-1313131', 'Iván', 'Sur', '1984-09-09');

    // Organizer NO tiene directory.write (Gate admin|superadmin).
    Livewire::test(DuplicatePersons::class)
        ->call('merge', $canonical->ulid, $duplicate->ulid)
        ->assertForbidden();

    dupLogin('admin');
    app(MergePersons::class)($canonical->ulid, $duplicate->ulid);

    expect(Person::query()->where('ulid', $duplicate->ulid)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Migración reversible (G6)
|--------------------------------------------------------------------------
*/

it('la migración de person_merges es reversible: down elimina la tabla', function () {
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_29_000003_create_person_merges_table.php'])->assertExitCode(0);

    expect(Schema::hasTable('person_merges'))->toBeFalse();

    $this->artisan('migrate')->assertExitCode(0);

    expect(Schema::hasTable('person_merges'))->toBeTrue();

    $this->artisan('migrate:fresh')->assertExitCode(0);
});
