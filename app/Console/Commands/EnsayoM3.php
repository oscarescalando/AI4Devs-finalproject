<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Wave;
use App\Support\StationAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * TQ-044 (ISSUE-152/146, plan TQ-043) — Ensayo M3: harness de carga y caos
 * del conducto completo de cronometraje, con acta.
 *
 * Qué hace (una corrida = un acta en docs/analisis/ensayo-m3-<Ymd-His>.md):
 *
 * 1. Siembra un EVENTO DEDICADO sintético (nunca el demo): N inscritos con
 *    dorsal único 1..N, edades/géneros SIEMPRE dentro del rango de su
 *    categoría (evita el fallback «Junior» del demo) y salida real marcada
 *    al inicio para que net sea calculable. Sin --event, nada reutilizado.
 * 2. Abre K estaciones: cuentas sintéticas + token Sanctum device:marks
 *    (StationAccounts, la misma emisión de station:token).
 * 3. PLAN DE CARRERA: llegada simulada = salida real de la oleada + ritmo
 *    aleatorio 15–90 min (timestamp ms coherente con clock_offset_ms, como
 *    INV-10); las llegadas se reparten por ráfagas (lotes de 50) entre las
 *    estaciones en rotación. Incidentes fijos:
 *      · estación 0: CORTE DE RED real (10 min; 10 s con --fast) — sus
 *        marcas se acumulan en un buffer en memoria (como el IndexedDB de
 *        la PWA, ADR-014) y se sincronizan al volver;
 *      · estación 1: REENVÍA cada lote completo una vez (idempotencia
 *        INV-02: todas deben responder duplicate);
 *      · penúltima/última: CAPTURA CRUZADA — la penúltima repite una
 *        muestra del 5 % de los dorsales de la última con client_mark_id
 *        DISTINTO y hora posterior: dobles reales que el motor debe
 *        resolver por MIN(captured_at).
 * 4. Transporte: HTTP REAL contra app.url (Http::withToken) — el comando
 *    corre con el sitio servido (Herd) y horizon vivo. En la suite de
 *    pruebas (runningUnitTests) se usa el kernel HTTP interno anidado,
 *    exactamente la misma pila de routing/auth/validación sin red: es la
 *    vía que ya usa ChaosTest con postJson.
 * 5. Medición de latencia por lote (t_post → t_results), documentada:
 *    t_post = instante en que la respuesta HTTP del lote vuelve al
 *    harness; t_results = primer instante en que la tabla derivada
 *    `results` refleja el lote (cada inscripción tocada tiene fila con el
 *    net esperado según las marcas enviadas hasta entonces), sondeando la
 *    BD cada 50 ms. p50/p95/máx sobre los lotes con marcas nuevas.
 * 6. Verificaciones del contrato (verdes/rojos del acta): 0 perdidas,
 *    0 duplicadas por reenvío, dobles intencionales resueltos por MIN,
 *    conciliación results vs MIN esperado (como ChaosTest), p95 < 2 s y
 *    clasificación completa (N resultados con net > 0 y RANK() sano).
 *
 * El evento del ensayo NO se borra al terminar: queda para auditoría de la
 * mesa de resultados (todo es sintético, INV-13).
 */
final class EnsayoM3 extends Command
{
    private const BATCH_NORMAL = 50;

    private const BATCH_FAST_MIN = 5;

    private const CUT_REAL_SECONDS = 600;

    private const CUT_FAST_SECONDS = 10;

    private const POLL_INTERVAL_MS = 50;

    private const REFLECT_TIMEOUT_SECONDS = 30;

    private const SETTLE_TIMEOUT_SECONDS = 120;

    private const P95_LIMIT_MS = 2000;

    private const CROSS_CAPTURE_RATIO = 0.05;

    protected $signature = 'ensayo:m3
        {--fast : Versión comprimida (corte de 10 s y lotes pequeños) para la regresión}
        {--event= : ULID o slug de un evento existente (por defecto se siembra un evento dedicado sintético)}
        {--stations=4 : Estaciones de meta simuladas (3..8)}
        {--runners=300 : Corredores del ensayo (10..2000)}
        {--acta-dir= : Directorio del acta (por defecto docs/analisis; las pruebas lo redirigen)}';

    protected $description = 'Ensayo M3 (ISSUE-152/146): estaciones, corte de red, reenvíos y captura cruzada; mide latencias y escribe el acta';

    private string $baseUrl = '';

    private string $eventUlid = '';

    private bool $internalTransport = false;

    private bool $abort = false;

    /** @var list<string> client_mark_id generados por el plan */
    private array $sentClientIds = [];

    /** @var array<int,int> entry_id => MIN(captured_ms) esperado con lo enviado hasta ahora */
    private array $expectedMinMs = [];

    /** @var array<int,int> bib => entry_id */
    private array $entryIdByBib = [];

    /** @var array<int,int> bib => salida real de su oleada (ms) */
    private array $startMsByBib = [];

    /** @var array<int,int> entry_id => salida real de su oleada (ms) */
    private array $startMsByEntryId = [];

    /** @var array<int, array{net: int, cross_ms: int}> dobles esperados: entry_id => net MIN y hora de la cruzada */
    private array $crossExpectations = [];

    /** @var array<string,int> */
    private array $statusCounts = ['assigned' => 0, 'duplicate' => 0, 'orphan' => 0];

    private int $resentMarks = 0;

    private int $resentDuplicates = 0;

    private int $bufferedMarks = 0;

    private float $cutWallSeconds = 0.0;

    /** @var list<int> latencias t_post→t_results por lote con marcas nuevas (ms) */
    private array $latenciesMs = [];

    /** @var list<string> */
    private array $incidents = [];

    public function handle(): int
    {
        $fast = (bool) $this->option('fast');
        $stations = (int) $this->option('stations');
        $runners = (int) $this->option('runners');

        if ($stations < 3 || $stations > 8) {
            $this->error('--stations debe estar entre 3 y 8: hace falta estación de corte, de reenvío y el par de captura cruzada.');

            return self::FAILURE;
        }

        if ($runners < 10 || $runners > 2000) {
            $this->error('--runners debe estar entre 10 y 2000.');

            return self::FAILURE;
        }

        if (extension_loaded('pcntl')) {
            $this->trap([SIGINT, SIGTERM], function (): void {
                $this->abort = true;
            });
        }

        $stamp = now()->format('Ymd-His');

        // --- Transporte -------------------------------------------------
        $this->baseUrl = rtrim((string) config('app.url'), '/');
        $this->internalTransport = $this->laravel->runningUnitTests();

        if ($this->internalTransport) {
            $this->components->info('Transporte: kernel HTTP interno (entorno de pruebas, sin red).');
        } else {
            $this->components->info("Transporte: HTTP real contra {$this->baseUrl}");

            if (! $this->preflight()) {
                $this->error("No responde {$this->baseUrl}/api/v1/time — el ensayo necesita el sitio servido (Herd) y, para las latencias, horizon vivo.");

                return self::FAILURE;
            }
        }

        // --- Evento y roster --------------------------------------------
        $ref = trim((string) $this->option('event'));

        if ($ref !== '') {
            $event = Event::query()->where('ulid', strtolower($ref))->first()
                ?? Event::query()->where('slug', $ref)->first();

            if ($event === null) {
                $this->error("No existe ningún evento con ULID o slug «{$ref}».");

                return self::FAILURE;
            }

            $this->components->info("Evento existente: {$event->name} ({$event->ulid})");
        } else {
            $event = $this->seedDedicatedEvent($stamp, $runners);
        }

        $this->eventUlid = $event->ulid;

        /** @var list<Entry> $roster */
        $roster = Entry::query()
            ->where('event_id', $event->id)
            ->orderBy('bib')
            ->limit($runners)
            ->with('wave')
            ->get()
            ->all();

        if (count($roster) < $runners) {
            $this->error('El evento solo tiene '.count($roster)." inscripciones con dorsal y se pidieron {$runners}.");

            return self::FAILURE;
        }

        foreach ($roster as $entry) {
            $start = $entry->wave->actual_start_at;

            if ($start === null) {
                $this->error("La oleada «{$entry->wave->name}» no tiene salida real: net no sería calculable (darle salida con el flujo de START).");

                return self::FAILURE;
            }

            $this->entryIdByBib[$entry->bib] = $entry->id;
            $this->startMsByBib[$entry->bib] = $start->getTimestampMs();
            $this->startMsByEntryId[$entry->id] = $start->getTimestampMs();
        }

        // MIN previo de cada inscripción (--event sobre un evento con marcas):
        // la conciliación final se hace contra MIN sobre TODAS las marcas.
        foreach ($this->firstArrivalsFromDb(array_keys($this->startMsByEntryId)) as $entryId => $firstMs) {
            $this->expectedMinMs[$entryId] = $firstMs;
        }

        // --- Estaciones --------------------------------------------------
        $tokens = $this->provisionStations($event, $stations);

        try {
            $this->runRacePlan($event, $tokens, $fast, $stations, $runners);
        } catch (RuntimeException $e) {
            $this->newLine();
            $this->warn('Ensayo interrumpido: '.$e->getMessage());

            return self::FAILURE;
        }

        return $this->verifyAndReport($event, $runners, $fast, $stations, $stamp);
    }

    // ------------------------------------------------------------------
    // Siembra
    // ------------------------------------------------------------------

    private function seedDedicatedEvent(string $stamp, int $runners): Event
    {
        $this->components->info("Sembrando evento dedicado sintético ({$runners} inscritos, dorsales 1..{$runners})…");

        $event = Event::query()->create([
            'name' => "Ensayo M3 {$stamp}",
            'slug' => 'ensayo-m3-'.strtolower($stamp),
            'date' => now()->toDateString(),
            'timezone' => 'America/Caracas',
            'status' => 'live',
        ]);

        $race21k = Race::query()->create(['event_id' => $event->id, 'name' => '21K']);
        $race10k = Race::query()->create(['event_id' => $event->id, 'name' => '10K']);

        // Salida real marcada AL INICIO del ensayo: net calculable desde la
        // primera marca (ms distintos por oleada, como el demo).
        $base = CarbonImmutable::now();
        $elite = Wave::query()->create([
            'race_id' => $race21k->id,
            'name' => 'Élite',
            'scheduled_start_at' => $base,
            'actual_start_at' => $base->addMilliseconds(120),
        ]);
        $general = Wave::query()->create([
            'race_id' => $race21k->id,
            'name' => 'General',
            'scheduled_start_at' => $base->addMinutes(15),
            'actual_start_at' => $base->addSeconds(15)->addMilliseconds(640),
        ]);
        $unica10k = Wave::query()->create([
            'race_id' => $race10k->id,
            'name' => 'Única',
            'scheduled_start_at' => $base->addMinutes(30),
            'actual_start_at' => $base->addSeconds(30)->addMilliseconds(310),
        ]);

        // Categorías coherentes con el seeder; las edades de los inscritos
        // se generan DENTRO del rango (la banda se deriva de la edad): sin
        // el fallback «Junior» que el demo aplica a los fuera de rango.
        $bands = [['20-29', 20, 29], ['30-39', 30, 39], ['40-49', 40, 49], ['50-59', 50, 59]];

        /** @var array<string, Category> $categoryByAge */
        $categoryByAge = ['Junior' => Category::query()->create([
            'event_id' => $event->id,
            'name' => 'Junior',
            'for_teams' => false,
            'min_age' => 10,
            'max_age' => 19,
        ])];

        foreach (['M', 'F'] as $gender) {
            foreach ($bands as [$label, $min, $max]) {
                $categoryByAge[$gender.' '.$label] = Category::query()->create([
                    'event_id' => $event->id,
                    'name' => $gender.' '.$label,
                    'for_teams' => false,
                    'min_age' => $min,
                    'max_age' => $max,
                ]);
            }
        }

        foreach (range(1, $runners) as $bib) {
            $gender = random_int(0, 1) === 0 ? 'M' : 'F';

            if (random_int(1, 10) === 1) {
                // ~10 % junior: las categorías cubren también menores.
                $age = random_int(12, 19);
                $categoryName = 'Junior';
            } else {
                $age = random_int(20, 59);
                $decade = intdiv($age, 10) * 10;
                $categoryName = $gender.' '.$decade.'-'.($decade + 9);
            }

            $person = Person::query()->create([
                'document' => "ENS-{$stamp}-{$bib}",
                'first_name' => (string) fake()->firstName(),
                'last_name' => (string) fake()->lastName(),
                'birthdate' => now()->subYears($age)->subDays(random_int(0, 300))->toDateString(),
                'gender' => $gender,
            ]);

            $is10k = $bib % 5 === 0; // 20 % corre el 10K
            $wave = $is10k ? $unica10k : ($bib % 7 === 0 ? $elite : $general);

            Entry::query()->create([
                'event_id' => $event->id,
                'category_id' => $categoryByAge[$categoryName]->id,
                'race_id' => ($is10k ? $race10k : $race21k)->id,
                'wave_id' => $wave->id,
                'person_id' => $person->id,
                'team_id' => null,
                'bib' => $bib,
                'status' => 'registered',
            ]);
        }

        $this->components->info("Evento sembrado: {$event->slug} ({$event->ulid})");

        return $event;
    }

    /** @return array<int,string> índice de estación => token device:marks */
    private function provisionStations(Event $event, int $stations): array
    {
        $this->components->info("Abriendo {$stations} estaciones de meta (cuentas sintéticas + token device:marks)…");

        $tokens = [];

        foreach (range(0, $stations - 1) as $i) {
            $provisioned = StationAccounts::provision($event, "ensayo-m3-estacion-{$i}");
            $tokens[$i] = $provisioned['token'];
            $this->line("  · estación {$i}: {$provisioned['account']->email}");
        }

        return $tokens;
    }

    // ------------------------------------------------------------------
    // Plan de carrera
    // ------------------------------------------------------------------

    /**
     * @param  array<int,string>  $tokens
     */
    private function runRacePlan(Event $event, array $tokens, bool $fast, int $stations, int $runners): void
    {
        $cutStation = 0;
        $resendStation = 1;
        $emitter = $stations - 1;
        $captor = $stations - 2;
        $cutSeconds = $fast ? self::CUT_FAST_SECONDS : self::CUT_REAL_SECONDS;

        // Llegadas simuladas: salida real + ritmo 15–90 min, en orden de meta.
        $arrivalMsByBib = [];

        foreach (array_keys($this->entryIdByBib) as $bib) {
            $arrivalMsByBib[$bib] = $this->startMsByBib[$bib] + random_int(15 * 60, 90 * 60) * 1000;
        }

        asort($arrivalMsByBib);

        // Ráfagas: lotes de 50 en corrida real; en --fast lotes más chicos
        // para que todas las estaciones participen con pocos corredores.
        $batchSize = $fast
            ? max(self::BATCH_FAST_MIN, (int) ceil($runners / ($stations * 2)))
            : self::BATCH_NORMAL;

        /** @var list<array{station: int, bibs: list<int>}> $bursts */
        $bursts = [];
        foreach (array_chunk(array_keys($arrivalMsByBib), $batchSize) as $i => $chunk) {
            $bursts[] = ['station' => $i % $stations, 'bibs' => $chunk];
        }

        $burstCount = count($bursts);
        $this->components->info("Plan: {$runners} llegadas en {$burstCount} ráfagas de ".count($bursts[0]['bibs'])." marcas, corte de la estación {$cutStation} por {$cutSeconds} s reales.");

        // Captura cruzada: muestra del 5 % de los dorsales del emisor.
        $emitterBibs = [];
        foreach ($bursts as $burst) {
            if ($burst['station'] === $emitter) {
                $emitterBibs = [...$emitterBibs, ...$burst['bibs']];
            }
        }

        if ($emitterBibs === [] && $burstCount > 0) {
            // Configuraciones pequeñas sin ráfaga para el emisor canónico:
            // el emisor pasa a ser la estación de la última ráfaga.
            $emitter = $bursts[$burstCount - 1]['station'];
            $captor = $emitter === $cutStation ? $resendStation : $emitter - 1;

            foreach ($bursts as $burst) {
                if ($burst['station'] === $emitter) {
                    $emitterBibs = [...$emitterBibs, ...$burst['bibs']];
                }
            }
        }

        shuffle($emitterBibs);
        $crossBibs = array_slice($emitterBibs, 0, max(1, (int) floor(count($emitterBibs) * self::CROSS_CAPTURE_RATIO)));

        // Ejecución cronológica. El corte arranca tras la PRIMERA ráfaga de
        // la estación 0; el resto del tráfico se reparte por la ventana del
        // corte (las demás estaciones siguen capturando, como en carrera
        // real) y lo suyo se sincroniza al volver la red.
        $inWindowTotal = max(1, $burstCount - 1);
        $inWindow = 0;
        $cutStart = 0.0;
        $cutEnd = 0.0;
        /** @var list<array{bibs: list<int>, label: string}> $buffered */
        $buffered = [];

        foreach ($bursts as $i => $burst) {
            $station = $burst['station'];
            $label = 'lote '.($i + 1)."/{$burstCount}";

            if ($i === 0) {
                $marks = $this->buildMarks($burst['bibs'], $arrivalMsByBib);
                $this->dispatchBurst($station, $tokens[$station], $marks, $label);

                if ($station === $resendStation) {
                    $this->resendBurst($station, $tokens[$station], $marks, $label);
                }

                $cutStart = microtime(true);
                $cutEnd = $cutStart + $cutSeconds;
                $this->newLine();
                $this->components->warn("INCIDENTE · corte de red de la estación {$cutStation} por {$cutSeconds} s reales: sus marcas pasan al buffer local (como el IndexedDB de la PWA).");

                continue;
            }

            if ($station === $cutStation) {
                $buffered[] = ['bibs' => $burst['bibs'], 'label' => $label];
                $this->bufferedMarks += count($burst['bibs']);
                $this->line("  [estación {$station}] SIN RED · {$label} → buffer local (".count($burst['bibs']).' marcas)');

                continue;
            }

            // Cadencia dentro de la ventana del corte.
            $inWindow++;
            $this->waitUntil($cutStart + ($inWindow / $inWindowTotal) * $cutSeconds);

            $marks = $this->buildMarks($burst['bibs'], $arrivalMsByBib);
            $this->dispatchBurst($station, $tokens[$station], $marks, $label);

            if ($station === $resendStation) {
                $this->resendBurst($station, $tokens[$station], $marks, $label);
            }
        }

        // Ventana de corte completa (cuenta atrás real).
        $this->countdownUntil($cutEnd, $cutSeconds);
        $this->cutWallSeconds = microtime(true) - $cutStart;

        // Sincronización del buffer de la estación cortada.
        if ($buffered !== []) {
            $this->components->warn('INCIDENTE · vuelve la red de la estación '.$cutStation.': sincronizando '.count($buffered).' lotes en buffer.');

            foreach ($buffered as $buffer) {
                $marks = $this->buildMarks($buffer['bibs'], $arrivalMsByBib);
                $this->dispatchBurst($cutStation, $tokens[$cutStation], $marks, 'sync buffer · '.$buffer['label']);
            }
        }

        // Captura cruzada al cierre: los dobles reales con client_mark_id
        // distinto y hora POSTERIOR (el motor debe quedarse con el MIN).
        if ($crossBibs !== []) {
            $this->components->warn('INCIDENTE · captura cruzada: estación '.$captor.' repite '.count($crossBibs).' dorsales de la estación '.$emitter.' con client_mark_id distinto.');

            foreach ($crossBibs as $bib) {
                $entryId = $this->entryIdByBib[$bib];
                $crossCapturedMs = ($this->expectedMinMs[$entryId] ?? $this->startMsByBib[$bib]) + random_int(2_000, 8_000);
                $marks = $this->buildMarks([$bib], $arrivalMsByBib, $crossCapturedMs - $arrivalMsByBib[$bib]);
                $this->crossExpectations[$entryId] = [
                    'net' => $this->expectedMinMs[$entryId] - $this->startMsByBib[$bib],
                    'cross_ms' => $crossCapturedMs,
                ];
                $this->dispatchBurst($captor, $tokens[$captor], $marks, 'captura cruzada · dorsal '.$bib);
            }
        }
    }

    /**
     * Marca lista para el lote, con la misma aritmética de INV-10 que usa el
     * endpoint: captured = device_time + clock_offset.
     *
     * @param  list<int>  $bibs
     * @param  array<int,int>  $arrivalMsByBib
     * @return list<array<string, int|string>>
     */
    private function buildMarks(array $bibs, array $arrivalMsByBib, int $delayMs = 0): array
    {
        $marks = [];

        foreach ($bibs as $bib) {
            $deviceMs = $arrivalMsByBib[$bib] + $delayMs;
            $offset = random_int(-400, 400);
            $marks[] = [
                'client_mark_id' => (string) Str::uuid(),
                'bib' => $bib,
                'device_time_ms' => $deviceMs,
                'clock_offset_ms' => $offset,
                'source' => 'station',
            ];

            $capturedMs = $deviceMs + $offset;
            $this->sentClientIds[] = (string) $marks[count($marks) - 1]['client_mark_id'];
            $entryId = $this->entryIdByBib[$bib];
            $this->expectedMinMs[$entryId] = min($this->expectedMinMs[$entryId] ?? PHP_INT_MAX, $capturedMs);
        }

        return $marks;
    }

    /**
     * Envía un lote por el transporte activo y mide t_post→t_results.
     *
     * @param  list<array<string, int|string>>  $marks
     */
    private function dispatchBurst(int $station, string $token, array $marks, string $label): void
    {
        $started = microtime(true);
        ['status' => $status, 'results' => $results] = $this->postMarks($token, $marks);
        $postMs = (int) round((microtime(true) - $started) * 1000);

        if ($status !== 200) {
            $this->incidents[] = "HTTP {$status} en [estación {$station}] {$label}";
            $this->line("  [estación {$station}] {$label} · HTTP {$status} · INCIDENCIA");

            return;
        }

        foreach ($results as $result) {
            $state = (string) ($result['status'] ?? '?');

            if (isset($this->statusCounts[$state])) {
                $this->statusCounts[$state]++;
            } else {
                $this->incidents[] = "estado inesperado «{$state}» en [estación {$station}] {$label}";
            }
        }

        // Net esperado para las inscripciones de este lote con lo enviado
        // hasta ahora: la condición de reflexión del sondeo.
        $expected = [];
        foreach ($marks as $mark) {
            $bib = (int) $mark['bib'];
            $entryId = $this->entryIdByBib[$bib];
            $expected[$entryId] = $this->expectedMinMs[$entryId] - $this->startMsByBib[$bib];
        }

        $reflected = $this->waitForReflection($expected, self::REFLECT_TIMEOUT_SECONDS, "[estación {$station}] {$label}");
        $latencyMs = (int) round((microtime(true) - $started) * 1000) - $postMs;

        if ($reflected) {
            $this->latenciesMs[] = max(0, $latencyMs);
        }

        $this->line(sprintf(
            '  [estación %d] %s · %d marcas · POST %d ms · t_results %s',
            $station,
            $label,
            count($marks),
            $postMs,
            $reflected ? $latencyMs.' ms' : 'TIMEOUT',
        ));
    }

    /**
     * Reenvío del lote completo (idempotencia INV-02): todas duplicate.
     *
     * @param  list<array<string, int|string>>  $marks
     */
    private function resendBurst(int $station, string $token, array $marks, string $label): void
    {
        $this->resentMarks += count($marks);

        ['status' => $status, 'results' => $results] = $this->postMarks($token, $marks);

        if ($status !== 200) {
            $this->incidents[] = "HTTP {$status} en el reenvío de [estación {$station}] {$label}";

            return;
        }

        $duplicates = 0;

        foreach ($results as $result) {
            $state = (string) ($result['status'] ?? '?');

            if (isset($this->statusCounts[$state])) {
                $this->statusCounts[$state]++;
            }

            if ($state === 'duplicate') {
                $duplicates++;
            }
        }

        $this->resentDuplicates += $duplicates;
        $this->line("  [estación {$station}] reenvío {$label} · {$duplicates}/".count($marks).' duplicadas (idempotencia)');

        if ($duplicates !== count($marks)) {
            $this->incidents[] = "el reenvío de [estación {$station}] {$label} no fue 100 % duplicate";
        }
    }

    // ------------------------------------------------------------------
    // Transporte
    // ------------------------------------------------------------------

    private function preflight(): bool
    {
        try {
            return Http::timeout(5)->acceptJson()->get($this->baseUrl.'/api/v1/time')->ok();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * POST del lote: HTTP real (Http::withToken contra app.url) o kernel
     * HTTP interno anidado en la suite (misma pila, sin red).
     *
     * @param  list<array<string, int|string>>  $marks
     * @return array{status: int, results: list<array<string, mixed>>}
     */
    private function postMarks(string $token, array $marks): array
    {
        $uri = $this->baseUrl.'/api/v1/events/'.$this->eventUlid.'/timing-marks';
        $payload = ['marks' => $marks];

        if (! $this->internalTransport) {
            $response = Http::withToken($token)->acceptJson()->timeout(30)->post($uri, $payload);
            $results = $response->json('results');

            return ['status' => $response->status(), 'results' => array_values(is_array($results) ? $results : [])];
        }

        $request = Request::create($uri, 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], (string) json_encode($payload));

        $response = $this->laravel->make(HttpKernelContract::class)->handle($request);
        $body = json_decode((string) $response->getContent(), true);
        $results = is_array($body) && is_array($body['results'] ?? null) ? $body['results'] : [];

        return ['status' => $response->getStatusCode(), 'results' => array_values($results)];
    }

    // ------------------------------------------------------------------
    // Esperas y señales
    // ------------------------------------------------------------------

    /**
     * Sondea results hasta que refleja el lote (net esperado por inscripción).
     *
     * @param  array<int,int>  $expectedNetByEntryId
     */
    private function waitForReflection(array $expectedNetByEntryId, int $timeoutSeconds, string $context): bool
    {
        if ($expectedNetByEntryId === []) {
            return true;
        }

        $entryIds = array_keys($expectedNetByEntryId);
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $nets = [];
            foreach (DB::table('results')->whereIn('entry_id', $entryIds)->get() as $row) {
                $nets[(int) $row->entry_id] = (int) $row->net_ms;
            }

            $reflected = true;
            foreach ($expectedNetByEntryId as $entryId => $net) {
                if (($nets[$entryId] ?? null) !== $net) {
                    $reflected = false;

                    break;
                }
            }

            if ($reflected) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                $this->incidents[] = "results no reflejó {$context} en {$timeoutSeconds} s";

                return false;
            }

            usleep(self::POLL_INTERVAL_MS * 1000);
            $this->failIfAborted();
        } while (true);
    }

    private function waitUntil(float $target): void
    {
        while (($remaining = $target - microtime(true)) > 0) {
            $this->failIfAborted();
            usleep((int) min(200_000, $remaining * 1_000_000));
        }
    }

    private function countdownUntil(float $target, int $totalSeconds): void
    {
        $this->failIfAborted();

        while (($remaining = $target - microtime(true)) > 0) {
            $this->failIfAborted();
            $this->output->write("\r".sprintf('    corte activo: quedan %4d s de %d s', (int) ceil($remaining), $totalSeconds));
            usleep(250_000);
        }

        $this->output->writeln("\r    red restaurada tras {$totalSeconds} s de corte real".str_repeat(' ', 24));
    }

    private function failIfAborted(): void
    {
        if ($this->abort) {
            throw new RuntimeException('señal de interrupción recibida');
        }
    }

    // ------------------------------------------------------------------
    // Verificación y acta
    // ------------------------------------------------------------------

    /**
     * MIN(captured_at) por inscripción directo de la BD (todas las marcas,
     * no solo las del ensayo): la misma «llegada» que consume el motor.
     *
     * @param  list<int>  $entryIds
     * @return array<int,int>
     */
    private function firstArrivalsFromDb(array $entryIds): array
    {
        $arrivals = [];

        foreach (DB::table('timing_marks')->whereIn('entry_id', $entryIds)
            ->selectRaw('entry_id, MIN(captured_at) AS first_arrival')
            ->groupBy('entry_id')
            ->get() as $row) {
            $arrivals[(int) $row->entry_id] = CarbonImmutable::parse($row->first_arrival)->getTimestampMs();
        }

        return $arrivals;
    }

    private function verifyAndReport(Event $event, int $runners, bool $fast, int $stations, string $stamp): int
    {
        $this->newLine();
        $this->components->info('Carrera terminada: asentando la clasificación final…');

        $entryIds = array_values($this->entryIdByBib);
        $expectedFinal = [];
        foreach ($entryIds as $entryId) {
            $expectedFinal[$entryId] = $this->expectedMinMs[$entryId] - $this->startMsByEntryId[$entryId];
        }

        $settled = $this->waitForReflection($expectedFinal, self::SETTLE_TIMEOUT_SECONDS, 'la clasificación final');

        // --- estado real de la BD --------------------------------------
        $sentUnique = array_values(array_unique($this->sentClientIds));
        $persisted = (int) DB::table('timing_marks')->where('event_id', $event->id)
            ->whereIn('client_mark_id', $sentUnique)->count();
        $orphans = (int) DB::table('timing_marks')->where('event_id', $event->id)
            ->whereIn('client_mark_id', $sentUnique)->whereNull('entry_id')->count();
        $covered = count($this->firstArrivalsFromDb($entryIds));

        $nets = [];
        foreach (DB::table('results')->whereIn('entry_id', $entryIds)->get() as $row) {
            $nets[(int) $row->entry_id] = (int) $row->net_ms;
        }

        // Conciliación como ChaosTest: net == MIN(captured) − salida real.
        $reconciled = 0;
        foreach ($this->firstArrivalsFromDb($entryIds) as $entryId => $firstMs) {
            if (($nets[$entryId] ?? null) === $firstMs - $this->startMsByEntryId[$entryId]) {
                $reconciled++;
            }
        }

        // Dobles intencionales: la cruzada existe (≥2 marcas) y el net quedó
        // en el MIN (la original), no en la repetida posterior.
        $doublesOk = 0;
        foreach ($this->crossExpectations as $entryId => $expectation) {
            $markCount = (int) DB::table('timing_marks')->where('entry_id', $entryId)->count();

            if ($markCount >= 2 && ($nets[$entryId] ?? null) === $expectation['net']) {
                $doublesOk++;
            }
        }

        // Clasificación: todos con resultado y net > 0; RANK() sano por carrera.
        $withResult = count($nets);
        $positiveNet = count(array_filter($nets, fn (int $net): bool => $net > 0));

        $ranksSane = true;
        $byRace = [];
        foreach (DB::table('results AS r')
            ->join('entries AS e', 'e.id', '=', 'r.entry_id')
            ->where('e.event_id', $event->id)
            ->whereIn('e.id', $entryIds)
            ->orderBy('e.race_id')->orderBy('r.net_ms')
            ->get(['e.race_id', 'r.rank_general']) as $row) {
            $byRace[(int) $row->race_id][] = (int) $row->rank_general;
        }

        foreach ($byRace as $ranks) {
            $previous = 0;
            foreach ($ranks as $position => $rank) {
                if ($previous === 0) {
                    if ($rank !== 1) {
                        $ranksSane = false;
                    }
                } elseif ($rank < $previous || $rank > $position + 1) {
                    $ranksSane = false;
                }

                $previous = $rank;
            }
        }

        $p50 = $this->percentile($this->latenciesMs, 0.50);
        $p95 = $this->percentile($this->latenciesMs, 0.95);
        $maxLatency = $this->latenciesMs === [] ? 0 : max($this->latenciesMs);

        // --- tabla de verdes/rojos -------------------------------------
        /** @var list<array{0: string, 1: string, 2: string, 3: bool}> $checks */
        $checks = [
            ['V1 · perdidas (corredores sin llegada efectiva)', (string) ($runners - $covered), '0', $runners - $covered === 0],
            ['V2 · duplicadas (filas − client ids únicos)', (string) ($persisted - count($sentUnique)), '0', $persisted - count($sentUnique) === 0],
            ['V3 · huérfanas', (string) $orphans, '0', $orphans === 0],
            ['V4 · reenvíos idempotentes', $this->resentDuplicates.'/'.$this->resentMarks, "{$this->resentMarks}/{$this->resentMarks}", $this->resentDuplicates === $this->resentMarks && $this->resentMarks > 0],
            ['V5 · dobles intencionales con MIN correcto', $doublesOk.'/'.count($this->crossExpectations), (string) count($this->crossExpectations), $doublesOk === count($this->crossExpectations) && $doublesOk > 0],
            ['V6 · conciliación results vs MIN esperado', $reconciled.'/'.$runners, "{$runners}/{$runners}", $reconciled === $runners],
            ['V7 · latencia p95 t_post→t_results', $p95.' ms', '< '.self::P95_LIMIT_MS.' ms', $p95 < self::P95_LIMIT_MS],
            ['V8 · clasificación completa (net > 0)', $positiveNet.'/'.$runners, "{$runners}/{$runners}", $withResult === $runners && $positiveNet === $runners],
            ['V9 · RANK() sano por carrera', $ranksSane ? 'sí' : 'no', 'sí', $ranksSane],
            ['V10 · asentamiento final', $settled ? 'sí' : 'timeout', 'sí', $settled],
        ];

        $allGreen = ! in_array(false, array_map(fn (array $c): bool => $c[3], $checks), true);

        $this->newLine();
        $this->components->info('Verificaciones del contrato:');

        $this->table(
            ['Verificación', 'Valor', 'Umbral', 'Estado'],
            array_map(fn (array $c): array => [$c[0], $c[1], $c[2], $c[3] ? 'VERDE' : 'ROJO'], $checks),
        );

        $actaPath = $this->writeActa($event, $checks, $runners, $stations, $fast, $stamp, $p50, $p95, $maxLatency);

        $this->components->info("Acta: {$actaPath}");
        $this->newLine();

        if ($allGreen) {
            $this->components->info('ENSAYO VERDE: 0 perdidas, 0 duplicadas, dobles por MIN, p95 '.$p95.' ms.');
            $this->components->warn('Pendiente: firma humana del acta (mesa de resultados / product owner).');
        } else {
            $this->components->error('ENSAYO CON ROJOS: revisar el acta y los incidentes.');
        }

        return $allGreen ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: bool}>  $checks
     */
    private function writeActa(
        Event $event,
        array $checks,
        int $runners,
        int $stations,
        bool $fast,
        string $stamp,
        int $p50,
        int $p95,
        int $maxLatency,
    ): string {
        $directory = (string) ($this->option('acta-dir') ?: base_path('docs/analisis'));
        File::ensureDirectoryExists($directory);

        [$describe, $branch] = $this->gitInfo();
        $sentUnique = count(array_unique($this->sentClientIds));
        $samples = count($this->latenciesMs);

        $generatedAt = now()->format('Y-m-d H:i:s');
        $flags = "--runners={$runners} --stations={$stations}".($fast ? ' --fast' : '');
        $phpVersion = PHP_VERSION.' · Laravel '.app()->version().' · '.PHP_OS_FAMILY;
        $transport = $this->internalTransport
            ? 'kernel HTTP interno (suite, sin red)'
            : "HTTP real contra {$this->baseUrl}";
        $queue = (string) config('queue.default').' / '.(string) config('broadcasting.default');
        $horizon = $this->horizonRunning() ? 'detectado en ejecución' : 'NO detectado';
        $database = (string) config('database.connections.'.(string) config('database.default').'.database');
        $cutSeconds = $this->cutWallSeconds > 0 ? sprintf('%.1f', $this->cutWallSeconds) : '0';
        $doubles = count($this->crossExpectations);

        $rows = '';
        foreach ($checks as $check) {
            $rows .= sprintf('| %s | %s | %s | %s |%s', $check[0], $check[1], $check[2], $check[3] ? 'VERDE' : 'ROJO', "\n");
        }

        $incidents = $this->incidents === []
            ? '_Ninguno imprevisto._'
            : implode("\n", array_map(fn (string $i): string => '- '.$i, $this->incidents));

        $acta = <<<MD
        # Acta del ensayo M3 — {$stamp}

        > TQ-044 (ISSUE-152/146, plan TQ-043) · generada por `php artisan ensayo:m3` el {$generatedAt} (America/Caracas).

        ## Condiciones

        | Campo | Valor |
        |---|---|
        | Flags | `{$flags}` |
        | Repositorio | `{$describe}` (rama `{$branch}`) |
        | Entorno | {$phpVersion} |
        | Transporte | {$transport} |
        | Cola / broadcast | {$queue} · horizon: {$horizon} |
        | BD | {$database} |

        ## Evento dedicado

        - Evento: **{$event->name}** · slug `{$event->slug}` · ULID `{$event->ulid}`
        - {$runners} inscritos sintéticos (INV-13) con dorsal único 1..{$runners}, edades dentro del rango de su categoría.
        - Salida real marcada al inicio del ensayo (net calculable desde la primera marca).

        ## Incidentes simulados

        - **Corte de red (estación 0)**: {$cutSeconds} s reales sin red; {$this->bufferedMarks} marcas en buffer local y sincronizadas al volver.
        - **Reenvío de lotes completos (estación 1)**: {$this->resentMarks} marcas reenviadas tal cual (idempotencia INV-02).
        - **Captura cruzada (dobles reales)**: {$doubles} dorsales repetidos con client_mark_id distinto y hora posterior — el motor debe tomar MIN(captured_at).

        ## Tráfico y respuestas

        | Métrica | Valor |
        |---|---|
        | Marcas enviadas (client_mark_id únicos) | {$sentUnique} |
        | Respuestas assigned / duplicate / orphan | {$this->statusCounts['assigned']} / {$this->statusCounts['duplicate']} / {$this->statusCounts['orphan']} |

        ## Latencia t_post→t_results

        Medición: t_post = vuelta de la respuesta HTTP del lote al harness; t_results = primer
        sondeo (cada 50 ms) en que `results` refleja el lote (net esperado por inscripción con
        las marcas enviadas hasta entonces). Solo lotes con marcas nuevas: {$samples} muestras.

        | percentil | ms |
        |---|---|
        | p50 | {$p50} |
        | p95 | {$p95} |
        | máx | {$maxLatency} |

        ## Verificaciones del contrato

        | Verificación | Valor | Umbral | Estado |
        |---|---|---|---|
        {$rows}
        ## Incidentes imprevistos

        {$incidents}

        ## Reproducción

        ```bash
        php artisan ensayo:m3 {$flags}
        ```

        Con el sitio servido (Herd) y `php artisan horizon` vivo; la versión `--fast` es la
        regresión de la suite (tests/Feature/Ensayo/EnsayoM3FastTest.php).

        ## Firma

        - [ ] Revisado por la mesa de resultados: ______________________ fecha: __________
        - [ ] Visto bueno del product owner (ISSUE-152/146): ______________________

        MD;

        $path = $directory.'/ensayo-m3-'.$stamp.'.md';
        File::put($path, $acta);

        return $path;
    }

    /** @param list<int> $values */
    private function percentile(array $values, float $p): int
    {
        if ($values === []) {
            return 0;
        }

        sort($values);
        $index = max(0, (int) ceil($p * count($values)) - 1);

        return $values[min($index, count($values) - 1)];
    }

    /** @return array{0: string, 1: string} [git describe, rama] */
    private function gitInfo(): array
    {
        $run = static function (array $command): string {
            $process = new Process($command, base_path());
            $process->setTimeout(10);

            try {
                $process->run();
            } catch (Throwable) {
                return 'desconocido';
            }

            return trim($process->getOutput()) ?: 'desconocido';
        };

        return [
            $run(['git', 'describe', '--tags', '--always', '--dirty']),
            $run(['git', 'rev-parse', '--abbrev-ref', 'HEAD']),
        ];
    }

    private function horizonRunning(): bool
    {
        if (! interface_exists(MasterSupervisorRepository::class)) {
            return false;
        }

        try {
            return count(app(MasterSupervisorRepository::class)->all()) > 0;
        } catch (Throwable) {
            return false;
        }
    }
}
