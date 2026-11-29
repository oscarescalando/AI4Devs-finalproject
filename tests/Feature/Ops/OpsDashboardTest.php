<?php

declare(strict_types=1);

use App\Actions\Ops\GetOpsMetrics;
use App\Actions\Ops\GetSystemHealth;
use App\Actions\Results\RecalculateEventResults;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\TimingMark;
use App\Models\Wave;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/**
 * RNF-24 (TQ-053, plan TQ-051) — Métricas de operación y health checks:
 * el operador del evento ve números REALES derivados del sistema (marcas
 * recientes, edad de la última marca, inscripciones con marca sin resultado
 * = recálculo pendiente, profundidad de cola) y el estado de la
 * infraestructura (BD, Redis, Reverb). Cero cálculo en pantalla: todo sale
 * de las Actions (ADR-011/012).
 */
uses(RefreshDatabase::class);

function opsAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function opsEvent(): Event
{
    $suffix = str()->random(6);

    return Event::query()->create([
        'name' => "Ops $suffix",
        'slug' => "ops-$suffix",
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
}

/** Marca de llegada para una inscripción nueva del evento, hace N segundos. */
function opsMark(Event $event, int $secondsAgo): void
{
    $race = Race::query()->firstOrCreate(['event_id' => $event->id, 'name' => '21K']);
    $wave = Wave::query()->firstOrCreate(
        ['race_id' => $race->id, 'name' => 'General'],
        ['scheduled_start_at' => '2026-12-05 08:00:00.000', 'actual_start_at' => '2026-12-05 08:00:00.000'],
    );
    $suffix = str()->random(8);

    $entry = Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->firstOrCreate(['event_id' => $event->id, 'name' => 'M 30-39'])->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => Person::query()->create([
            'document' => "V-$suffix",
            'first_name' => 'Nombre'.$suffix,
            'last_name' => 'Apellido'.$suffix,
            'birthdate' => '1990-01-01',
            'gender' => 'M',
        ])->id,
        'team_id' => null,
        'bib' => random_int(1000, 9999),
        'status' => 'registered',
    ]);

    $at = now()->subSeconds($secondsAgo);

    TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entry->id,
        'client_mark_id' => (string) Str::uuid(),
        'captured_at' => $at,
        'device_time_ms' => $at->getTimestampMs(),
        'source' => 'station',
    ]);
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Métricas derivadas del sistema (cero cálculo en pantalla)
|--------------------------------------------------------------------------
*/

it('las métricas distinguen lo reciente, lo del día y lo pendiente', function () {
    $event = opsEvent();

    opsMark($event, 30); // reciente
    (new RecalculateEventResults)($event->id); // el motor la procesa

    opsMark($event, 3 * 3600); // vieja SIN recálculo: queda pendiente

    $metrics = app(GetOpsMetrics::class)($event);

    expect($metrics['marks_last_1h'])->toBe(1)
        ->and($metrics['marks_last_24h'])->toBe(2)
        ->and($metrics['last_mark_age'])->toBeInt()->toBeLessThan(60)
        ->and($metrics['recalc_pending'])->toBe(1)
        ->and($metrics['queue_depth'])->toBeInt();
});

it('el panel de operación las pinta y autentica como el resto del panel', function () {
    $event = opsEvent();
    opsMark($event, 30);

    $html = (string) $this->actingAs(opsAccount('organizer'))
        ->get(route('events.ops', $event->ulid))
        ->getContent();

    expect($html)
        ->toContain(__('ui.events.ops_title'))
        ->toContain(__('ui.events.ops_kpi_marks_1h'))
        ->toContain(__('ui.events.ops_health'));

    // Sin results.view: 403.
    $this->actingAs(opsAccount('timekeeper'))
        ->get(route('events.ops', $event->ulid))
        ->assertForbidden();
});

it('el panel de operación redirige al login a invitados', function () {
    $event = opsEvent();

    $this->get(route('events.ops', $event->ulid))
        ->assertRedirect(route('login'));
});

/*
|--------------------------------------------------------------------------
| Health checks (RNF-24): BD, Redis, Reverb
|--------------------------------------------------------------------------
*/

it('el health check reporta la BD y booleanos para Redis y Reverb', function () {
    $health = app(GetSystemHealth::class)();

    expect($health['database'])->toBeTrue()       // la suite corre contra MySQL real
        ->and($health['redis'])->toBeBool()
        ->and($health['reverb'])->toBeBool();
});

it('la comprobación tcp distingue un puerto cerrado', function () {
    expect(GetSystemHealth::tcp('127.0.0.1', 1))->toBeFalse();
});
