<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Export;
use App\Models\Person;
use App\Models\Race;
use App\Models\Wave;
use App\Support\SpreadsheetRows;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ISSUE-079/RF-67 (TQ-049, plan TQ-048) — Exportación de inscritos: descarga
 * CSV/XLSX con los filtros vigentes del gestor (fuente única compartida con
 * ListEntries), columnas configurables y PII (documento, nacimiento) SOLO con
 * la habilidad directory.write (Gate admin/superadmin). Toda exportación
 * queda registrada en `exports` (RNF-16) y los nombres viajan públicos
 * (INV-06: menores con iniciales). El XLSX se relee con el lector streaming
 * del importador — el proyecto escribe y lee con el mismo openspout.
 */
uses(RefreshDatabase::class);

function exportAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function exportEvent(): Event
{
    $suffix = str()->random(6);

    return Event::query()->create([
        'name' => "Export $suffix",
        'slug' => "export-$suffix",
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
}

/** @return array{race: Race, wave: Wave} */
function exportRace(Event $event, string $name): array
{
    $race = Race::query()->create(['event_id' => $event->id, 'name' => $name]);
    $wave = Wave::query()->create([
        'race_id' => $race->id,
        'name' => 'General',
        'scheduled_start_at' => '2026-12-05 08:00:00.000',
        'actual_start_at' => null,
    ]);

    return ['race' => $race, 'wave' => $wave];
}

/** Documento y nacimiento DISTINTIVOS: las pruebas de PII los buscan literal. */
function exportPerson(string $document, string $birthdate): Person
{
    $suffix = str_replace('-', '', $document);

    return Person::query()->create([
        'document' => $document,
        'first_name' => 'Nombre'.$suffix,
        'last_name' => 'Apellido'.$suffix,
        'birthdate' => $birthdate,
        'gender' => 'M',
    ]);
}

function exportEntry(Event $event, array $raceWave, Person $person, int $bib, string $category): Entry
{
    return Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->firstOrCreate(['event_id' => $event->id, 'name' => $category])->id,
        'race_id' => $raceWave['race']->id,
        'wave_id' => $raceWave['wave']->id,
        'person_id' => $person->id,
        'team_id' => null,
        'bib' => $bib,
        'status' => 'registered',
    ]);
}

/**
 * URL de la exportación con columnas explícitas (el modal del gestor siempre
 * las manda; la validación las exige).
 *
 * @param  list<string>  $columns
 */
function exportUrl(Event $event, string $format, array $columns, array $filters = []): string
{
    return route('events.entries.export', ['event' => $event->ulid]
        + ['format' => $format, 'columns' => $columns] + $filters);
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Descarga HTTP: CSV y XLSX con los filtros vigentes
|--------------------------------------------------------------------------
*/

it('descarga el CSV de inscritos con los filtros vigentes aplicados', function () {
    $event = exportEvent();
    $race21 = exportRace($event, '21K');
    $race10 = exportRace($event, '10K');
    exportEntry($event, $race21, exportPerson('V-1111111', '1990-01-01'), 1, 'M 30-39');
    exportEntry($event, $race10, exportPerson('V-2222222', '1991-02-02'), 2, 'M 40-49');

    $response = $this->actingAs(exportAccount('organizer'))
        ->get(exportUrl($event, 'csv', ['bib', 'athlete', 'category', 'race', 'status'], ['race' => $race10['race']->ulid]));

    $response->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('csv')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment');

    $csv = (string) $response->streamedContent();

    // Encabezados legibles + la fila de la carrera filtrada, en orden por dorsal.
    expect($csv)
        ->toContain('Dorsal')->toContain('Atleta / Equipo')->toContain('Carrera')
        ->toContain('10K')->toContain('Apellido'.str_replace('-', '', 'V-2222222'))
        // La otra carrera no viaja y la PII tampoco (columnas básicas).
        ->not->toContain('21K')
        ->not->toContain('V-1111111')
        ->not->toContain('1990-01-01');
});

it('descarga un XLSX válido que se relee con el lector streaming del proyecto', function () {
    $event = exportEvent();
    $race21 = exportRace($event, '21K');
    exportEntry($event, $race21, exportPerson('V-3333333', '1992-03-03'), 1, 'M 30-39');
    exportEntry($event, $race21, exportPerson('V-4444444', '1993-04-04'), 2, 'M 30-39');

    $response = $this->actingAs(exportAccount('organizer'))
        ->get(exportUrl($event, 'xlsx', ['bib', 'athlete', 'category', 'race', 'status', 'checked_in']));

    $response->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('.xlsx');

    // Se relee con SpreadsheetRows (el mismo openspout del importador).
    $path = tempnam(sys_get_temp_dir(), 'export').'.xlsx';
    file_put_contents($path, (string) $response->streamedContent());

    expect(SpreadsheetRows::headers($path))->toContain('Dorsal')->toContain('Check-in');

    $rows = array_values(iterator_to_array(SpreadsheetRows::data($path), false));

    expect($rows)->toHaveCount(2)
        ->and($rows[0][0])->toBe('1')   // dorsal: orden natural del listado
        ->and($rows[0][1])->toContain('Apellido'.str_replace('-', '', 'V-3333333'));

    unlink($path);
});

/*
|--------------------------------------------------------------------------
| PII condicional (RNF-13): solo con la habilidad directory.write
|--------------------------------------------------------------------------
*/

it('rechaza con 422 las columnas PII sin la habilidad del directorio y las sirve con ella', function () {
    $event = exportEvent();
    $race = exportRace($event, '21K');
    $person = exportPerson('V-5555555', '1994-05-05');
    exportEntry($event, $race, $person, 7, 'M 30-39');

    // Organizer NO tiene directory.write (Gate admin|superadmin, ISSUE-109).
    $this->actingAs(exportAccount('organizer'))
        ->withHeaders(['Accept' => 'application/json'])
        ->get(exportUrl($event, 'csv', ['bib', 'document']))
        ->assertStatus(422);

    // Superadmin sí: el contenido lleva documento y nacimiento.
    $content = (string) $this->actingAs(exportAccount('superadmin'))
        ->get(exportUrl($event, 'csv', ['bib', 'athlete', 'document', 'birthdate']))
        ->streamedContent();

    expect($content)
        ->toContain('V-5555555')
        ->toContain('1994-05-05');
});

it('exporta a los menores con iniciales y jamás con PII (INV-06)', function () {
    $event = exportEvent();
    $race = exportRace($event, '21K');
    $minor = exportPerson('V-6666666', '2013-09-01'); // 13 años al 2026-12-05
    exportEntry($event, $race, $minor, 9, 'M 30-39');

    $csv = (string) $this->actingAs(exportAccount('organizer'))
        ->get(exportUrl($event, 'csv', ['bib', 'athlete', 'category']))
        ->streamedContent();

    expect($csv)
        ->toContain('N. Apellido'.str_replace('-', '', 'V-6666666'))
        ->not->toContain($minor->first_name)
        ->not->toContain($minor->document)
        ->not->toContain('2013-09-01');
});

/*
|--------------------------------------------------------------------------
| Registro de exportaciones (RNF-16)
|--------------------------------------------------------------------------
*/

it('toda exportación queda registrada con cuenta, filtros, columnas, filas e ip', function () {
    $event = exportEvent();
    $race21 = exportRace($event, '21K');
    $race10 = exportRace($event, '10K');
    exportEntry($event, $race21, exportPerson('V-7777777', '1995-06-06'), 1, 'M 30-39');
    exportEntry($event, $race10, exportPerson('V-8888888', '1996-07-07'), 2, 'M 40-49');

    $account = exportAccount('organizer');

    $this->actingAs($account)
        ->get(exportUrl($event, 'csv', ['bib', 'athlete'], ['race' => $race10['race']->ulid]))
        ->assertOk();

    $export = Export::query()->first();

    expect($export)->not->toBeNull()
        ->and($export->event_id)->toBe($event->id)
        ->and($export->account_id)->toBe($account->id)
        ->and($export->kind)->toBe('entries')
        ->and($export->format)->toBe('csv')
        ->and($export->row_count)->toBe(1)
        ->and($export->columns)->toBe(['bib', 'athlete'])
        ->and($export->filters['race'] ?? null)->toBe($race10['race']->ulid)
        ->and($export->ip)->toBe('127.0.0.1');
});

/*
|--------------------------------------------------------------------------
| Autorización de la ruta
|--------------------------------------------------------------------------
*/

it('redirige al login a invitados y rechaza con 403 sin entries.view', function () {
    $event = exportEvent();
    $url = exportUrl($event, 'csv', ['bib']);

    $this->get($url)->assertRedirect(route('login'));

    $this->actingAs(exportAccount('timekeeper')) // solo marks.*
        ->get($url)
        ->assertForbidden();
});

it('devuelve 404 para un evento desconocido', function () {
    // Evento inexistente: ULID válido pero ausente.
    $this->actingAs(exportAccount('organizer'))
        ->get(route('events.entries.export', ['event' => strtolower((string) Str::ulid()), 'format' => 'csv', 'columns' => ['bib']]))
        ->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| El gestor enlaza la exportación
|--------------------------------------------------------------------------
*/

it('el gestor ofrece la exportación desde la cabecera con los filtros actuales', function () {
    $event = exportEvent();
    $race = exportRace($event, '21K');
    exportEntry($event, $race, exportPerson('V-9999999', '1997-08-08'), 1, 'M 30-39');

    $html = (string) $this->actingAs(exportAccount('organizer'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    expect($html)
        ->toContain('Exportar')
        ->toContain(route('events.entries.export', $event->ulid));
});

/*
|--------------------------------------------------------------------------
| Migración reversible (G6)
|--------------------------------------------------------------------------
*/

it('la migración de exports es reversible: down elimina la tabla', function () {
    // --path (no --step): la reversa apunta a ESTA migración aunque existan
    // otras posteriores.
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_29_000001_create_exports_table.php'])->assertExitCode(0);

    expect(Schema::hasTable('exports'))->toBeFalse();

    $this->artisan('migrate')->assertExitCode(0);

    expect(Schema::hasTable('exports'))->toBeTrue();

    // El DDL del rollback compromete la transacción de RefreshDatabase:
    // se deja la base recién migrada y VACÍA para el resto de la suite.
    $this->artisan('migrate:fresh')->assertExitCode(0);
});
