<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Directory\Person\CreatePerson;
use App\Models\BibRange;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Support\CategoryMatch;
use App\Support\ImportRecord;
use App\Support\MaskDocument;
use App\Support\SpreadsheetRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

/**
 * Análisis del archivo de importación SIN ejecutar nada (ISSUE-166/TQ-046):
 * abre el archivo (XLSX/CSV por streaming), aplica el mapeo columna→campo y
 * devuelve cada fila con su VEREDICTO calculado y su dorsal propuesto:
 *
 *  - «new»: persona inexistente + datos válidos → se creará persona e
 *    inscripción con CreatePerson + CreateEntry.
 *  - «existing»: persona del directorio por documento EXACTO, sin inscripción
 *    en el evento → solo se inscribirá (los datos del directorio mandan).
 *  - «duplicate»: esa persona ya tiene inscripción en el evento (activa O
 *    cancelada — CreateEntry reactiva, no duplica, INV-04).
 *  - «error»: no pasaría la validación real, con el MENSAJE EXACTO que dará
 *    la Action (documento mal formado, género inválido, nacimiento
 *    inválido, sin categoría para su edad/género, dorsal ocupado o repetido
 *    en el propio archivo).
 *
 * Los mensajes salen de las MISMAS reglas que la ejecución: CreatePerson
 * expone sus reglas/mensajes y la derivación de categoría es CategoryMatch
 * sobre las categorías del evento (edad al día del evento + género), la
 * regla que CreateEntry aplica. El dorsal propuesto continúa la secuencia
 * MAX+1 del evento (calco NextEntryBib) y detecta choques contra las
 * dorsales ocupadas y contra las reclamadas por filas anteriores del propio
 * archivo.
 *
 * PII (INV-06/RNF-13): la fila devuelta trae el documento ENMASCARADO; el
 * archivo original es la única fuente del dato completo y el componente lo
 * borra al terminar.
 */
final readonly class AnalyzeImportFile
{
    /** Regla del dorsal tal como la valida CreateEntry. */
    private const BIB_RULES = ['bib' => ['nullable', 'integer', 'min:1', 'max:99999']];

    /**
     * @param  string  $path  ruta absoluta del archivo subido en storage/import
     * @param  array{document: int|null, first_name: int|null, last_name: int|null, gender: int|null, birthdate: int|null, bib: int|null, team: int|null}  $mapping
     * @return array{total: int, counts: array{new: int, existing: int, duplicate: int, error: int, valid: int}, rows: list<array{n: int, name: string, document: string, gender: string, age: int|null, category: string|null, bib: int|null, bib_auto: bool, verdict: string, reason: string|null}>}
     *
     * @throws ValidationException límites del archivo (sin filas / demasiadas filas)
     */
    public function __invoke(string $eventUlid, string $raceUlid, string $path, array $mapping): array
    {
        $maxRows = (int) config('tc-ui.imports.max_rows', 5000);

        $event = Event::query()->where('ulid', $eventUlid)->firstOrFail();
        $categories = $event->categories()->orderBy('min_age')->orderBy('id')->get();

        /** @var list<array{n: int, document: string, first_name: string, last_name: string, gender: string, birthdate: string, bib: string, team: string}> $records */
        $records = [];

        foreach (SpreadsheetRows::data($path) as $n => $values) {
            if (count($records) >= $maxRows) {
                throw ValidationException::withMessages([
                    'file' => __('ui.events.import_err_rows', ['max' => $maxRows]),
                ]);
            }

            $records[] = ['n' => $n] + ImportRecord::fromRow($values, $mapping);
        }

        if ($records === []) {
            throw ValidationException::withMessages([
                'file' => __('ui.events.import_err_empty'),
            ]);
        }

        /** @var array<string, Person> $persons documento exacto => persona del directorio */
        $persons = $this->personsByDocument(array_column($records, 'document'));

        /** @var array<int, true> $registered person_id => ya inscrita en el evento (cubre canceladas) */
        $registered = [];

        /** @var list<int> $personIds */
        $personIds = array_map(static fn (Person $person): int => $person->id, array_values($persons));

        foreach (array_chunk($personIds, 500) as $chunk) {
            foreach (Entry::query()->where('event_id', $event->id)->whereIn('person_id', $chunk)->pluck('person_id') as $personId) {
                $registered[(int) $personId] = true;
            }
        }

        /** @var array<int, true> $taken dorsales ocupadas en el evento */
        $taken = [];

        foreach ($event->entries()->pluck('bib') as $bib) {
            $taken[(int) $bib] = true;
        }

        // Siguiente libre de la secuencia, como NextEntryBib — o el primer
        // libre del RANGO de la carrera cuando lo tiene (RF-29, TQ-055): la
        // importación es por carrera, así que el bloque aplica a todo el
        // archivo y el agotado se reporta por fila.
        $range = BibRange::query()->whereRelation('race', 'ulid', $raceUlid)->first();
        $raceName = $range !== null ? (string) $range->race->name : '';
        $next = $range !== null ? (int) $range->bib_from : (int) $event->entries()->max('bib') + 1;

        $rows = [];
        /** @var array{new: int, existing: int, duplicate: int, error: int, valid: int} $counts */
        $counts = ['new' => 0, 'existing' => 0, 'duplicate' => 0, 'error' => 0, 'valid' => 0];
        /** @var array<string, true> $seenDocs documentos ya vistos en el archivo */
        $seenDocs = [];

        foreach ($records as $record) {
            $row = [
                'n' => $record['n'],
                'name' => trim($record['first_name'].' '.$record['last_name']),
                'document' => self::displayDocument($record['document']),
                'gender' => '',
                'age' => null,
                'category' => null,
                'bib' => null,
                'bib_auto' => false,
                'verdict' => 'error',
                'reason' => null,
            ];

            $person = $persons[$record['document']] ?? null;
            $verdict = null;
            $reason = null;
            $category = null;

            if ($record['document'] === '') {
                $reason = self::firstError(['document' => '', 'first_name' => $record['first_name'], 'last_name' => $record['last_name'], 'birthdate' => $record['birthdate'], 'gender' => $record['gender']], $this->personRules());
            } elseif (isset($seenDocs[$record['document']])) {
                // Repetido DENTRO del archivo: la segunda fila rompería la
                // unicidad al ejecutar, así que se reporta como error.
                $reason = (string) __('ui.events.import_err_dupe_file');
            } else {
                $seenDocs[$record['document']] = true;

                if ($person !== null) {
                    // Persona del directorio: sus datos mandan sobre el archivo.
                    $row['name'] = $person->publicName();
                    $row['gender'] = $person->gender;
                    $age = (int) $person->birthdate->diff($event->date)->y;
                    $row['age'] = $age;
                    $category = CategoryMatch::find($categories, $person->gender, $age);

                    if (isset($registered[$person->id])) {
                        $verdict = 'duplicate';
                        $reason = (string) __('ui.events.entry_err_duplicate', ['name' => $person->publicName()]);
                    } elseif ($category === null) {
                        $reason = (string) __('ui.events.entry_err_no_category', ['age' => $age, 'gender' => $person->gender]);
                    } else {
                        $verdict = 'existing';
                    }
                } else {
                    $row['gender'] = $record['gender'];
                    $reason = self::firstError($record, $this->personRules());

                    if ($reason === null) {
                        // La validación ya garantizó el formato Y-m-d; el
                        // null es defensa (edad 0 no casa con ninguna
                        // categoría razonable y se reportaría como error).
                        $born = CarbonImmutable::createFromFormat('!Y-m-d', $record['birthdate']);
                        $age = $born !== null ? (int) $born->diff($event->date)->y : 0;
                        $row['age'] = $age;
                        $category = CategoryMatch::find($categories, $record['gender'], $age);

                        if ($category === null) {
                            $reason = (string) __('ui.events.entry_err_no_category', ['age' => $age, 'gender' => $record['gender']]);
                        } else {
                            $verdict = 'new';
                        }
                    }
                }
            }

            // Dorsal propuesto solo para lo que se importará: la fila
            // duplicada o errónea no reclama número (nunca llega a la BD).
            if ($verdict === 'new' || $verdict === 'existing') {
                $claimed = trim($record['bib']);

                if ($claimed === '') {
                    while (isset($taken[$next])) {
                        $next++;
                    }

                    if ($range !== null && $next > (int) $range->bib_to) {
                        $verdict = null;
                        $reason = (string) __('ui.events.entry_err_bib_range', [
                            'race' => $raceName,
                            'from' => (int) $range->bib_from,
                            'to' => (int) $range->bib_to,
                        ]);
                    } else {
                        $row['bib'] = $next;
                        $row['bib_auto'] = true;
                        $taken[$next] = true;
                    }
                } elseif (self::firstError(['bib' => $claimed], self::BIB_RULES) !== null) {
                    $verdict = null;
                    $reason = self::firstError(['bib' => $claimed], self::BIB_RULES);
                } elseif (isset($taken[(int) $claimed])) {
                    $verdict = null;
                    $reason = (string) __('ui.events.entry_err_bib_taken', ['bib' => (int) $claimed]);
                } else {
                    $row['bib'] = (int) $claimed;
                    $taken[(int) $claimed] = true;
                }
            }

            if ($verdict !== null) {
                $row['verdict'] = $verdict;
                $row['category'] = $category?->name;
            }

            $row['reason'] = $reason; // duplicado y error conservan su motivo
            $rows[] = $row;
        }

        // Recuento de veredictos sobre las filas ya resueltas.
        foreach ($rows as $row) {
            match ($row['verdict']) {
                'new' => ++$counts['new'],
                'existing' => ++$counts['existing'],
                'duplicate' => ++$counts['duplicate'],
                default => ++$counts['error'],
            };
        }

        $counts['valid'] = $counts['new'] + $counts['existing'];

        return ['total' => count($records), 'counts' => $counts, 'rows' => $rows];
    }

    /**
     * Personas del directorio por documento exacto, en lotes.
     *
     * @param  list<string>  $documents
     * @return array<string, Person>
     */
    private function personsByDocument(array $documents): array
    {
        /** @var list<non-empty-string> $unique */
        $unique = array_values(array_unique(array_filter($documents, static fn (string $document): bool => $document !== '')));
        $persons = [];

        foreach (array_chunk($unique, 500) as $chunk) {
            /** @var Collection<int, Person> $found */
            $found = Person::query()->whereIn('document', $chunk)->get();

            foreach ($found as $person) {
                $persons[$person->document] = $person;
            }
        }

        return $persons;
    }

    /**
     * Reglas de CreatePerson sin la unicidad: la (no)existencia por documento
     * exacto ya se estableció con el lote de whereIn.
     *
     * @return array<string, mixed>
     */
    private function personRules(): array
    {
        $rules = CreatePerson::rules();
        $rules['document'] = array_values(array_filter(
            $rules['document'],
            static fn (string|Unique $rule): bool => ! $rule instanceof Unique,
        ));

        return $rules;
    }

    /**
     * Primer mensaje del validador con las reglas indicadas (el mismo que
     * levantaría la Action al ejecutar) o null si la fila pasa.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     */
    private function firstError(array $data, array $rules): ?string
    {
        $validator = Validator::make($data, $rules, CreatePerson::messages());

        return $validator->fails() ? (string) $validator->errors()->first() : null;
    }

    /** Documento tal como se muestra: enmascarado si tiene patrón válido. */
    private static function displayDocument(string $document): string
    {
        return preg_match('/^[VE]-[0-9]{6,8}$/', $document) === 1
            ? MaskDocument::mask($document)
            : $document;
    }
}
