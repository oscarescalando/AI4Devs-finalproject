<?php

declare(strict_types=1);

use App\Models\BibRange;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Result;
use App\Models\TimingMark;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * TQ-057 — El seeder deja el evento demo LISTO PARA VER (a pedido del
 * usuario): llegadas del día en que corre el seed (marcas + recálculo → el
 * ranking público muestra datos), check-in parcial para los contadores del
 * tablero de salidas y rango de dorsales 100–500 en la carrera principal.
 * Todo sintético y determinista (ISSUE-155).
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    // La suite apaga el día de carrera sembrado (conteos absolutos en otros
    // tests): estas pruebas lo encienden para verificarlo.
    config(['tc-ui.demo.day_of_race' => true]);
});

it('el seeder deja llegadas, resultados, check-in y rango de dorsales', function () {
    $this->seed(DatabaseSeeder::class);

    $event = Event::query()->where('slug', 'vuela-caracas-21k')->firstOrFail();

    $marks = TimingMark::query()->where('event_id', $event->id)->count();
    $results = Result::query()->whereHas('entry', fn ($query) => $query->where('event_id', $event->id))->count();
    $checkins = Entry::query()->where('event_id', $event->id)->whereNotNull('checked_in_at')->count();
    $range = BibRange::query()->whereRelation('race', 'event_id', $event->id)->first();

    expect($marks)->toBeGreaterThan(50)
        // Una fila de resultado por llegada sembrada (sin duplicados: el
        // motor resuelve una marca por inscripción).
        ->and($results)->toBe($marks)
        ->and($checkins)->toBeGreaterThan(30)
        ->and($checkins)->toBeLessThan(Entry::query()->where('event_id', $event->id)->count())
        ->and($range)->not->toBeNull()
        ->and($range->bib_from)->toBe(100)
        ->and($range->bib_to)->toBe(500);

    // Llegadas del MISMO día del evento (la fecha del seed) y net positivo.
    $offDate = TimingMark::query()
        ->where('event_id', $event->id)
        ->whereDate('captured_at', '!=', $event->date)
        ->count();
    $nets = Result::query()
        ->whereHas('entry', fn ($query) => $query->where('event_id', $event->id))
        ->pluck('net_ms');

    expect($offDate)->toBe(0)
        ->and($nets->min())->toBeGreaterThan(0);
});

it('la pantalla pública del evento muestra llegadas tras el seed', function () {
    $this->seed(DatabaseSeeder::class);

    $event = Event::query()->where('slug', 'vuela-caracas-21k')->firstOrFail();

    $firstBib = Entry::query()
        ->where('event_id', $event->id)
        ->whereHas('result')
        ->orderBy('bib')
        ->first()
        ->bib;

    $this->get('/e/'.$event->slug)
        ->assertOk()
        ->assertSee((string) $firstBib);
});
