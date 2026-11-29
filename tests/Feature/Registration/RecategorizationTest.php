<?php

declare(strict_types=1);

use App\Actions\Registration\ApplyRecategorization;
use App\Actions\Registration\PreviewRecategorization;
use App\Jobs\Results\RecalculateEventResultsJob;
use App\Livewire\Events\EntryManager;
use App\Models\Account;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Wave;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ISSUE-164 fase 2 (TQ-038, hereda ISSUE-131) — Recategorización en bloque
 * con previsualización: el fixture mueve los RANGOS de dos categorías del
 * demo (M 20-29 pasa a 20-36 y M 30-39 queda 37-39) para que varias
 * inscripciones queden desactualizadas. La previsualización calcula el
 * antes/después con la regla única (CategoryMatch) SIN tocar la base; el
 * apply mueve SOLO las que cambian, deja intactas las «sin categoría»
 * (advertencia, no error) y dispara el job de recálculo afterCommit. Con
 * el evento cerrado rechaza con sugerencia de reapertura, sin
 * entries.manage el servidor responde 403 y sin cambios el error es
 * accionable.
 */
uses(RefreshDatabase::class);

function rcatAccount(string $role): Account
{
    $account = Account::factory()->create();
    $account->assignRole($role);

    return $account;
}

function rcatEvent(): Event
{
    $suffix = Str::lower((string) Str::ulid());

    return Event::query()->create([
        'name' => 'Recat 21K '.$suffix,
        'slug' => 'recat-21k-'.$suffix,
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'registration',
    ]);
}

/** Categorías como las del demo: M/F por década + Junior sin género. */
function rcatSeedCategories(Event $event): void
{
    foreach ([
        ['M 20-29', 20, 29],
        ['M 30-39', 30, 39],
        ['F 20-29', 20, 29],
        ['F 30-39', 30, 39],
        ['Junior', 10, 19],
    ] as [$name, $min, $max]) {
        Category::query()->create([
            'event_id' => $event->id,
            'name' => $name,
            'for_teams' => false,
            'min_age' => $min,
            'max_age' => $max,
        ]);
    }
}

/**
 * @return array{0: Race, 1: Wave}
 */
function rcatRaceWave(Event $event): array
{
    $race = Race::query()->create(['event_id' => $event->id, 'name' => '21K']);
    $wave = Wave::query()->create([
        'race_id' => $race->id,
        'name' => 'Única',
        'scheduled_start_at' => null,
        'actual_start_at' => null,
    ]);

    return [$race, $wave];
}

/** Persona cuya edad al día del evento es exactamente la pedida. */
function rcatPerson(Event $event, int $age, string $gender, string $document): Person
{
    // El nombre lleva el sufijo del documento (sin guion) para ser único
    // sin escribir el documento completo en la pantalla (INV-06).
    $suffix = str_replace('-', '', $document);

    return Person::query()->create([
        'document' => $document,
        'first_name' => 'Nombre'.$suffix,
        'last_name' => 'Apellido'.$suffix,
        'birthdate' => Carbon::parse($event->date->format('Y-m-d'))->subYears($age)->subDay()->format('Y-m-d'),
        'gender' => $gender,
    ]);
}

/**
 * Fixture del tique: 9 inscripciones sobre las categorías del demo y, con
 * $moved, DOS rangos cambiados (M 20-29 → 20-36; M 30-39 → 37-39) para
 * dejar tres filas por mover (101, 107 y 108), una sin categoría con la
 * regla nueva (106, edad 45) y una cancelada fuera del cálculo (109).
 *
 * @return array{0: Event, 1: array<int, Entry>} entrances indexadas por dorsal
 */
function rcatFixture(bool $moved = true): array
{
    $event = rcatEvent();
    rcatSeedCategories($event);
    [$race, $wave] = rcatRaceWave($event);

    $entries = [];

    // [dorsal, edad, género, categoría GUARDADA (la de su época), documento]
    foreach ([
        [101, 35, 'M', 'M 30-39', 'V-41000001'],
        [102, 25, 'M', 'M 20-29', 'V-41000002'],
        [103, 38, 'M', 'M 30-39', 'V-41000003'],
        [104, 28, 'F', 'F 20-29', 'V-41000004'],
        [105, 12, 'F', 'Junior', 'V-41000005'],
        [106, 45, 'M', 'M 30-39', 'V-41000006'],
        [107, 31, 'M', 'M 30-39', 'V-41000007'],
        [108, 24, 'M', 'M 30-39', 'V-41000008'],
        [109, 31, 'M', 'M 20-29', 'V-41000009'],
    ] as [$bib, $age, $gender, $categoryName, $document]) {
        $person = rcatPerson($event, $age, $gender, $document);

        $entries[$bib] = Entry::query()->create([
            'event_id' => $event->id,
            'category_id' => Category::query()->where('event_id', $event->id)->where('name', $categoryName)->firstOrFail()->id,
            'race_id' => $race->id,
            'wave_id' => $wave->id,
            'person_id' => $person->id,
            'team_id' => null,
            'bib' => $bib,
            'status' => $bib === 109 ? 'cancelled' : 'registered',
        ]);
    }

    if ($moved) {
        Category::query()->where('event_id', $event->id)->where('name', 'M 20-29')->update(['min_age' => 20, 'max_age' => 36]);
        Category::query()->where('event_id', $event->id)->where('name', 'M 30-39')->update(['min_age' => 37, 'max_age' => 39]);
    }

    return [$event, $entries];
}

/**
 * @return array<int, int> category_id por dorsal, para comparar antes/después
 */
function rcatCategoryMap(Event $event): array
{
    return Entry::query()->where('event_id', $event->id)->orderBy('bib')->pluck('category_id', 'bib')->all();
}

/** Ejecuta esperando el rechazo y devuelve el mensaje del servidor. */
function rcatExpectRejection(callable $callback): string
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
| Previsualización: antes/después exacto SIN mutar
|--------------------------------------------------------------------------
*/

it('calcula el antes/después por dorsal con la regla vigente y no toca la base', function () {
    [$event, $entries] = rcatFixture();
    $before = rcatCategoryMap($event);

    $preview = app(PreviewRecategorization::class)($event->ulid);

    expect($preview['summary'])->toBe(['total' => 8, 'changing' => 3, 'unmatched' => 1]);

    $rows = collect($preview['rows'])->keyBy('bib');

    // Las tres que se mueven: 35, 31 y 24 años ahora caen en M 20-29 (20-36).
    foreach ([101, 107, 108] as $bib) {
        expect($rows[$bib]['current'])->toBe('M 30-39')
            ->and($rows[$bib]['target'])->toBe('M 20-29')
            ->and($rows[$bib]['changes'])->toBeTrue()
            ->and($rows[$bib]['target_id'])->toBe(Category::query()->where('event_id', $event->id)->where('name', 'M 20-29')->firstOrFail()->id);
    }

    // Las que ya coinciden: misma categoría, sin cambio.
    expect($rows[102]['target'])->toBe('M 20-29')->and($rows[102]['changes'])->toBeFalse()
        ->and($rows[103]['target'])->toBe('M 30-39')->and($rows[103]['changes'])->toBeFalse()
        ->and($rows[104]['target'])->toBe('F 20-29')->and($rows[104]['changes'])->toBeFalse()
        ->and($rows[105]['target'])->toBe('Junior')->and($rows[105]['changes'])->toBeFalse();

    // La fila «sin categoría»: la regla nueva no cubre los 45 años → queda.
    expect($rows[106]['current'])->toBe('M 30-39')
        ->and($rows[106]['target'])->toBeNull()
        ->and($rows[106]['target_id'])->toBeNull()
        ->and($rows[106]['changes'])->toBeFalse();

    // La cancelada (109) no participa: total 8, no 9.
    expect($rows->keys()->all())->toBe([101, 102, 103, 104, 105, 106, 107, 108]);

    // Menor con iniciales en el nombre público (INV-06) y sin documento.
    $minor = $entries[105]->person;

    expect($rows[105]['athlete'])->toBe(strtoupper(substr($minor->first_name, 0, 1)).'. '.ucfirst($minor->last_name))
        ->and($rows[101]['athlete'])->toBe($entries[101]->person->publicName());

    // SIN mutar: cada inscripción conserva exactamente su categoría.
    expect(rcatCategoryMap($event))->toBe($before);
});

it('la previsualización sin rangos movidos reporta solo lo que ya estaba desactualizado', function () {
    // Sin mover rangos, el fixture conserva sus dos filas viejas: la 108
    // (M24 guardado en M 30-39) ya no coincide y la 106 (M45) nunca cupo.
    [$event] = rcatFixture(false);

    $preview = app(PreviewRecategorization::class)($event->ulid);

    expect($preview['summary'])->toBe(['total' => 8, 'changing' => 1, 'unmatched' => 1]);
});

/**
 * Evento donde TODAS las inscripciones ya coinciden con la regla vigente.
 *
 * @return array{0: Event, 1: array<int, Entry>}
 */
function rcatCleanFixture(): array
{
    $event = rcatEvent();
    rcatSeedCategories($event);
    [$race, $wave] = rcatRaceWave($event);

    $entries = [];

    foreach ([
        [201, 35, 'M', 'M 30-39', 'V-42000001'],
        [202, 25, 'M', 'M 20-29', 'V-42000002'],
        [203, 28, 'F', 'F 20-29', 'V-42000003'],
    ] as [$bib, $age, $gender, $categoryName, $document]) {
        $person = rcatPerson($event, $age, $gender, $document);

        $entries[$bib] = Entry::query()->create([
            'event_id' => $event->id,
            'category_id' => Category::query()->where('event_id', $event->id)->where('name', $categoryName)->firstOrFail()->id,
            'race_id' => $race->id,
            'wave_id' => $wave->id,
            'person_id' => $person->id,
            'team_id' => null,
            'bib' => $bib,
            'status' => 'registered',
        ]);
    }

    return [$event, $entries];
}

it('la previsualización de un evento al día reporta cero cambios y cero sin categoría', function () {
    [$event] = rcatCleanFixture();

    $preview = app(PreviewRecategorization::class)($event->ulid);

    expect($preview['summary'])->toBe(['total' => 3, 'changing' => 0, 'unmatched' => 0]);
});

/*
|--------------------------------------------------------------------------
| Apply: mueve solo las que cambian y dispara el recálculo
|--------------------------------------------------------------------------
*/

it('aplica moviendo exactamente las que cambian y disparando el job de recálculo', function () {
    Queue::fake();

    [$event, $entries] = rcatFixture();
    $m2029 = Category::query()->where('event_id', $event->id)->where('name', 'M 20-29')->firstOrFail();
    $m3039 = Category::query()->where('event_id', $event->id)->where('name', 'M 30-39')->firstOrFail();
    $f2029 = Category::query()->where('event_id', $event->id)->where('name', 'F 20-29')->firstOrFail();
    $junior = Category::query()->where('event_id', $event->id)->where('name', 'Junior')->firstOrFail();

    $count = app(ApplyRecategorization::class)($event->ulid);

    expect($count)->toBe(3)
        // Las tres que cambian aterrizan en M 20-29.
        ->and($entries[101]->fresh()->category_id)->toBe($m2029->id)
        ->and($entries[107]->fresh()->category_id)->toBe($m2029->id)
        ->and($entries[108]->fresh()->category_id)->toBe($m2029->id)
        // La «sin categoría» queda INTACTA en lo que tenía.
        ->and($entries[106]->fresh()->category_id)->toBe($m3039->id)
        // Las que ya coinciden no se tocan.
        ->and($entries[102]->fresh()->category_id)->toBe($m2029->id)
        ->and($entries[103]->fresh()->category_id)->toBe($m3039->id)
        ->and($entries[104]->fresh()->category_id)->toBe($f2029->id)
        ->and($entries[105]->fresh()->category_id)->toBe($junior->id)
        // La cancelada tampoco se toca.
        ->and($entries[109]->fresh()->category_id)->toBe($m2029->id);

    Queue::assertPushed(RecalculateEventResultsJob::class, fn (RecalculateEventResultsJob $job): bool => $job->eventId === $event->id);
});

it('apply sin cambios falla con error accionable y no dispara recálculo', function () {
    Queue::fake();

    [$event] = rcatCleanFixture();

    $message = rcatExpectRejection(fn () => app(ApplyRecategorization::class)($event->ulid));

    expect($message)->toBe('No hay nada que recategorizar: todas las inscripciones activas ya coinciden con la regla vigente.');

    Queue::assertNotPushed(RecalculateEventResultsJob::class);
});

it('bloquea el apply en un evento cerrado con sugerencia de reapertura', function () {
    [$event] = rcatFixture();
    $before = rcatCategoryMap($event);
    $event->update(['status' => 'closed']);

    $message = rcatExpectRejection(fn () => app(ApplyRecategorization::class)($event->ulid));

    expect($message)->toBe('El evento está cerrado y su clasificación es oficial: no admite recategorización. Reabre el evento para modificarla.')
        ->and(rcatCategoryMap($event))->toBe($before);
});

/*
|--------------------------------------------------------------------------
| Gestor (Livewire): botón, modal con antes/después, confirmación y toast
|--------------------------------------------------------------------------
*/

it('ofrece el botón solo con entries.manage y evento no cerrado', function () {
    [$event] = rcatFixture();

    $organizer = (string) $this->actingAs(rcatAccount('organizer'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    expect($organizer)->toContain('wire:click="startRecategorization"')
        ->toContain('>Recategorizar</span>');

    // official tiene entries.view pero no entries.manage: sin botón.
    $official = (string) $this->actingAs(rcatAccount('official'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    expect($official)->not->toContain('wire:click="startRecategorization"');

    // Cerrado: el botón desaparece (el apply revalida igual en el servidor).
    $event->update(['status' => 'closed']);

    $closed = (string) $this->actingAs(rcatAccount('organizer'))
        ->get(route('events.entries', $event->ulid))
        ->getContent();

    expect($closed)->not->toContain('wire:click="startRecategorization"');
});

it('abre el modal con el resumen, los cambios y la advertencia de sin categoría', function () {
    [$event, $entries] = rcatFixture();
    $before = rcatCategoryMap($event);

    $this->actingAs(rcatAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('startRecategorization')
        ->assertDispatched('open-recategorize-modal');

    expect($component->get('recategorization.summary'))->toBe(['total' => 8, 'changing' => 3, 'unmatched' => 1]);

    $html = (string) $component->html();

    expect($html)
        // Resumen con el N exacto que pedirá la confirmación.
        ->toContain('3 cambiarán de categoría')
        // Tabla antes/después con el badge de cambio.
        ->toContain('Cambia')
        ->toContain('M 30-39')
        ->toContain('M 20-29')
        // Advertencia de las que la regla nueva no cubre.
        ->toContain('Sin categoría con la regla vigente')
        ->toContain('#106')
        // Atleta público del menor (iniciales) y sin PII del documento.
        ->toContain('N. '.ucfirst($entries[105]->person->last_name))
        ->not->toContain($entries[105]->person->document);

    // La previsualización del modal NO mutó nada.
    expect(rcatCategoryMap($event))->toBe($before);
});

it('aplica desde el modal con toast de resultado y listado refrescado', function () {
    Queue::fake();

    [$event, $entries] = rcatFixture();

    $this->actingAs(rcatAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid]);

    $component->call('startRecategorization')
        ->call('applyRecategorization')
        ->assertDispatched('close-recategorize-modal')
        ->assertSet('recategorization', null)
        ->assertDispatched('toast', fn (string $name, array $params): bool => $params['type'] === 'success'
            && str_contains((string) $params['message'], '3 inscripciones actualizadas'));

    // El render posterior ya pinta la categoría nueva del 101 y la vieja
    // sigue para la fila sin categoría (106).
    $component->assertSee($entries[101]->person->publicName())
        ->assertSee($entries[106]->person->publicName());

    $m2029 = Category::query()->where('event_id', $event->id)->where('name', 'M 20-29')->firstOrFail();

    expect($entries[101]->fresh()->category_id)->toBe($m2029->id)
        ->and($entries[106]->fresh()->category?->name)->toBe('M 30-39');

    Queue::assertPushed(RecalculateEventResultsJob::class, fn (RecalculateEventResultsJob $job): bool => $job->eventId === $event->id);
});

it('el modal sin cambios muestra el vacío y el apply avisa por toast accionable', function () {
    [$event] = rcatCleanFixture();

    $this->actingAs(rcatAccount('organizer'));

    $component = Livewire::test(EntryManager::class, ['event' => $event->ulid]);

    $component->call('startRecategorization');

    expect((string) $component->html())->toContain('Nada que recategorizar')
        ->and($component->get('recategorization.summary'))->toBe(['total' => 3, 'changing' => 0, 'unmatched' => 0]);

    $component->call('applyRecategorization')
        ->assertDispatched('toast', type: 'error')
        ->assertNotDispatched('close-recategorize-modal');

    expect($component->get('recategorization'))->not->toBeNull();
});

it('el servidor rechaza aplicar sin entries.manage aunque la UI se salte', function () {
    [$event] = rcatFixture();
    $before = rcatCategoryMap($event);

    $this->actingAs(rcatAccount('official')); // entries.view sin manage

    Livewire::test(EntryManager::class, ['event' => $event->ulid])
        ->call('applyRecategorization')
        ->assertForbidden();

    expect(rcatCategoryMap($event))->toBe($before);
});
