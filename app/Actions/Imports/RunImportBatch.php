<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Directory\Person\CreatePerson;
use App\Actions\Registration\CreateEntry;
use App\Models\Entry;
use App\Models\Person;
use App\Support\ImportRecord;
use App\Support\SpreadsheetRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Ejecución de la importación por lotes transaccionales (ISSUE-166/TQ-046).
 *
 * Recorre de nuevo el archivo (la PII completa vive SOLO ahí) y ejecuta las
 * filas elegidas — las de veredicto new/existing del análisis — con las
 * Actions reales: CreatePerson para la persona nueva y CreateEntry para la
 * inscripción (misma validación del alta individual: categoría automática
 * por edad/género, dorsal único INV-03, persona única por evento INV-04).
 *
 * SEMÁNTICA DE LOTE (decisión documentada del tique):
 *  - Las filas corren en lotes (config tc-ui.imports.batch_size, default
 *    50) y cada LOTE va dentro de UNA transacción.
 *  - Cada fila lleva su propio savepoint (DB::transaction anidada): un
 *    ValidationException de fila (algo cambió entre la previsualización y
 *    la ejecución: otro operador tomó el dorsal, inscribió a la persona…)
 *    deshace SOLO esa fila, queda reportada como error y el lote SIGUE.
 *  - Una excepción NO de validación (infraestructura) revienta el lote
 *    completo (rollback), aborta los lotes restantes y así se reporta; los
 *    lotes ANTERIORES quedan comprometidos (no se reintentan en blindado).
 *  - Si el documento ya existe al ejecutar (carrera fina con otro
 *    operador), la fila reutiliza esa persona y solo inscribe: mismo
 *    tratamiento que el análisis dio como «existing».
 *
 * PREVISUALIZACIÓN FIEL: el dorsal ejecutado es el PROPUESTO por el
 * análisis (auto continuando la secuencia y saltando los reclamados por el
 * propio archivo); la carrera fina la revalida CreateEntry en vivo — si
 * otro operador tomó ese número entre tanto, la fila falla con el mensaje
 * exacto y el lote sigue.
 */
final readonly class RunImportBatch
{
    /**
     * @param  string  $path  ruta absoluta del archivo en storage/import
     * @param  array{document: int|null, first_name: int|null, last_name: int|null, gender: int|null, birthdate: int|null, bib: int|null, team: int|null}  $mapping
     * @param  list<int>  $rowNumbers  números de fila (de datos) con veredicto new/existing
     * @param  array<int, int|null>  $proposedBibs  dorsal propuesto por el análisis, por número de fila
     * @return array{ok: int, failed: int, aborted: bool, message: string|null, rows: list<array{n: int, ok: bool, bib: int|null, message: string|null}>}
     */
    public function __invoke(string $eventUlid, string $raceUlid, string $waveUlid, string $path, array $mapping, array $rowNumbers, array $proposedBibs): array
    {
        $batchSize = max(1, (int) config('tc-ui.imports.batch_size', 50));
        $createPerson = new CreatePerson;
        $wanted = array_flip($rowNumbers);

        /** @var list<array{n: int, document: string, first_name: string, last_name: string, gender: string, birthdate: string, bib: int|null}> $rows */
        $rows = [];

        foreach (SpreadsheetRows::data($path) as $n => $values) {
            if (! isset($wanted[$n])) {
                continue;
            }

            $record = ImportRecord::fromRow($values, $mapping);

            $rows[] = [
                'n' => $n,
                'document' => $record['document'],
                'first_name' => $record['first_name'],
                'last_name' => $record['last_name'],
                'gender' => $record['gender'],
                'birthdate' => $record['birthdate'],
                'bib' => array_key_exists($n, $proposedBibs) ? $proposedBibs[$n] : null,
            ];
        }

        $report = ['ok' => 0, 'failed' => 0, 'aborted' => false, 'message' => null, 'rows' => []];

        foreach (array_chunk($rows, $batchSize) as $batch) {
            try {
                /** @var list<array{n: int, ok: bool, bib: int|null, message: string|null}> $outcomes */
                $outcomes = DB::transaction(function () use ($batch, $createPerson, $eventUlid, $raceUlid, $waveUlid): array {
                    $batchOutcomes = [];

                    foreach ($batch as $row) {
                        try {
                            // Savepoint por fila: un error de validación
                            // deshace esta fila, no el lote.
                            $entry = DB::transaction(
                                fn (): Entry => $this->importRow($createPerson, $eventUlid, $raceUlid, $waveUlid, $row),
                            );
                            $batchOutcomes[] = ['n' => $row['n'], 'ok' => true, 'bib' => $entry->bib, 'message' => null];
                        } catch (ValidationException $e) {
                            $message = (string) collect($e->errors())->flatten()->first();
                            $batchOutcomes[] = ['n' => $row['n'], 'ok' => false, 'bib' => null, 'message' => $message];
                        }
                    }

                    return $batchOutcomes;
                });
            } catch (Throwable $e) {
                // Infraestructura: el lote entero se deshizo (rollback de la
                // transacción). Se aborta sin reintentar y las filas que
                // quedaron por correr se reportan como no ejecutadas. El
                // log va estructurado al canal errors y SIN PII (solo la
                // clase de la falla y el evento).
                Log::channel('errors')->error('import.aborted', [
                    'reason' => $e::class,
                    'event_ulid' => $eventUlid,
                ]);

                $report['aborted'] = true;
                $report['message'] = (string) __('ui.events.import_err_aborted');
                $this->markPending($report, $rows);

                return $report;
            }

            foreach ($outcomes as $outcome) {
                $report['rows'][] = $outcome;

                if ($outcome['ok']) {
                    $report['ok']++;
                } else {
                    $report['failed']++;
                }
            }
        }

        return $report;
    }

    /**
     * Una fila: persona (creación solo si el documento no existe) + alta de
     * inscripción con CreateEntry, que revalida TODO en vivo.
     *
     * @param  array{n: int, document: string, first_name: string, last_name: string, gender: string, birthdate: string, bib: int|null}  $row
     */
    private function importRow(CreatePerson $createPerson, string $eventUlid, string $raceUlid, string $waveUlid, array $row): Entry
    {
        $person = Person::query()->where('document', $row['document'])->first();

        if ($person === null) {
            $person = $createPerson([
                'document' => $row['document'],
                'first_name' => $row['first_name'],
                'last_name' => $row['last_name'],
                'birthdate' => $row['birthdate'],
                'gender' => $row['gender'],
            ]);
        }

        return (new CreateEntry)($eventUlid, [
            'person_ulid' => $person->ulid,
            'race_ulid' => $raceUlid,
            'wave_ulid' => $waveUlid,
            'bib' => $row['bib'],
        ]);
    }

    /**
     * Marca como no ejecutadas todas las filas que aún no llegaron al
     * informe (las del lote roto y las de los lotes que no corrieron).
     *
     * @param  array{ok: int, failed: int, aborted: bool, message: string|null, rows: list<array{n: int, ok: bool, bib: int|null, message: string|null}>}  $report
     * @param  list<array{n: int, document: string, first_name: string, last_name: string, gender: string, birthdate: string, bib: int|null}>  $rows
     */
    private function markPending(array &$report, array $rows): void
    {
        $reported = [];

        foreach ($report['rows'] as $outcome) {
            $reported[$outcome['n']] = true;
        }

        foreach ($rows as $row) {
            if (isset($reported[$row['n']])) {
                continue;
            }

            $report['rows'][] = [
                'n' => $row['n'],
                'ok' => false,
                'bib' => null,
                'message' => (string) __('ui.events.import_err_aborted_row'),
            ];
            $report['failed']++;
        }
    }
}
