<?php

declare(strict_types=1);

use App\Models\Entry;
use App\Models\Event;
use App\Models\Result;
use App\Models\TimingMark;
use App\Models\Wave;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/**
 * TQ-044 (ISSUE-152/146) — Regresión del contrato del ensayo M3: corre el
 * comando en su versión --fast (--runners=30 --stations=3, corte de 10 s)
 * contra la BD de pruebas y afirma el contrato de la mesa de resultados:
 * 0 perdidas, 0 duplicadas por reenvío, dobles intencionales resueltos por
 * MIN(captured_at) y conciliación results vs MIN esperado (como ChaosTest).
 *
 * Transporte en la suite: el comando detecta runningUnitTests() y usa el
 * kernel HTTP interno anidado (misma pila routing/auth/validación que el
 * postJson del ChaosTest, sin red); con la cola sync de phpunit.xml el
 * recálculo corre inline, así que las latencias quedan ~0 por diseño.
 */
it('el ensayo m3 --fast termina verde: sin perdidas, sin duplicadas, MIN en los dobles y conciliación total', function () {
    $startedAt = microtime(true);
    $actaDir = storage_path('app/ensayo-tests');
    File::ensureDirectoryExists($actaDir);

    $exitCode = Artisan::call('ensayo:m3', [
        '--fast' => true,
        '--runners' => 30,
        '--stations' => 3,
        '--acta-dir' => $actaDir,
    ]);

    $output = Artisan::output();

    // El propio ensayo se declara verde: exit code 0 y tabla sin ROJO.
    expect($exitCode)->toBe(0)
        ->and($output)->toContain('ENSAYO VERDE')
        ->and($output)->not->toContain('ROJO');

    // El evento dedicado del ensayo (nunca el demo) existe y es sintético.
    $event = Event::query()->where('slug', 'like', 'ensayo-m3-%')->orderByDesc('id')->firstOrFail();

    // 30 inscritos con dorsal único 1..30 y edades dentro del rango de su
    // categoría (el fallback Junior del demo no aplica aquí).
    $entries = Entry::query()->where('event_id', $event->id)->with(['wave', 'category', 'person'])->get();

    expect($entries)->toHaveCount(30)
        ->and($entries->pluck('bib')->sort()->values()->all())->toBe(range(1, 30));

    foreach ($entries as $entry) {
        $age = $entry->person->birthdate->age;

        expect($age)->toBeGreaterThanOrEqual($entry->category->min_age ?? 0)
            ->toBeLessThanOrEqual($entry->category->max_age ?? 120);
    }

    // 1) 0 perdidas: cada inscripción tiene al menos una marca efectiva
    //    asignada (entry_id no nulo) y su resultado existe.
    $covered = TimingMark::query()->where('event_id', $event->id)->whereNotNull('entry_id')->distinct()->pluck('entry_id');

    expect($covered->count())->toBe(30)
        ->and(Result::query()->whereIn('entry_id', $covered)->count())->toBe(30);

    // 2) 0 duplicadas: filas == client_mark_id únicos (los reenvíos de la
    //    estación 1 no crearon nada) y ninguna huérfana.
    $marks = TimingMark::query()->where('event_id', $event->id);

    expect($marks->count())->toBe($marks->clone()->distinct()->count('client_mark_id'))
        ->and($marks->clone()->whereNull('entry_id')->count())->toBe(0);

    // 3) MIN de los dobles: las inscripciones capturadas dos veces (la
    //    captura cruzada) quedan con net == MIN(captured) de sus marcas.
    $doubles = [];
    foreach (TimingMark::query()->where('event_id', $event->id)->get()->groupBy('entry_id') as $byEntry) {
        if ($byEntry->count() >= 2) {
            $doubles[] = $byEntry;
        }
    }

    expect($doubles)->not->toBeEmpty();

    // 4) Conciliación total: net_ms == MIN(captured) − salida real para las
    //    30 inscripciones (sin ajustes sembrados).
    $results = Result::query()->whereIn('entry_id', $entries->pluck('id'))->with('entry.wave')->get();

    foreach ($results as $result) {
        $firstArrival = CarbonImmutable::parse(
            TimingMark::query()->where('entry_id', $result->entry_id)->min('captured_at'),
        )->getTimestampMs();

        /** @var Wave $wave */
        $wave = $result->entry->wave;

        expect($result->net_ms)->toBe($firstArrival - $wave->actual_start_at->getTimestampMs())
            ->toBeGreaterThan(0);
    }

    // 5) Clasificación completa y sana: RANK() por carrera arranca en 1 y
    //    no rompe la monotonía.
    $byRace = $results->groupBy(fn (Result $r): int => $r->entry->race_id);

    foreach ($byRace as $raceResults) {
        $sorted = $raceResults->sortBy('net_ms')->values();

        foreach ($sorted as $position => $result) {
            if ($position === 0) {
                expect($result->rank_general)->toBe(1);
            } else {
                expect($result->rank_general)->toBeGreaterThanOrEqual($sorted[$position - 1]->rank_general)
                    ->toBeLessThanOrEqual($position + 1);
            }
        }
    }

    // 6) El acta quedó escrita en el directorio redirigido, en verde y con
    //    la firma humana pendiente.
    $candidates = File::glob($actaDir.'/ensayo-m3-*.md') ?: [];
    $acta = (string) collect($candidates)->sortByDesc(fn (string $f): int => (int) filemtime($f))->first();

    expect($acta)->not->toBe('')
        ->and((string) File::get($acta))->toContain('VERDE')->not->toContain('ROJO')->toContain('Firma');

    // Limpieza: el acta de la regresión no se acumula en storage.
    File::delete($acta);

    // El ensayo comprimido (siembra + carrera + corte de 10 s + acta) es
    // razonable para la suite.
    expect(microtime(true) - $startedAt)->toBeLessThan(60.0);
});
