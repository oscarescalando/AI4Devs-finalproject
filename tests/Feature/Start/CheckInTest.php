<?php

declare(strict_types=1);

use App\Actions\Start\CheckInEntry;
use App\Actions\Start\ListWaveBoard;
use App\Actions\Start\ListWaveCheckIn;
use App\Actions\Start\UncheckInEntry;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\TimingMark;
use App\Models\Wave;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * ISSUE-165 (TQ-042, heredada ISSUE-052) — Check-in del día de carrera:
 * columna `checked_in_at` por migración reversible, confirmar/desmarcar
 * con la hora del SERVIDOR (idempotente al re-confirmar), contadores
 * Confirmados/Finalizados sobre el TOTAL de la oleada (RF-16, con >100
 * inscritos paginados), Finalizados = llegadas efectivas (duplicadas y
 * anuladas no suman), 403 sin start.manage y bloqueo en evento cerrado
 * con la salida operativa de reabrir.
 */
uses(RefreshDatabase::class);

function checkinAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function checkinDemoEvent(): Event
{
    return Event::query()->where('slug', 'vuela-caracas-21k')->firstOrFail();
}

function checkinDemoEntry(Event $event): ?Entry
{
    return Entry::query()->where('event_id', $event->id)->orderBy('bib')->first();
}

/**
 * Evento con una oleada masiva (120 inscritos) y una corta (3): los
 * contadores deben dar el TOTAL de cada oleada, jamás la página de 10
 * que muestra la lista de check-in (RF-16).
 *
 * @return array{0: Event, 1: Wave, 2: Wave}
 */
function checkinMassiveEvent(): array
{
    $event = Event::query()->create([
        'name' => 'Masiva Check 10K',
        'slug' => 'masiva-check-10k-prueba',
        'date' => '2026-12-06',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
    $race = Race::query()->create(['event_id' => $event->id, 'name' => '10K']);
    $category = Category::query()->create([
        'event_id' => $event->id,
        'name' => 'General',
        'for_teams' => false,
        'min_age' => 18,
        'max_age' => null,
    ]);

    $massive = Wave::query()->create(['race_id' => $race->id, 'name' => 'Masiva', 'scheduled_start_at' => '2026-12-06 07:00:00']);
    $short = Wave::query()->create(['race_id' => $race->id, 'name' => 'Corta', 'scheduled_start_at' => '2026-12-06 07:30:00']);

    $bib = 1;
    foreach ([[$massive, 120], [$short, 3]] as [$wave, $count]) {
        foreach (range(1, $count) as $i) {
            Entry::query()->create([
                'event_id' => $event->id,
                'category_id' => $category->id,
                'race_id' => $race->id,
                'wave_id' => $wave->id,
                'person_id' => Person::factory()->create()->id,
                'team_id' => null,
                'bib' => $bib++,
                'status' => 'registered',
            ]);
        }
    }

    return [$event, $massive, $short];
}

/**
 * Evento pequeño con personas nombradas para la búsqueda: dorsal exacto,
 * nombre parcial y el nombre público de un menor (iniciales, INV-06).
 *
 * @return array{0: Event, 1: Wave}
 */
function checkinNamedEvent(): array
{
    $event = Event::query()->create([
        'name' => 'Búsqueda 5K',
        'slug' => 'busqueda-5k-prueba',
        'date' => '2026-12-06',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
    $race = Race::query()->create(['event_id' => $event->id, 'name' => '5K']);
    $category = Category::query()->create(['event_id' => $event->id, 'name' => 'General', 'for_teams' => false]);
    $wave = Wave::query()->create(['race_id' => $race->id, 'name' => 'Única', 'scheduled_start_at' => '2026-12-06 07:00:00']);

    $people = [
        [Person::factory()->create(['first_name' => 'María', 'last_name' => 'Fernández']), 101],
        [Person::factory()->minor()->create(['first_name' => 'José', 'last_name' => 'Pérez']), 102],
        [Person::factory()->create(['first_name' => 'Ana', 'last_name' => 'Torres']), 103],
    ];

    foreach ($people as [$person, $bib]) {
        Entry::query()->create([
            'event_id' => $event->id,
            'category_id' => $category->id,
            'race_id' => $race->id,
            'wave_id' => $wave->id,
            'person_id' => $person->id,
            'team_id' => null,
            'bib' => $bib,
            'status' => 'registered',
        ]);
    }

    return [$event, $wave];
}

/** Marca de meta sintética (append-only: se crea, jamás se edita). */
function checkinMark(Event $event, Entry $entry, string $capturedAt): TimingMark
{
    return TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entry->id,
        'client_mark_id' => (string) Str::uuid(),
        'captured_at' => $capturedAt,
        'device_time_ms' => CarbonImmutable::parse($capturedAt)->getTimestampMs(),
        'source' => 'station',
    ]);
}

/** ¿Existe la columna checked_in_at en entries? (information_schema) */
function checkinColumnExists(): bool
{
    return DB::selectOne(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'entries\' AND COLUMN_NAME = \'checked_in_at\''
    ) !== null;
}

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Esquema (migración reversible, G6)
|--------------------------------------------------------------------------
*/

it('tiene checked_in_at timestamp nullable justo tras status', function () {
    $columns = collect(DB::select(
        'SELECT COLUMN_NAME AS name, IS_NULLABLE AS nullable, COLUMN_TYPE AS type, ORDINAL_POSITION AS ordinal
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'entries\' AND COLUMN_NAME IN (\'status\', \'checked_in_at\')'
    ))->keyBy('name');

    expect($columns)->toHaveCount(2)
        ->and($columns['checked_in_at']->nullable)->toBe('YES')
        ->and($columns['checked_in_at']->type)->toBe('timestamp')
        // up() la añade ->after('status'): posición relativa verificada en el motor.
        ->and((int) $columns['checked_in_at']->ordinal)->toBe((int) $columns['status']->ordinal + 1);
});

it('la migración del check-in es reversible: down elimina la columna', function () {
    // --path (no --step): la reversa apunta a ESTA migración aunque existan
    // otras posteriores (p. ej. exports, TQ-049).
    $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_28_000001_add_checked_in_at_to_entries.php'])->assertExitCode(0);

    expect(checkinColumnExists())->toBeFalse();

    $this->artisan('migrate')->assertExitCode(0);

    expect(checkinColumnExists())->toBeTrue();

    // El DDL del rollback compromete la transacción de RefreshDatabase:
    // se deja la base recién migrada y VACÍA para que el beforeEach del
    // resto de la suite vuelva a sembrar sin duplicados.
    $this->artisan('migrate:fresh')->assertExitCode(0);
});

/*
|--------------------------------------------------------------------------
| Toggle confirmar/desmarcar (hora del servidor, idempotente)
|--------------------------------------------------------------------------
*/

it('confirma y desmarca el check-in con la hora del servidor, y re-confirmar actualiza la marca', function () {
    $event = checkinDemoEvent();
    $entry = checkinDemoEntry($event);

    // La autorización vive en el Volt (Gate start.manage), no en la Action.
    $this->actingAs(checkinAccount('official'));

    $this->travelTo(CarbonImmutable::parse('2026-12-06 06:15:30'));

    Livewire::test('events.start-board', ['event' => $event])
        ->call('checkIn', $entry->ulid)
        ->assertDispatched('toast', type: 'success');

    $checked = $entry->fresh()->checked_in_at;
    expect($checked)->not->toBeNull()
        ->and($checked->format('Y-m-d H:i:s'))->toBe('2026-12-06 06:15:30');

    // Re-checkin idempotente: éxito informativo y la marca se actualiza a
    // la última confirmación (el oficial repasa el mismo dorsal en el arco).
    $this->travelTo(CarbonImmutable::parse('2026-12-06 06:40:00'));

    Livewire::test('events.start-board', ['event' => $event])
        ->call('checkIn', $entry->ulid)
        ->assertDispatched('toast', type: 'info');

    expect($entry->fresh()->checked_in_at->format('Y-m-d H:i:s'))->toBe('2026-12-06 06:40:00');

    // Desmarcar: la inscripción vuelve a Pendiente (reversible).
    Livewire::test('events.start-board', ['event' => $event])
        ->call('uncheckIn', $entry->ulid)
        ->assertDispatched('toast', type: 'success');

    expect($entry->fresh()->checked_in_at)->toBeNull();

    // Desmarcar lo no confirmado: error de negocio consumible, no excepción.
    Livewire::test('events.start-board', ['event' => $event])
        ->call('uncheckIn', $entry->ulid)
        ->assertDispatched('toast', type: 'danger');

    $this->travelBack();
});

it('las guardas de las Actions lanzan ValidationException sin escribir', function () {
    $event = checkinDemoEvent();

    // ULID que no existe en el evento: error de negocio, no 404.
    $ghost = (string) Str::ulid();
    expect(fn () => app(CheckInEntry::class)($event, $ghost))->toThrow(ValidationException::class)
        ->and(fn () => app(UncheckInEntry::class)($event, $ghost))->toThrow(ValidationException::class);

    $entry = checkinDemoEntry($event);
    expect(fn () => app(UncheckInEntry::class)($event, $entry->ulid))->toThrow(ValidationException::class)
        ->and($entry->fresh()->checked_in_at)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Contadores sobre el TOTAL (RF-16) y finalizados = llegadas efectivas
|--------------------------------------------------------------------------
*/

it('cuenta confirmados y finalizados sobre el TOTAL de la oleada, no de la página', function () {
    [$event, $massive, $short] = checkinMassiveEvent();

    /** @var Collection<int, Entry> $entries */
    $entries = Entry::query()->where('wave_id', $massive->id)->orderBy('bib')->get();

    foreach ($entries->take(7) as $entry) {
        app(CheckInEntry::class)($event, $entry->ulid);
    }

    // Llegadas: tres inscripciones con marca efectiva; una de ellas trae
    // además una duplicada posterior (MIN gana, no suma) y una cuarta tiene
    // su marca ANULADA por corrección (fuera del cálculo) → finalizados 3.
    checkinMark($event, $entries[0], '2026-12-06 07:10:00.000');
    checkinMark($event, $entries[0], '2026-12-06 07:12:00.000');
    checkinMark($event, $entries[1], '2026-12-06 07:10:30.000');
    checkinMark($event, $entries[2], '2026-12-06 07:11:00.000');
    $voided = checkinMark($event, $entries[3], '2026-12-06 07:11:30.000');

    DB::table('timing_mark_corrections')->insert([
        'ulid' => (string) Str::ulid(),
        'timing_mark_id' => $voided->id,
        'operation' => 'void',
        'reason' => 'prueba: llegada anulada',
        'account_id' => null,
        'before_after' => json_encode(['before' => ['entry_id' => $voided->entry_id], 'after' => ['voided' => true]]),
        'created_at' => now(),
    ]);

    $rows = app(ListWaveBoard::class)($event);

    expect($rows[0]['ulid'])->toBe($massive->ulid)
        ->and($rows[0]['entries_total'])->toBe(120)
        ->and($rows[0]['entries_confirmed'])->toBe(7)
        ->and($rows[0]['entries_finished'])->toBe(3)
        ->and($rows[1]['entries_total'])->toBe(3)
        ->and($rows[1]['entries_confirmed'])->toBe(0)
        ->and($rows[1]['entries_finished'])->toBe(0);

    // La lista de check-in pagina de 10: los contadores de arriba no
    // pueden venir de ella (RF-16).
    $page = app(ListWaveCheckIn::class)($event, $massive->ulid);
    expect($page->count())->toBe(10)
        ->and($page->total())->toBe(120)
        ->and($page->currentPage())->toBe(1);

    // La pantalla pinta los contadores por oleada y, al abrir su sección,
    // el resumen exacto sobre el TOTAL (una sección abierta a la vez).
    $board = Livewire::test('events.start-board', ['event' => $event])
        ->call('toggleCheckin', $massive->ulid);

    $board->assertSee('Inscritos 120 · Confirmados 7 · Finalizados 3')
        ->assertSee('Confirmados')
        ->assertSee('Finalizados');

    Livewire::test('events.start-board', ['event' => $event])
        ->call('toggleCheckin', $short->ulid)
        ->assertSee('Inscritos 3 · Confirmados 0 · Finalizados 0');
});

it('la lista paginada de check-in muestra la hora y el toggle por fila', function () {
    [$event, $massive] = checkinMassiveEvent();

    $this->actingAs(checkinAccount('organizer'));

    $this->travelTo(CarbonImmutable::parse('2026-12-06 06:20:00'));

    $entries = Entry::query()->where('wave_id', $massive->id)->orderBy('bib')->get();
    app(CheckInEntry::class)($event, $entries[0]->ulid);

    $component = Livewire::test('events.start-board', ['event' => $event])
        ->call('toggleCheckin', $massive->ulid);

    // La hora la pone el servidor (app.timezone = America/Caracas) y se
    // pinta en la zona del evento (spec/09-ui-estilo.md §8).
    $component->assertSee(__('ui.events.checkin_state_confirmed'))
        ->assertSee(__('ui.events.checkin_state_pending'))
        ->assertSee(__('ui.events.checkin_confirm'))
        ->assertSee(__('ui.events.checkin_unconfirm'))
        ->assertSee('06:20:00.000');

    $page = app(ListWaveCheckIn::class)($event, $massive->ulid);
    expect($page->items()[0]['checked_in'])->toBe('06:20:00.000')
        ->and($page->items()[1]['checked_in'])->toBeNull();

    $this->travelBack();
});

/*
|--------------------------------------------------------------------------
| Autorización y evento cerrado
|--------------------------------------------------------------------------
*/

it('rechaza con 403 sin start.manage aunque la UI se salte', function () {
    $event = checkinDemoEvent();
    $entry = checkinDemoEntry($event);

    // El cronometrador tiene marks.view/marks.manage pero NO start.manage
    // (RolesPermissionsSeeder): la ruta 403 y el Gate de la acción también.
    $this->actingAs(checkinAccount('timekeeper'))
        ->get(route('events.start', $event))
        ->assertForbidden();

    Livewire::test('events.start-board', ['event' => $event])
        ->call('checkIn', $entry->ulid)
        ->assertForbidden();

    Livewire::test('events.start-board', ['event' => $event])
        ->call('uncheckIn', $entry->ulid)
        ->assertForbidden();

    expect($entry->fresh()->checked_in_at)->toBeNull();
});

it('bloquea el check-in en evento cerrado con un mensaje que sugiere reabrir', function () {
    $event = checkinDemoEvent();
    $entry = checkinDemoEntry($event);

    // Confirmación previa: al cerrar también se congela desmarcar.
    $this->travelTo(CarbonImmutable::parse('2026-12-06 06:10:00'));
    app(CheckInEntry::class)($event, $entry->ulid);
    $this->travelBack();

    $event->forceFill(['status' => 'closed'])->save();

    try {
        app(CheckInEntry::class)($event, $entry->ulid);
        $this->fail('CheckInEntry debió rechazar en evento cerrado');
    } catch (ValidationException $exception) {
        expect((string) collect($exception->errors())->flatten()->first())->toContain('Reabre el evento');
    }

    try {
        app(UncheckInEntry::class)($event, $entry->ulid);
        $this->fail('UncheckInEntry debió rechazar en evento cerrado');
    } catch (ValidationException $exception) {
        expect((string) collect($exception->errors())->flatten()->first())->toContain('Reabre el evento');
    }

    // Nada cambió: la confirmación original queda congelada.
    expect($entry->fresh()->checked_in_at?->format('Y-m-d H:i:s'))->toBe('2026-12-06 06:10:00');

    // La pantalla lo consume como toast y avisa el bloqueo en la sección
    // abierta de la oleada (badge de evento cerrado).
    $this->actingAs(checkinAccount('organizer'));

    Livewire::test('events.start-board', ['event' => $event])
        ->call('checkIn', $entry->ulid)
        ->assertDispatched('toast', type: 'danger');

    $wave = Wave::query()->whereRelation('race', 'event_id', $event->id)->orderBy('scheduled_start_at')->firstOrFail();

    Livewire::test('events.start-board', ['event' => $event])
        ->call('toggleCheckin', $wave->ulid)
        ->assertSee(__('ui.events.checkin_closed_note'))
        ->assertDontSee(__('ui.events.checkin_confirm')); // sin toggle con el evento cerrado
});

/*
|--------------------------------------------------------------------------
| Búsqueda de la lista (dorsal exacto / nombre parcial / INV-06)
|--------------------------------------------------------------------------
*/

it('busca por dorsal exacto y nombre parcial, y enmascara a los menores (INV-06)', function () {
    [$event, $wave] = checkinNamedEvent();

    // Dorsal exacto: el menor sale por su nombre público con iniciales.
    $byBib = app(ListWaveCheckIn::class)($event, $wave->ulid, '102');
    expect($byBib->total())->toBe(1)
        ->and($byBib->items()[0]['bib'])->toBe(102)
        ->and($byBib->items()[0]['athlete'])->toBe('J. Pérez');

    // Nombre parcial (apellido): LIKE sobre nombre/apellido/completo.
    $byName = app(ListWaveCheckIn::class)($event, $wave->ulid, 'Fernández');
    expect($byName->total())->toBe(1)
        ->and($byName->items()[0]['athlete'])->toBe('María Fernández');

    // Coincidencia por nombre de pila parcial dentro del completo.
    $byFull = app(ListWaveCheckIn::class)($event, $wave->ulid, 'María Fern');
    expect($byFull->total())->toBe(1)
        ->and($byFull->items()[0]['bib'])->toBe(101);

    // Sin resultados y comodines escapados: % no desbloquea el LIKE.
    expect(app(ListWaveCheckIn::class)($event, $wave->ulid, '9999')->total())->toBe(0)
        ->and(app(ListWaveCheckIn::class)($event, $wave->ulid, '%')->total())->toBe(0);

    // La oleada de otro evento no existe para esta lista: error de negocio.
    expect(fn () => app(ListWaveCheckIn::class)($event, (string) Str::ulid(), ''))->toThrow(ValidationException::class);
});
