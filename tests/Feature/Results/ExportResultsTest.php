<?php

declare(strict_types=1);

use App\Actions\Results\RecalculateEventResults;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Export;
use App\Models\Person;
use App\Models\Race;
use App\Models\TimingMark;
use App\Models\Wave;
use App\Support\SpreadsheetRows;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/**
 * ISSUE-079/RF-67 (TQ-050, plan TQ-048; la pieza que TQ-015 dejó diferida) —
 * Exportación de la clasificación: descarga CSV/XLSX desde el ranking del
 * panel (results.view) con la MISMA fuente del tablero (ListEventClassification),
 * columnas público-seguras — SIN PII en ninguna variante — y registro en
 * `exports` (RNF-16). Cero cálculo: netos y posiciones tal como los escribió
 * el motor (INV-07).
 */
uses(RefreshDatabase::class);

function resultsAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function resultsEvent(): Event
{
    $suffix = str()->random(6);

    return Event::query()->create([
        'name' => "Clasificacion $suffix",
        'slug' => "clasificacion-$suffix",
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
}

function resultsPerson(string $document, string $birthdate): Person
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

/** Finalista con marca y recálculo del motor: su fila ya vive en `results`. */
function resultsFinisher(Event $event, Person $person, int $bib, string $raceName, string $capturedAt): Entry
{
    $race = Race::query()->firstOrCreate(['event_id' => $event->id, 'name' => $raceName]);
    $wave = Wave::query()->firstOrCreate(
        ['race_id' => $race->id, 'name' => 'General'],
        ['scheduled_start_at' => '2026-12-05 08:00:00.000', 'actual_start_at' => '2026-12-05 08:00:00.000'],
    );

    $entry = Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->firstOrCreate(['event_id' => $event->id, 'name' => 'M 30-39'])->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => $person->id,
        'team_id' => null,
        'bib' => $bib,
        'status' => 'registered',
    ]);

    $at = CarbonImmutable::parse($capturedAt);

    TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entry->id,
        'client_mark_id' => (string) Str::uuid(),
        'captured_at' => $at,
        'device_time_ms' => $at->getTimestampMs(),
        'source' => 'panel',
    ]);

    (new RecalculateEventResults)($event->id);

    return $entry;
}

/**
 * URL de la exportación de resultados (columnas fijas; formato y filtros).
 *
 * @param  array<string, string>  $filters
 */
function resultsExportUrl(Event $event, string $format, array $filters = []): string
{
    return route('events.results.export', ['event' => $event->ulid, 'format' => $format] + $filters);
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Descarga: CSV y XLSX con la fuente del tablero
|--------------------------------------------------------------------------
*/

it('descarga el CSV de la clasificación en orden y con los netos del motor', function () {
    $event = resultsEvent();
    resultsFinisher($event, resultsPerson('V-1111111', '1990-01-01'), 1, '21K', '2026-12-05 08:30:05.250');
    resultsFinisher($event, resultsPerson('V-2222222', '1991-02-02'), 2, '21K', '2026-12-05 08:31:10.000');

    $response = $this->actingAs(resultsAccount('organizer'))
        ->get(resultsExportUrl($event, 'csv'));

    $response->assertOk();

    expect($response->headers->get('Content-Type'))->toContain('csv')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment');

    $csv = (string) $response->streamedContent();

    // Encabezados + netos tal cual el motor (INV-07), en orden de llegada.
    expect($csv)
        ->toContain('Pos')->toContain('Dorsal')->toContain('Neto')
        ->toContain('0:30:05.2')
        ->toContain('0:31:10.0');

    expect(strpos($csv, '0:30:05.2'))->toBeLessThan(strpos($csv, '0:31:10.0'));

    // Sin PII en ninguna variante (RNF-13).
    expect($csv)
        ->not->toContain('V-1111111')
        ->not->toContain('V-2222222')
        ->not->toContain('1990-01-01')
        ->not->toContain('1991-02-02');
});

it('descarga un XLSX válido que se relee con el lector streaming del proyecto', function () {
    $event = resultsEvent();
    resultsFinisher($event, resultsPerson('V-3333333', '1992-03-03'), 1, '21K', '2026-12-05 08:30:05.250');
    resultsFinisher($event, resultsPerson('V-4444444', '1993-04-04'), 2, '21K', '2026-12-05 08:32:00.500');

    $response = $this->actingAs(resultsAccount('organizer'))
        ->get(resultsExportUrl($event, 'xlsx'));

    $response->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'results').'.xlsx';
    file_put_contents($path, (string) $response->streamedContent());

    expect(SpreadsheetRows::headers($path))->toContain('Neto');

    $rows = array_values(iterator_to_array(SpreadsheetRows::data($path), false));

    expect($rows)->toHaveCount(2)
        ->and($rows[0][0])->toBe('1') // posición general del primero
        ->and($rows[0])->toContain('0:30:05.2');

    unlink($path);
});

it('aplica el filtro de carrera de la URL como el tablero', function () {
    $event = resultsEvent();
    $race = Race::query()->firstOrCreate(['event_id' => $event->id, 'name' => '10K']);
    resultsFinisher($event, resultsPerson('V-5555555', '1994-05-05'), 1, '21K', '2026-12-05 08:30:05.250');
    resultsFinisher($event, resultsPerson('V-6666666', '1995-06-06'), 2, '10K', '2026-12-05 08:29:00.000');

    $csv = (string) $this->actingAs(resultsAccount('organizer'))
        ->get(resultsExportUrl($event, 'csv', ['race' => $race->ulid]))
        ->streamedContent();

    expect($csv)
        ->toContain('10K')
        ->toContain('Apellido'.str_replace('-', '', 'V-6666666'))
        ->not->toContain('Apellido'.str_replace('-', '', 'V-5555555'));
});

/*
|--------------------------------------------------------------------------
| Registro (RNF-16) y autorización
|--------------------------------------------------------------------------
*/

it('toda exportación de resultados queda registrada con kind results', function () {
    $event = resultsEvent();
    resultsFinisher($event, resultsPerson('V-7777777', '1996-07-07'), 1, '21K', '2026-12-05 08:30:05.250');
    resultsFinisher($event, resultsPerson('V-8888888', '1997-08-08'), 2, '21K', '2026-12-05 08:31:00.000');

    $account = resultsAccount('organizer');

    $this->actingAs($account)
        ->get(resultsExportUrl($event, 'xlsx'))
        ->assertOk();

    $export = Export::query()->first();

    expect($export)->not->toBeNull()
        ->and($export->event_id)->toBe($event->id)
        ->and($export->account_id)->toBe($account->id)
        ->and($export->kind)->toBe('results')
        ->and($export->format)->toBe('xlsx')
        ->and($export->row_count)->toBe(2)
        ->and($export->ip)->toBe('127.0.0.1');
});

it('redirige al login a invitados y rechaza con 403 sin results.view', function () {
    $event = resultsEvent();
    $url = resultsExportUrl($event, 'csv');

    $this->get($url)->assertRedirect(route('login'));

    $this->actingAs(resultsAccount('timekeeper')) // solo marks.*
        ->get($url)
        ->assertForbidden();
});

it('el ranking del panel enlaza la exportación', function () {
    $event = resultsEvent();
    resultsFinisher($event, resultsPerson('V-9999999', '1998-09-09'), 1, '21K', '2026-12-05 08:30:05.250');

    $html = (string) $this->actingAs(resultsAccount('organizer'))
        ->get(route('events.results', $event->ulid))
        ->getContent();

    expect($html)
        ->toContain(route('events.results.export', ['event' => $event->ulid, 'format' => 'csv']));
});
