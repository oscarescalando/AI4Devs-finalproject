<?php

declare(strict_types=1);

use App\Actions\Events\CloseEvent;
use App\Actions\Events\ReopenEvent;
use App\Actions\Results\RecalculateEventResults;
use App\Broadcasting\EventReopened;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Result;
use App\Models\TimingMark;
use App\Models\Wave;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 1 (TQ-037) — Reversibilidad del cierre: ReopenEvent pasa
 * closed → live, recalcula SÍNCRONO (results vuelven a provisional por
 * estado, INV-07) y emite event.reopened dual (ops + pública sin PII)
 * retenida hasta el commit (ADR-013). Mismo permiso que cerrar:
 * results.publish (organizer/superadmin sí, official no). El ciclo
 * cerrar → reabrir → cerrar restaura la clasificación oficial.
 */
uses(RefreshDatabase::class);

function reopAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function reopEvent(array $attributes = []): Event
{
    $suffix = str()->random(6);

    return Event::query()->create(array_merge([
        'name' => "Reopen Test $suffix",
        'slug' => "reopen-test-$suffix",
        'date' => today()->format('Y-m-d'),
        'status' => 'live',
    ], $attributes));
}

/**
 * Evento con las guardas del cierre cumplidas: salida real + dos llegadas
 * (nets base 600 000 y 1 200 000 ms).
 *
 * @return array{0: Event, 1: Entry, 2: Entry}
 */
function reopenableEvent(): array
{
    $event = reopEvent();
    $race = Race::query()->create(['event_id' => $event->id, 'name' => '21K']);
    $wave = Wave::query()->create([
        'race_id' => $race->id,
        'name' => 'Única',
        'scheduled_start_at' => '2026-11-23 08:00:00.000',
        'actual_start_at' => '2026-11-23 08:00:00.000',
    ]);

    $entries = [];
    foreach ([40, 41] as $bib) {
        $person = Person::query()->create([
            'ulid' => strtolower((string) str()->ulid()),
            'document' => 'V-'.str()->random(8),
            'first_name' => 'Nombre'.$bib,
            'last_name' => 'Apellido'.$bib,
            'birthdate' => '1990-03-15',
            'gender' => 'M',
        ]);

        $entries[] = Entry::query()->create([
            'event_id' => $event->id,
            'category_id' => Category::query()->create(['event_id' => $event->id, 'name' => "M 30-39 $bib"])->id,
            'race_id' => $race->id,
            'wave_id' => $wave->id,
            'person_id' => $person->id,
            'team_id' => null,
            'bib' => $bib,
            'status' => 'registered',
        ]);
    }

    TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entries[0]->id,
        'client_mark_id' => (string) str()->uuid(),
        'captured_at' => CarbonImmutable::parse('2026-11-23 08:10:00.000'),
        'device_time_ms' => CarbonImmutable::parse('2026-11-23 08:10:00.000')->getTimestampMs(),
        'source' => 'station',
    ]);
    TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entries[1]->id,
        'client_mark_id' => (string) str()->uuid(),
        'captured_at' => CarbonImmutable::parse('2026-11-23 08:20:00.000'),
        'device_time_ms' => CarbonImmutable::parse('2026-11-23 08:20:00.000')->getTimestampMs(),
        'source' => 'station',
    ]);

    return [$event, $entries[0], $entries[1]];
}

/** Evento ya CERRADO con clasificación oficial (CloseEvent real). */
function closedEvent(): Event
{
    [$event] = reopenableEvent();

    app(CloseEvent::class)($event);

    return $event;
}

/** Ejecuta la reapertura esperando el rechazo y devuelve el mensaje. */
function reopExpectRejection(Event $event): string
{
    try {
        app(ReopenEvent::class)($event);
    } catch (ValidationException $exception) {
        return (string) collect($exception->errors())->flatten()->first();
    }

    throw new RuntimeException('La reapertura debió rechazarse y no lanzó ValidationException.');
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Reapertura feliz: closed → live con resultados provisionales
|--------------------------------------------------------------------------
*/

it('reabre el evento: status live y results vuelven a provisional conciliados', function () {
    $event = closedEvent();

    $official = Result::query()->get()
        ->map(fn (Result $r) => [$r->entry_id, $r->net_ms, $r->rank_general])
        ->all();

    $result = app(ReopenEvent::class)($event);

    expect($event->fresh()->status)->toBe('live')
        ->and($result)->toBe(['status' => 'live', 'results' => 2])
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['provisional'])
        // Conciliación inversa (INV-07): los nets y posiciones NO cambian,
        // solo dejan de ser oficiales.
        ->and(Result::query()->get()
            ->map(fn (Result $r) => [$r->entry_id, $r->net_ms, $r->rank_general])
            ->all())->toBe($official);
});

it('encola event.reopened en ambos canales tras la reapertura', function () {
    Queue::fake();

    $event = closedEvent();

    app(ReopenEvent::class)($event);

    Queue::assertPushedOn('broadcast', BroadcastEvent::class);

    $reopened = [];
    Queue::pushed(BroadcastEvent::class, function (BroadcastEvent $job) use (&$reopened): void {
        if ($job->event instanceof EventReopened) {
            $reopened[] = $job->event;
        }
    });

    expect($reopened)->toHaveCount(2);

    $ops = array_values(array_filter($reopened, static fn ($b): bool => ! $b->public));
    $public = array_values(array_filter($reopened, static fn ($b): bool => $b->public));

    expect($ops)->toHaveCount(1)
        ->and($public)->toHaveCount(1)
        ->and($ops[0]->broadcastAs())->toBe('event.reopened')
        ->and($ops[0]->broadcastOn())->toHaveCount(1)
        ->and($ops[0]->broadcastOn()[0]->name)->toBe("private-event.{$event->ulid}.ops")
        ->and($public[0]->broadcastOn()[0]->name)->toBe("event.{$event->ulid}.public");

    // Contrato sin PII: {eventUlid, seq, reopenedAt} — nada de personas.
    foreach ([$ops[0], $public[0]] as $variant) {
        $payload = $variant->broadcastWith();

        expect(array_keys($payload))->toBe(['eventUlid', 'seq', 'reopenedAt'])
            ->and($payload['eventUlid'])->toBe($event->ulid)
            ->and($payload['seq'])->toBeNull()
            ->and($payload['reopenedAt'])->toBeInt();
    }
});

it('retiene la emisión de la reapertura hasta el commit de la transacción', function () {
    Queue::fake();

    // Cerrado SIN CloseEvent: su event.closed no contamina la cola falsa.
    [$event] = reopenableEvent();
    $event->update(['status' => 'closed']);

    DB::beginTransaction();
    app(ReopenEvent::class)($event);

    Queue::assertNotPushed(BroadcastEvent::class);

    DB::commit();

    Queue::assertPushedOn('broadcast', BroadcastEvent::class);
    expect($event->fresh()->status)->toBe('live');
});

it('un rollback de la reapertura no cambia el estado ni emite nada', function () {
    Queue::fake();

    [$event] = reopenableEvent();
    $event->update(['status' => 'closed']);
    (new RecalculateEventResults)($event->id); // clasificación oficial

    DB::beginTransaction();
    app(ReopenEvent::class)($event);
    DB::rollBack();

    Queue::assertNotPushed(BroadcastEvent::class);
    expect($event->fresh()->status)->toBe('closed')
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['official']);
});

/*
|--------------------------------------------------------------------------
| Guardas: solo un evento cerrado puede reabrirse
|--------------------------------------------------------------------------
*/

it('rechaza reabrir un evento que no está cerrado', function (string $status) {
    [$event] = reopenableEvent();
    $event->update(['status' => $status]);

    $message = reopExpectRejection($event);

    expect($message)->toBe('Solo un evento cerrado puede reabrirse (está en estado '.__("ui.events.status.{$status}").').')
        ->and($event->fresh()->status)->toBe($status);
})->with(['draft', 'registration', 'live', 'finished']);

/*
|--------------------------------------------------------------------------
| Hub: botón con results.publish y ejecución por Livewire
|--------------------------------------------------------------------------
*/

it('el hub muestra Reabrir solo en cerrado y a quien publica', function () {
    $event = closedEvent();

    $organizer = (string) $this->actingAs(reopAccount('organizer'))
        ->get(route('events.show', $event->ulid))
        ->getContent();

    expect($organizer)->toContain('Reabrir evento')
        ->not->toContain('Cerrar evento');

    $official = (string) $this->actingAs(reopAccount('official'))
        ->get(route('events.show', $event->ulid))
        ->getContent();

    // official ve la clasificación (results.view) pero no publica ni reabre.
    expect($official)->not->toContain('Reabrir evento');

    [$live] = reopenableEvent();

    $liveHtml = (string) $this->actingAs(reopAccount('organizer'))
        ->get(route('events.show', $live->ulid))
        ->getContent();

    expect($liveHtml)->toContain('Cerrar evento')
        ->not->toContain('Reabrir evento');
});

it('el servidor rechaza reabrir desde el hub sin results.publish', function () {
    $event = closedEvent();

    $this->actingAs(reopAccount('official')); // results.view sin publish

    Livewire::test('events.event-hub', ['event' => $event])
        ->call('reopen')
        ->assertForbidden();

    expect($event->fresh()->status)->toBe('closed')
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['official']);
});

it('el hub reabre el evento por Livewire con confirmación previa', function () {
    Queue::fake();

    $event = closedEvent();

    $this->actingAs(reopAccount('organizer'));

    Livewire::test('events.event-hub', ['event' => $event])
        ->call('reopen')
        ->assertDispatched('toast');

    expect($event->fresh()->status)->toBe('live')
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['provisional']);
});

/*
|--------------------------------------------------------------------------
| Ciclo completo: cerrar → reabrir → cerrar vuelve a oficial
|--------------------------------------------------------------------------
*/

it('el ciclo cerrar → reabrir → cerrar deja la clasificación oficial de nuevo', function () {
    [$event, $a, $b] = reopenableEvent();

    app(CloseEvent::class)($event);

    $official = Result::query()->get()
        ->map(fn (Result $r) => [$r->entry_id, $r->net_ms, $r->rank_general])
        ->all();

    expect($event->fresh()->status)->toBe('closed')
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['official']);

    app(ReopenEvent::class)($event);

    expect($event->fresh()->status)->toBe('live')
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['provisional']);

    $again = app(CloseEvent::class)($event);

    expect($again)->toBe(['status' => 'closed', 'results' => 2])
        ->and($event->fresh()->status)->toBe('closed')
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['official'])
        ->and(Result::query()->get()
            ->map(fn (Result $r) => [$r->entry_id, $r->net_ms, $r->rank_general])
            ->all())->toBe($official);
});
