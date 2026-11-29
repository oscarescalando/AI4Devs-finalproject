<?php

declare(strict_types=1);

use App\Actions\Registration\Adjustment\AddAdjustment;
use App\Actions\Registration\Adjustment\DeleteAdjustment;
use App\Actions\Registration\Adjustment\ListAdjustments;
use App\Actions\Results\RecalculateEventResults;
use App\Jobs\Results\RecalculateEventResultsJob;
use App\Livewire\Events\EntryManager;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\EntryAdjustment;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Result;
use App\Models\TimingMark;
use App\Models\Wave;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 1 (TQ-037) — Ajustes acumulables por inscripción sobre las
 * columnas reales de entry_adjustments (migración 000003: type
 * penalty|bonus|historical, delta_ms con signo, reason 255): penalty y bonus
 * cambian el net EXACTO tras el recálculo (conciliación con results), el
 * historial completo viaja en la respuesta de ListAdjustments, alta/borrado
 * físico solo en evento no cerrado y cada cambio dispara el job de recálculo
 * afterCommit (mismo patrón que las correcciones, INV-08).
 */
uses(RefreshDatabase::class);

function adjAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function adjEvent(array $attributes = []): Event
{
    $suffix = str()->random(6);

    return Event::query()->create(array_merge([
        'name' => "Ajustes Test $suffix",
        'slug' => "ajustes-test-$suffix",
        'date' => today()->format('Y-m-d'),
        'status' => 'live',
    ], $attributes));
}

function adjRace(Event $event, string $name = '21K'): Race
{
    return Race::query()->create(['event_id' => $event->id, 'name' => $name]);
}

function adjWave(Race $race, ?string $actualStart = '2026-11-23 08:00:00.000', string $name = 'Única'): Wave
{
    return Wave::query()->create([
        'race_id' => $race->id,
        'name' => $name,
        'scheduled_start_at' => '2026-11-23 08:00:00.000',
        'actual_start_at' => $actualStart,
    ]);
}

function adjEntry(Event $event, Race $race, Wave $wave, int $bib): Entry
{
    $person = Person::query()->create([
        'ulid' => strtolower((string) str()->ulid()),
        'document' => 'V-'.str()->random(8),
        'first_name' => 'Nombre'.$bib,
        'last_name' => 'Apellido'.$bib,
        'birthdate' => '1990-03-15',
        'gender' => 'M',
    ]);

    return Entry::query()->create([
        'event_id' => $event->id,
        'category_id' => Category::query()->create(['event_id' => $event->id, 'name' => 'M 30-39'])->id,
        'race_id' => $race->id,
        'wave_id' => $wave->id,
        'person_id' => $person->id,
        'team_id' => null,
        'bib' => $bib,
        'status' => 'registered',
    ]);
}

function adjMark(Event $event, Entry $entry, string $capturedAt): TimingMark
{
    return TimingMark::query()->create([
        'event_id' => $event->id,
        'entry_id' => $entry->id,
        'client_mark_id' => (string) str()->uuid(),
        'captured_at' => CarbonImmutable::parse($capturedAt),
        'device_time_ms' => CarbonImmutable::parse($capturedAt)->getTimestampMs(),
        'source' => 'station',
    ]);
}

/**
 * Evento en vivo con dos llegadas y el motor ya corrido (provisional):
 * nets base 600 000 ms (dorsal 40) y 1 200 000 ms (dorsal 41).
 *
 * @return array{0: Event, 1: Entry, 2: Entry}
 */
function adjustableEvent(): array
{
    $event = adjEvent();
    $race = adjRace($event);
    $wave = adjWave($race);
    $a = adjEntry($event, $race, $wave, 40);
    $b = adjEntry($event, $race, $wave, 41);
    adjMark($event, $a, '2026-11-23 08:10:00.000');
    adjMark($event, $b, '2026-11-23 08:20:00.000');

    (new RecalculateEventResults)($event->id);

    return [$event, $a, $b];
}

function adjNet(Entry $entry): int
{
    $result = Result::query()->where('entry_id', $entry->id)->firstOrFail();

    return (int) $result->net_ms;
}

/** Ejecuta el alta esperando el rechazo y devuelve el mensaje del servidor. */
function adjExpectRejection(callable $callback): string
{
    try {
        $callback();
    } catch (ValidationException $exception) {
        return (string) collect($exception->errors())->flatten()->first();
    }

    throw new RuntimeException('La operación debió rechazarse y no lanzó ValidationException.');
}

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Motor: penalty y bonus cambian el net exacto (conciliación con results)
|--------------------------------------------------------------------------
*/

it('un penal de +30 s y un bono de −10 s cambian el net exacto tras el recálculo', function () {
    [$event, $a, $b] = adjustableEvent();

    expect(adjNet($a))->toBe(600_000)
        ->and(adjNet($b))->toBe(1_200_000);

    app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Corte de ruta sancionado');
    (new RecalculateEventResults)($event->id);

    // El motor SUMA delta_ms: +30 000 ms exactos, la otra inscripción igual.
    expect(adjNet($a))->toBe(630_000)
        ->and(adjNet($b))->toBe(1_200_000);

    app(AddAdjustment::class)($event->ulid, $a->ulid, 'bonus', '-10', 'Bonificación por salida temprana');
    (new RecalculateEventResults)($event->id);

    // Acumulable: Σ delta_ms = +30 000 − 10 000.
    expect(adjNet($a))->toBe(620_000)
        ->and(adjNet($b))->toBe(1_200_000)
        ->and(Result::query()->pluck('status')->unique()->all())->toBe(['provisional']);
});

it('el borrado físico quita el delta del net tras el recálculo', function () {
    [$event, $a] = adjustableEvent();

    $adjustment = app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Aplicado por error');
    (new RecalculateEventResults)($event->id);
    expect(adjNet($a))->toBe(630_000);

    app(DeleteAdjustment::class)($event->ulid, $a->ulid, $adjustment->ulid);
    (new RecalculateEventResults)($event->id);

    expect(adjNet($a))->toBe(600_000)
        ->and(EntryAdjustment::query()->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| Historial completo en la respuesta de ListAdjustments
|--------------------------------------------------------------------------
*/

it('devuelve el historial completo, la suma aplicada y el estado del evento', function () {
    [$event, $a] = adjustableEvent();

    app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Corte de ruta sancionado');
    app(AddAdjustment::class)($event->ulid, $a->ulid, 'bonus', '-10.5', 'Bonificación por salida temprana');

    $context = app(ListAdjustments::class)($event->ulid, $a->ulid);

    expect($context)->not->toBeNull()
        ->and($context['bib'])->toBe(40)
        ->and($context['athlete'])->toBe('Nombre40 Apellido40')
        ->and($context['closed'])->toBeFalse()
        ->and($context['total_ms'])->toBe(19_500)
        ->and($context['total'])->toBe('+0:00:19.5')
        ->and($context['adjustments'])->toHaveCount(2);

    // La más reciente primero: el bono (−0:00:10.5) entró después.
    [$latest, $oldest] = $context['adjustments'];

    expect($latest['type'])->toBe('bonus')
        ->and($latest['delta_ms'])->toBe(-10_500)
        ->and($latest['delta'])->toBe('−0:00:10.5')
        ->and($latest['reason'])->toBe('Bonificación por salida temprana')
        ->and($latest['when'])->not->toBe('')
        ->and($oldest['type'])->toBe('penalty')
        ->and($oldest['delta_ms'])->toBe(30_000)
        ->and($oldest['delta'])->toBe('+0:00:30.0');
});

it('marca closed y así la pantalla bloquea el alta y el borrado', function () {
    [$event, $a] = adjustableEvent();

    $event->update(['status' => 'closed']);

    $context = app(ListAdjustments::class)($event->ulid, $a->ulid);

    expect($context['closed'])->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Job de recálculo tras cada cambio (mismo patrón que las correcciones)
|--------------------------------------------------------------------------
*/

it('el alta y el borrado disparan el job de recálculo del evento tras el commit', function () {
    Queue::fake();

    [$event, $a] = adjustableEvent();

    $adjustment = app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Corte de ruta sancionado');

    Queue::assertPushed(RecalculateEventResultsJob::class, fn (RecalculateEventResultsJob $job): bool => $job->eventId === $event->id);

    Queue::fake();

    app(DeleteAdjustment::class)($event->ulid, $a->ulid, $adjustment->ulid);

    Queue::assertPushed(RecalculateEventResultsJob::class, fn (RecalculateEventResultsJob $job): bool => $job->eventId === $event->id);
});

/*
|--------------------------------------------------------------------------
| Guardas y validaciones: rechazos accionables sin tocar la fila
|--------------------------------------------------------------------------
*/

it('bloquea el alta y el borrado en un evento cerrado', function () {
    [$event, $a] = adjustableEvent();

    $adjustment = app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Antes del cierre');
    $event->update(['status' => 'closed']);

    $addMessage = adjExpectRejection(fn () => app(AddAdjustment::class)($event->ulid, $a->ulid, 'bonus', '-10', 'Tardío'));
    $deleteMessage = adjExpectRejection(fn () => app(DeleteAdjustment::class)($event->ulid, $a->ulid, $adjustment->ulid));

    expect($addMessage)->toBe('El evento está cerrado y su clasificación es oficial: no admite ajustes. Reabre el evento para modificarlos.')
        ->and($deleteMessage)->toBe('El evento está cerrado y su clasificación es oficial: no admite ajustes. Reabre el evento para modificarlos.')
        ->and(EntryAdjustment::query()->count())->toBe(1);
});

it('rechaza tipo inválido, segundos mal formados o cero, y motivo vacío o largo', function (string $type, string $seconds, string $reason, string $expected) {
    [$event, $a] = adjustableEvent();

    $message = adjExpectRejection(fn () => app(AddAdjustment::class)($event->ulid, $a->ulid, $type, $seconds, $reason));

    expect($message)->toBe($expected)
        ->and(EntryAdjustment::query()->count())->toBe(0);
})->with([
    'tipo inválido' => ['credit', '30', 'Motivo válido', 'El tipo de ajuste no es válido.'],
    'segundos con dos decimales' => ['penalty', '30.25', 'Motivo válido', 'Indica los segundos con signo y hasta un decimal (p. ej. 30 o -10.5); no puede ser cero.'],
    'segundos con texto' => ['penalty', 'medio minuto', 'Motivo válido', 'Indica los segundos con signo y hasta un decimal (p. ej. 30 o -10.5); no puede ser cero.'],
    'segundos en cero' => ['penalty', '0', 'Motivo válido', 'Indica los segundos con signo y hasta un decimal (p. ej. 30 o -10.5); no puede ser cero.'],
    'cero con decimal' => ['bonus', '-0.0', 'Motivo válido', 'Indica los segundos con signo y hasta un decimal (p. ej. 30 o -10.5); no puede ser cero.'],
    'delta desorbitado' => ['historical', '999999', 'Motivo válido', 'El ajuste no puede superar 24 horas.'],
    'motivo vacío' => ['penalty', '30', '   ', 'El motivo es obligatorio (máximo 255 caracteres).'],
    'motivo largo' => ['penalty', '30', str_repeat('a', 256), 'El motivo es obligatorio (máximo 255 caracteres).'],
]);

it('rechaza un ajuste o borrado de una inscripción de otro evento', function () {
    [$event, $a] = adjustableEvent();
    $other = adjEvent(['slug' => 'otro-evento-ajustes']);

    $addMessage = adjExpectRejection(fn () => app(AddAdjustment::class)($other->ulid, $a->ulid, 'penalty', '30', 'Cross-evento'));
    $deleteMessage = adjExpectRejection(fn () => app(DeleteAdjustment::class)($other->ulid, $a->ulid, '01J00000000000000000000000'));

    expect($addMessage)->toBe('La inscripción ya no existe en este evento.')
        ->and($deleteMessage)->toBe('La inscripción ya no existe en este evento.');
});

it('el borrado de un ULID ajeno a la inscripción no resuelve', function () {
    [$event, $a, $b] = adjustableEvent();

    $adjustment = app(AddAdjustment::class)($event->ulid, $b->ulid, 'penalty', '30', 'Del dorsal 41');

    $message = adjExpectRejection(fn () => app(DeleteAdjustment::class)($event->ulid, $a->ulid, $adjustment->ulid));

    expect($message)->toBe('El ajuste ya no existe en esta inscripción.')
        ->and(EntryAdjustment::query()->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Gestor (Livewire): modal de ajustes con historial, alta y borrado
|--------------------------------------------------------------------------
*/

it('abre el modal de ajustes con el historial y la suma aplicada al net', function () {
    [$event, $a] = adjustableEvent();
    app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Corte de ruta sancionado');

    $this->actingAs(adjAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('openAdjustments', $a->ulid)
        ->assertDispatched('open-adjustment-modal');

    expect($component->get('adjustment'))->not->toBeNull()
        ->and($component->get('adjustment.adjustments'))->toHaveCount(1)
        ->and($component->get('adjustment.total'))->toBe('+0:00:30.0');
});

it('añade un ajuste desde el modal y refresca el historial', function () {
    Queue::fake();

    [$event, $a] = adjustableEvent();

    $this->actingAs(adjAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid]);
    $component->call('openAdjustments', $a->ulid)
        ->set('adjType', 'bonus')
        ->set('adjSeconds', '-10.5')
        ->set('adjReason', 'Bonificación por salida temprana')
        ->call('saveAdjustment')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    expect(EntryAdjustment::query()->count())->toBe(1)
        ->and($component->get('adjustment.adjustments'))->toHaveCount(1)
        ->and($component->get('adjustment.total'))->toBe('−0:00:10.5');

    Queue::assertPushed(RecalculateEventResultsJob::class, fn (RecalculateEventResultsJob $job): bool => $job->eventId === $event->id);
});

it('borra un ajuste desde el modal con confirmación y refresca el historial', function () {
    Queue::fake();

    [$event, $a] = adjustableEvent();
    $adjustment = app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Aplicado por error');

    $this->actingAs(adjAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid]);
    $component->call('openAdjustments', $a->ulid)
        ->call('removeAdjustment', $adjustment->ulid)
        ->assertDispatched('toast');

    expect(EntryAdjustment::query()->count())->toBe(0)
        ->and($component->get('adjustment.adjustments'))->toHaveCount(0)
        ->and($component->get('adjustment.total'))->toBe('0:00:00.0');

    Queue::assertPushed(RecalculateEventResultsJob::class, fn (RecalculateEventResultsJob $job): bool => $job->eventId === $event->id);
});

it('el servidor rechaza alta y borrado sin entries.manage aunque la UI se salte', function () {
    [$event, $a] = adjustableEvent();
    $adjustment = app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Del organizador');

    $this->actingAs(adjAccount('official')); // entries.view sin manage

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->set('adjType', 'penalty')
        ->set('adjSeconds', '30')
        ->set('adjReason', 'Intento del juez')
        ->call('saveAdjustment')
        ->assertForbidden();

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('removeAdjustment', $adjustment->ulid)
        ->assertForbidden();

    expect(EntryAdjustment::query()->count())->toBe(1);
});

it('en evento cerrado el modal informa y no ofrece alta ni borrado', function () {
    [$event, $a] = adjustableEvent();
    app(AddAdjustment::class)($event->ulid, $a->ulid, 'penalty', '30', 'Antes del cierre');
    $event->update(['status' => 'closed']);

    $this->actingAs(adjAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid]);
    $component->call('openAdjustments', $a->ulid);

    expect($component->get('adjustment.closed'))->toBeTrue();

    $html = (string) $component->html();

    expect($html)->toContain('El evento está cerrado y su clasificación es oficial')
        ->not->toContain('Añadir ajuste');
});

it('la fila del gestor ofrece el botón de ajustes a quien ve inscripciones', function () {
    [$event, $a] = adjustableEvent();

    $html = (string) $this->actingAs(adjAccount('organizer'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    expect($html)->toContain('Ajustes de tiempo');

    $official = (string) $this->actingAs(adjAccount('official'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    // official tiene entries.view: el historial es visible para él también.
    expect($official)->toContain('Ajustes de tiempo');
});
