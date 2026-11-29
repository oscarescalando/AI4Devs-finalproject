<?php

declare(strict_types=1);

use App\Livewire\Events\EntryImport;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Wave;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * ISSUE-166 (TQ-046) — Importador de inscripciones XLSX/CSV: carga con
 * límites configurables, mapeo autodetectado, previsualización FIEL del
 * veredicto por fila (documento enmascarado, RNF-13) y ejecución por lotes
 * transaccionales que reutiliza CreatePerson + CreateEntry. El fixture es
 * 100 % sintético y se genera EN la prueba (CSV por fopen+fputcsv, XLSX
 * real con el writer de openspout); el archivo se borra del storage al
 * terminar o descartar (sin residuos de PII).
 */
uses(RefreshDatabase::class);

function importAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function makeImportEvent(string $name = 'Importa 21K'): Event
{
    return Event::query()->create([
        'name' => $name,
        'slug' => Str::slug($name).'-'.Str::lower((string) Str::ulid()),
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'registration',
    ]);
}

/** Categorías como las del demo: M/F por década + Junior sin género. */
function seedImportCategories(Event $event): void
{
    foreach ([
        ['M 20-29', 20, 29, false],
        ['M 30-39', 30, 39, false],
        ['F 20-29', 20, 29, false],
        ['F 30-39', 30, 39, false],
        ['Junior', 10, 19, false],
    ] as [$name, $min, $max, $forTeams]) {
        Category::query()->create([
            'event_id' => $event->id,
            'name' => $name,
            'for_teams' => $forTeams,
            'min_age' => $min,
            'max_age' => $max,
        ]);
    }
}

/**
 * @return array{0: Race, 1: Wave}
 */
function seedImportRaceWave(Event $event, string $raceName = '21K'): array
{
    $race = Race::query()->create(['event_id' => $event->id, 'name' => $raceName]);
    $wave = Wave::query()->create([
        'race_id' => $race->id,
        'name' => 'Única',
        'scheduled_start_at' => null,
        'actual_start_at' => null,
    ]);

    return [$race, $wave];
}

/** Persona cuya edad al día del evento es exactamente la pedida. */
function importPersonOfAgeAt(Event $event, int $age, string $gender, string $document): Person
{
    return Person::query()->create([
        'document' => $document,
        'first_name' => 'Nombre'.str_replace('-', '', $document),
        'last_name' => 'Apellido'.str_replace('-', '', $document),
        'birthdate' => Carbon::parse($event->date->format('Y-m-d'))->subYears($age)->subDay()->format('Y-m-d'),
        'gender' => $gender,
    ]);
}

/**
 * CSV sintético: fopen/fputcsv sobre un stream temporal y subida falsa
 * con el contenido real (el validador mimes huelea el contenido).
 *
 * @param  list<list<string>>  $rows
 */
function csvUpload(string $name, array $rows): UploadedFile
{
    $handle = fopen('php://temp', 'r+');
    assert($handle !== false);

    foreach ($rows as $row) {
        fputcsv($handle, $row);
    }

    rewind($handle);
    $content = (string) stream_get_contents($handle);
    fclose($handle);

    return UploadedFile::fake()->createWithContent($name, $content);
}

/**
 * XLSX real con el writer de openspout: mismo camino de lectura que
 * producción (mime OOXML, celdas de texto).
 *
 * @param  list<list<string>>  $rows
 */
function xlsxUpload(string $name, array $rows): UploadedFile
{
    $writer = new XlsxWriter;
    $path = (string) tempnam(sys_get_temp_dir(), 'tdc-import-xlsx');
    $writer->openToFile($path);

    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }

    $writer->close();

    $content = (string) file_get_contents($path);
    unlink($path);

    return UploadedFile::fake()->createWithContent($name, $content);
}

function importStorageIsClean(): void
{
    // El disco de subidas de Livewire deja sus metadatos .bin.json en pruebas
    // (mecanismo del Testable, no existe en navegador): lo que JAMÁS debe
    // quedar es contenido del archivo (.bin) ni nada en storage/import.
    $leftovers = array_values(array_filter(
        Storage::disk('tmp-for-tests')->files('livewire-tmp'),
        static fn (string $file): bool => ! str_ends_with($file, '.json'),
    ));

    expect(Storage::disk('local')->files('import'))->toBe([])
        ->and($leftovers)->toBe([]);
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

// Red de seguridad: ningún archivo de importación (ni temporal de Livewire)
// sobrevive a una prueba, ni siquiera por caminos de error/403.
afterEach(function () {
    rescue(function (): void {
        foreach (Storage::disk('local')->files('import') as $file) {
            Storage::disk('local')->delete($file);
        }
    }, report: false);

    rescue(function (): void {
        foreach (Storage::disk('tmp-for-tests')->files('livewire-tmp') as $file) {
            Storage::disk('tmp-for-tests')->delete($file);
        }
    }, report: false);
});

/*
|--------------------------------------------------------------------------
| Acceso (la ruta exige entries.manage; la UI oculta, el servidor autoriza)
|--------------------------------------------------------------------------
*/

it('muestra el importador a quien tiene entries.manage', function () {
    $event = makeImportEvent();

    $this->actingAs(importAccount('organizer'))
        ->get(route('events.entries.import', $event->ulid))
        ->assertOk()
        ->assertSee('Importar inscripciones')
        ->assertSee($event->name);
});

it('rechaza con 403 sin entries.manage', function (string $role) {
    $event = makeImportEvent();

    $this->actingAs(importAccount($role))
        ->get(route('events.entries.import', $event->ulid))
        ->assertForbidden();
})->with(['official', 'timekeeper']);

it('devuelve 404 para un evento inexistente', function () {
    $this->actingAs(importAccount('organizer'))
        ->get('/events/'.strtolower((string) Str::ulid()).'/entries/import')
        ->assertNotFound();
});

it('el servidor rechaza cada paso que muta sin entries.manage', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    seedImportRaceWave($event);
    $this->actingAs(importAccount('official')); // entries.view sin manage

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->call('upload')
        ->assertForbidden();

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->call('analyze')
        ->assertForbidden();

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->call('run')
        ->assertForbidden();

    expect(Entry::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Flujo completo CSV: mapeo autodetectado → previsualización fiel → ejecución
|--------------------------------------------------------------------------
*/

it('previsualiza veredictos fielmente y ejecuta solo las filas válidas', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    [$race, $wave] = seedImportRaceWave($event);

    // Persona existente sin inscribir + persona ya inscrita (dorsal 204).
    $existing = importPersonOfAgeAt($event, 31, 'M', 'V-7000003');
    $alreadyIn = importPersonOfAgeAt($event, 28, 'F', 'V-7000004');
    Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->where('event_id', $event->id)->where('name', 'F 20-29')->firstOrFail()->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => $alreadyIn->id,
        'team_id' => null,
        'bib' => 204,
    ]);

    $upload = csvUpload('inscripciones.csv', [
        ['documento', 'nombres', 'apellidos', 'genero', 'nacimiento', 'dorsal'],
        ['V-7000001', 'Ana', 'Pérez', 'F', '1995-05-10', ''],
        ['V-7000002', 'Luis', 'Rondón', 'M', '1991-02-11', '300'],
        ['V-7000003', 'Mari', 'Sosa', 'F', '', ''],
        ['V-7000004', 'Berta', 'Luna', 'F', '1998-01-02', '999'],
        ['1234567', 'Raro', 'Dato', 'X', '1990-01-01', ''],
    ]);

    $this->actingAs(importAccount('superadmin')); // entries.manage + directory.write

    // Paso 1→2: guarda el archivo y autodetecta TODO el mapeo por encabezados.
    $component = Livewire::test(EntryImport::class, ['event' => $event->ulid]);

    $component->set('file', $upload)
        ->call('upload')
        ->assertHasNoErrors()
        ->assertSet('step', 'mapping')
        ->assertSet('mapping.document', 0)
        ->assertSet('mapping.first_name', 1)
        ->assertSet('mapping.last_name', 2)
        ->assertSet('mapping.gender', 3)
        ->assertSet('mapping.birthdate', 4)
        ->assertSet('mapping.bib', 5)
        // Con una sola carrera/oleada el destino queda preseleccionado.
        ->assertSet('race', $race->ulid)
        ->assertSet('wave', $wave->ulid);

    // Paso 2→3: previsualización SIN escribir nada en la base.
    $component->call('analyze')
        ->assertHasNoErrors()
        ->assertSet('step', 'preview')
        ->assertSet('total', 5)
        ->assertSet('counts.new', 2)
        ->assertSet('counts.existing', 1)
        ->assertSet('counts.duplicate', 1)
        ->assertSet('counts.error', 1)
        ->assertSet('counts.valid', 3)
        // PII (RNF-13): el documento completo jamás viaja en la pantalla;
        // el enmascarado sí (V-7000001 → V-7••••01).
        ->assertDontSee('V-7000001')
        ->assertDontSee('V-7000003')
        ->assertSee('V-7••••01')
        // El duplicado y el error llegan con el mensaje exacto de la Action.
        ->assertSee('ya tiene una inscripción en este evento')
        ->assertSee('El documento debe tener formato V- o E- seguido de 6 a 8 dígitos.');

    // Dorsales propuestos: auto continúa la secuencia del evento (204 → 205)
    // y salta los reclamados por columna; el duplicado no reclama número.
    $rows = $component->get('rows');

    expect($rows)->toHaveCount(5)
        ->and($rows[0]['bib'])->toBe(205)
        ->and($rows[0]['bib_auto'])->toBeTrue()
        ->and($rows[1]['bib'])->toBe(300)
        ->and($rows[1]['bib_auto'])->toBeFalse()
        ->and($rows[2]['bib'])->toBe(206)
        ->and($rows[2]['verdict'])->toBe('existing')
        ->and($rows[3]['bib'])->toBeNull()
        ->and($rows[3]['verdict'])->toBe('duplicate')
        ->and($rows[4]['verdict'])->toBe('error')
        ->and($rows[2]['category'])->toBe('M 30-39')
        ->and(Entry::query()->count())->toBe(1) // nada escrito aún
        // Nada escrito aún: solo las 2 personas del arreglo de la prueba (el
        // factory de Account trae la suya, ajena al importador).
        ->and(Person::query()->where('document', 'like', 'V-7000%')->count())->toBe(2);

    // Paso 4: ejecución por lotes → crea EXACTAMENTE lo prometido.
    $component->call('run')
        ->assertHasNoErrors()
        ->assertSet('step', 'done')
        ->assertSet('ok', 3)
        ->assertSet('failed', 0)
        ->assertSet('aborted', false);

    expect(Person::query()->where('document', 'like', 'V-7000%')->count())->toBe(4) // 2 del directorio + 2 nuevas
        ->and(Entry::query()->count())->toBe(4); // 204 + 205 + 300 + 206

    $new1 = Person::query()->where('document', 'V-7000001')->firstOrFail();
    $new2 = Person::query()->where('document', 'V-7000002')->firstOrFail();

    expect($new1->first_name)->toBe('Ana')
        ->and($new1->gender)->toBe('F')
        ->and($new2->last_name)->toBe('Rondón');

    $entry1 = Entry::query()->where('person_id', $new1->id)->firstOrFail();
    $entry2 = Entry::query()->where('person_id', $new2->id)->firstOrFail();
    $entry3 = Entry::query()->where('person_id', $existing->id)->firstOrFail();

    expect($entry1->bib)->toBe(205)
        ->and($entry1->category->name)->toBe('F 30-39')
        ->and($entry1->race_id)->toBe($race->id)
        ->and($entry1->wave_id)->toBe($wave->id)
        ->and($entry2->bib)->toBe(300)
        ->and($entry2->category->name)->toBe('M 30-39')
        ->and($entry3->bib)->toBe(206)
        // La persona ya inscrita sigue con UNA sola fila (INV-04).
        ->and(Entry::query()->where('person_id', $alreadyIn->id)->count())->toBe(1);

    // El informe coincide con lo creado y el archivo no deja residuo.
    $report = $component->get('report');

    expect($report)->toHaveCount(3)
        ->and(collect($report)->pluck('ok')->every(fn (bool $ok): bool => $ok))->toBeTrue()
        ->and(collect($report)->pluck('bib')->sort()->values()->all())->toBe([205, 206, 300]);

    importStorageIsClean();
});

/*
|--------------------------------------------------------------------------
| XLSX: mismo contrato de lectura que el CSV
|--------------------------------------------------------------------------
*/

it('lee xlsx con el mismo contrato que el csv', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    seedImportRaceWave($event);
    $this->actingAs(importAccount('superadmin'));

    $upload = xlsxUpload('inscripciones.xlsx', [
        ['cedula', 'nombre', 'apellido', 'sexo', 'fecha nacimiento', 'bib'],
        ['V-8000001', 'Sol', 'Márquez', 'F', '1995-05-10', ''],
        ['V-8000002', 'Mal', 'Género', 'Z', '1990-01-01', ''],
    ]);

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->assertSet('step', 'mapping')
        // Sinónimos alternativos (cedula/nombre/apellido/sexo/fecha nacimiento).
        ->assertSet('mapping.document', 0)
        ->assertSet('mapping.first_name', 1)
        ->assertSet('mapping.gender', 3)
        ->assertSet('mapping.birthdate', 4)
        ->call('analyze')
        ->assertSet('step', 'preview')
        ->assertSet('counts.new', 1)
        ->assertSet('counts.error', 1)
        ->assertSet('counts.valid', 1)
        ->assertDontSee('V-8000001')
        ->assertSee('V-8••••01')
        ->call('discard');

    importStorageIsClean();
});

/*
|--------------------------------------------------------------------------
| Dorsales (INV-03): columna con choque y secuencia auto
|--------------------------------------------------------------------------
*/

it('reporta el choque de dorsal de columna con el mensaje exacto y el auto continúa la secuencia', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    [$race, $wave] = seedImportRaceWave($event);
    Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->where('event_id', $event->id)->firstOrFail()->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => importPersonOfAgeAt($event, 31, 'M', 'V-7100001')->id,
        'team_id' => null,
        'bib' => 204,
    ]);
    $this->actingAs(importAccount('superadmin'));

    $upload = csvUpload('dorsales.csv', [
        ['documento', 'nombres', 'apellidos', 'genero', 'nacimiento', 'dorsal'],
        ['V-7100002', 'Uno', 'Dato', 'M', '1991-02-11', '204'],  // ocupado en el evento
        ['V-7100003', 'Dos', 'Dato', 'M', '1991-02-11', ''],
        ['V-7100004', 'Tres', 'Dato', 'M', '1991-02-11', ''],
        ['V-7100005', 'Cuatro', 'Dato', 'M', '1991-02-11', '300'],
        ['V-7100006', 'Cinco', 'Dato', 'M', '1991-02-11', '300'], // repetido en el archivo
    ]);

    $component = Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->call('analyze');

    $rows = $component->get('rows');

    expect($rows[0]['verdict'])->toBe('error')
        ->and($rows[0]['reason'])->toBe('El dorsal 204 ya está usado en este evento.')
        ->and($rows[4]['verdict'])->toBe('error')
        ->and($rows[4]['reason'])->toBe('El dorsal 300 ya está usado en este evento.')
        ->and($rows[1]['bib'])->toBe(205)  // auto: secuencia del evento
        ->and($rows[2]['bib'])->toBe(206)
        ->and($rows[3]['bib'])->toBe(300)
        ->and($component->get('counts'))->toMatchArray(['new' => 3, 'error' => 2, 'valid' => 3]);

    $component->assertSee('El dorsal 204 ya está usado en este evento.')
        ->call('discard');

    importStorageIsClean();
});

/*
|--------------------------------------------------------------------------
| Lotes transaccionales: el error de fila no rompe el lote (ni los previos)
|--------------------------------------------------------------------------
*/

it('un error de fila en ejecución se reporta sin romper su lote ni los anteriores', function () {
    config(['tc-ui.imports.batch_size' => 2]);

    $event = makeImportEvent();
    seedImportCategories($event);
    [$race, $wave] = seedImportRaceWave($event);
    $this->actingAs(importAccount('superadmin'));

    $upload = csvUpload('lotes.csv', [
        ['documento', 'nombres', 'apellidos', 'genero', 'nacimiento', 'dorsal'],
        ['V-7200001', 'Uno', 'Lote', 'M', '1991-02-11', ''],
        ['V-7200002', 'Dos', 'Lote', 'M', '1991-02-11', ''],
        ['V-7200003', 'Tres', 'Lote', 'M', '1991-02-11', '300'],
        ['V-7200004', 'Cuatro', 'Lote', 'M', '1991-02-11', ''],
    ]);

    $component = Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->call('analyze')
        ->assertSet('counts.valid', 4);

    // Carrera fina simulada: OTRO operador toma el dorsal 300 entre la
    // previsualización y la ejecución (la validación fue pre-verificada, la
    // ejecución revalida en vivo).
    Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->where('event_id', $event->id)->firstOrFail()->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => importPersonOfAgeAt($event, 31, 'F', 'V-7200099')->id,
        'team_id' => null,
        'bib' => 300,
    ]);

    $component->call('run')
        ->assertSet('step', 'done')
        ->assertSet('ok', 3)
        ->assertSet('failed', 1)
        ->assertSet('aborted', false);

    $report = collect($component->get('report'));
    $broken = $report->firstWhere('ok', false);

    expect($broken['n'])->toBe(3)
        ->and($broken['message'])->toBe('El dorsal 300 ya está usado en este evento.')
        // El lote roto no arrastró al resto ni a los anteriores: quedaron
        // las 3 filas válidas + la del «otro operador».
        ->and(Entry::query()->count())->toBe(4)
        // La fila fallida se deshizo ENTERA (savepoint): su persona no quedó.
        ->and(Person::query()->whereIn('document', ['V-7200001', 'V-7200002', 'V-7200003', 'V-7200004'])->count())->toBe(3);

    // Fidelidad: las automáticas materializan el dorsal PROPUESTO en la
    // previsualización (1, 2 y 3 — el evento arrancó vacío al analizar);
    // solo la fila que reclamó el 300 ocupado falla.
    $imported = Entry::query()->whereHas('person', fn ($query) => $query->where('document', 'like', 'V-720000%'))->get();

    expect($imported->pluck('bib')->sort()->values()->all())->toBe([1, 2, 3])
        ->and($imported->count())->toBe(3);

    importStorageIsClean();
});

/*
|--------------------------------------------------------------------------
| Límites configurables (tc-ui.imports): tamaño en la subida, filas al analizar
|--------------------------------------------------------------------------
*/

it('respeta el límite configurable de filas por archivo', function () {
    config(['tc-ui.imports.max_rows' => 3]);

    $event = makeImportEvent();
    seedImportCategories($event);
    seedImportRaceWave($event);
    $this->actingAs(importAccount('superadmin'));

    $upload = csvUpload('tope.csv', [
        ['documento', 'nombres', 'apellidos', 'genero', 'nacimiento', 'dorsal'],
        ['V-7300001', 'Uno', 'Tope', 'M', '1991-02-11', ''],
        ['V-7300002', 'Dos', 'Tope', 'M', '1991-02-11', ''],
        ['V-7300003', 'Tres', 'Tope', 'M', '1991-02-11', ''],
        ['V-7300004', 'Cuatro', 'Tope', 'M', '1991-02-11', ''],
    ]);

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->assertSet('step', 'mapping')
        ->call('analyze')
        // Vuelve a la carga con el motivo claro y sin archivo residual.
        ->assertSet('step', 'upload')
        ->assertDispatched('toast', type: 'error');

    expect(Entry::query()->count())->toBe(0);

    importStorageIsClean();
});

it('rechaza en la subida un archivo que supera el tamaño configurado', function () {
    config(['tc-ui.imports.max_kb' => 1]);

    $event = makeImportEvent();
    $this->actingAs(importAccount('organizer'));

    $content = 'documento,nombres,apellidos,genero,nacimiento,dorsal'."\n".str_repeat('V-7400001,Relleno,Dato,M,1991-02-11,'."\n", 60);
    $upload = UploadedFile::fake()->createWithContent('grande.csv', $content);

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->assertHasErrors(['file']);

    expect(Entry::query()->count())->toBe(0);

    importStorageIsClean();
});

/*
|--------------------------------------------------------------------------
| Directorio: crear personas nuevas exige directory.write (superadmin/admin)
|--------------------------------------------------------------------------
*/

it('rechaza importar filas con personas nuevas sin directory.write', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    seedImportRaceWave($event);

    // Organizer tiene entries.manage pero NO directory.write.
    $this->actingAs(importAccount('organizer'));

    $upload = csvUpload('solo-nuevas.csv', [
        ['documento', 'nombres', 'apellidos', 'genero', 'nacimiento', 'dorsal'],
        ['V-7500001', 'Nueva', 'Persona', 'F', '1995-05-10', ''],
    ]);

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->call('analyze')
        ->assertSet('counts.new', 1)
        ->call('run')
        ->assertForbidden();

    expect(Person::query()->where('document', 'V-7500001')->exists())->toBeFalse()
        ->and(Entry::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Sin residuos: el archivo se borra al descartar en cualquier paso
|--------------------------------------------------------------------------
*/

it('descarta el archivo en el paso de mapeo sin dejar residuo', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    $this->actingAs(importAccount('organizer'));

    $upload = csvUpload('descarte.csv', [
        ['documento', 'nombres', 'apellidos', 'genero', 'nacimiento'],
        ['V-7600001', 'Descartable', 'Dato', 'F', '1995-05-10'],
    ]);

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->assertSet('step', 'mapping')
        ->assertNotSet('token', '')
        ->call('discard')
        ->assertSet('step', 'upload')
        ->assertSet('token', '');

    importStorageIsClean();
});

it('solo con la columna del documento mapeada se puede previsualizar', function () {
    $event = makeImportEvent();
    seedImportCategories($event);
    seedImportRaceWave($event);
    $this->actingAs(importAccount('organizer'));

    $upload = csvUpload('sin-documento.csv', [
        ['nombre', 'apellido', 'sexo', 'fecha nacimiento'],
        ['Ana', 'Pérez', 'F', '1995-05-10'],
    ]);

    Livewire::test(EntryImport::class, ['event' => $event->ulid])
        ->set('file', $upload)
        ->call('upload')
        ->assertSet('mapping.document', null)
        ->call('analyze')
        ->assertHasErrors(['mapping'])
        ->assertSet('step', 'mapping')
        ->call('discard');

    importStorageIsClean();
});
