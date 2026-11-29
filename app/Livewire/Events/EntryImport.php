<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Actions\Events\FindEvent;
use App\Actions\Events\ListWaves;
use App\Actions\Imports\AnalyzeImportFile;
use App\Actions\Imports\RunImportBatch;
use App\Support\ImportColumnDetection;
use App\Support\SpreadsheetRows;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use OpenSpout\Common\Exception\IOException;
use Throwable;

/**
 * Importación de inscripciones desde archivo (ISSUE-166/TQ-046): pantalla
 * por pasos — carga (.xlsx/.csv a storage/import con nombre aleatorio,
 * borrado al terminar), mapeo de columnas con autodetección, previsualización
 * fiel del veredicto POR FILA (documento enmascarado, RNF-13) y ejecución
 * por lotes transaccionales que reutiliza CreatePerson + CreateEntry vía las
 * Actions de dominio (ADR-011/ADR-012).
 *
 * La PII completa del archivo JAMÁS viaja en el estado del componente: la
 * previsualización guarda documentos enmascarados y la ejecución relee el
 * archivo desde el disco con el mismo mapeo. El archivo se elimina al
 * importar, al descartar y ante cualquier error (sin residuos).
 *
 * Autorización: la ruta exige entries.manage y cada acción que muta lo
 * revisa; importar filas con personas NUEVAS exige además la habilidad
 * directory.write (misma convención que el directorio de personas).
 */
#[Layout('components.layouts.panel')]
#[Title('Importar inscripciones')]
final class EntryImport extends Component
{
    use AuthorizesRequests;
    use WithFileUploads;
    use WithPagination;

    /** Campos del mapeo columna→campo (el equipo queda informativo en v1). */
    public const FIELDS = ['document', 'first_name', 'last_name', 'gender', 'birthdate', 'bib', 'team'];

    public string $eventUlid = '';

    public string $step = 'upload';

    /** Archivo en vuelo del paso de carga (temporal de Livewire). */
    public ?TemporaryUploadedFile $file = null;

    /** Token aleatorio del archivo guardado en storage/import. */
    public string $token = '';

    public string $storedExtension = '';

    /** @var list<string> */
    public array $headers = [];

    /** @var array{document: int|null, first_name: int|null, last_name: int|null, gender: int|null, birthdate: int|null, bib: int|null, team: int|null} */
    public array $mapping = [
        'document' => null,
        'first_name' => null,
        'last_name' => null,
        'gender' => null,
        'birthdate' => null,
        'bib' => null,
        'team' => null,
    ];

    /** Carrera y oleada destino de todas las filas del archivo. */
    public string $race = '';

    public string $wave = '';

    /**
     * Previsualización (AnalyzeImportFile): fila con documento enmascarado.
     *
     * @var list<array{n: int, name: string, document: string, gender: string, age: int|null, category: string|null, bib: int|null, bib_auto: bool, verdict: string, reason: string|null}>
     */
    public array $rows = [];

    /** @var array{new: int, existing: int, duplicate: int, error: int, valid: int} */
    public array $counts = ['new' => 0, 'existing' => 0, 'duplicate' => 0, 'error' => 0, 'valid' => 0];

    public int $total = 0;

    /**
     * Informe de la ejecución (RunImportBatch): una fila por intento.
     *
     * @var list<array{n: int, ok: bool, bib: int|null, message: string|null}>
     */
    public array $report = [];

    public int $ok = 0;

    public int $failed = 0;

    public bool $aborted = false;

    public string $abortMessage = '';

    public function mount(string $event): void
    {
        $model = app(FindEvent::class)($event);

        if ($model === null) {
            abort(404);
        }

        $this->eventUlid = $model->ulid;
    }

    /** Cambiar la carrera del paso de mapeo reencierra la oleada. */
    public function updated(string $name): void
    {
        if ($name === 'race') {
            $this->wave = '';
        }
    }

    /*
    | Paso 1 — carga: validación, guardado con token y lectura de encabezados.
    */

    public function upload(): void
    {
        $this->authorize('entries.manage');

        try {
            $this->validate(['file' => $this->fileRules()], $this->fileMessages());
        } catch (ValidationException $e) {
            // El rechazo también suelta el temporal: sin residuos de PII.
            $this->deleteTemporaryUpload();

            throw $e;
        }

        $file = $this->file;

        if ($file === null) {
            return;
        }

        $extension = mb_strtolower((string) $file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';

        $this->token = Str::random(40);
        $file->storeAs('import', $this->token.'.'.$extension, 'local');
        $this->deleteTemporaryUpload();
        $this->storedExtension = $extension;

        try {
            $this->headers = SpreadsheetRows::headers($this->path());
        } catch (IOException) {
            $this->deleteFile();
            $this->dispatch('toast', type: 'error', message: __('ui.events.import_err_corrupt'));

            return;
        }

        if ($this->headers === []) {
            $this->deleteFile();
            $this->dispatch('toast', type: 'error', message: __('ui.events.import_err_empty'));

            return;
        }

        $this->mapping = ImportColumnDetection::detect($this->headers);

        // Carrera/oleada destino: preselección cuando el evento no ambigua.
        $waves = app(ListWaves::class)($this->eventUlid);

        if (count($waves['races']) === 1 && count($waves['races'][0]['waves']) === 1) {
            $this->race = $waves['races'][0]['ulid'];
            $this->wave = $waves['races'][0]['waves'][0]['ulid'];
        }

        $this->step = 'mapping';
    }

    /*
    | Paso 2 — mapeo: autodetección editable + carrera/oleada destino.
    */

    public function analyze(): void
    {
        $this->authorize('entries.manage');

        $errors = [];

        if ($this->mapping['document'] === null) {
            $errors['mapping'] = __('ui.events.import_err_mapping');
        }

        if (trim($this->race) === '') {
            $errors['race'] = __('ui.events.import_err_race');
        }

        if (trim($this->wave) === '') {
            $errors['wave'] = __('ui.events.import_err_wave');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        try {
            $analysis = app(AnalyzeImportFile::class)($this->eventUlid, $this->race, $this->path(), $this->mapping);
        } catch (ValidationException $e) {
            // Límites del archivo (sin filas / demasiadas): vuelta a la carga
            // y archivo borrado — sin residuos.
            $this->deleteFile();
            $this->resetImport();
            $this->dispatch('toast', type: 'error', message: (string) collect($e->errors())->flatten()->first());

            return;
        }

        $this->rows = $analysis['rows'];
        $this->counts = $analysis['counts'];
        $this->total = $analysis['total'];
        $this->resetPage();
        $this->step = 'preview';
    }

    /*
    | Paso 4 — ejecución por lotes transaccionales (RunImportBatch).
    */

    public function run(): void
    {
        $this->authorize('entries.manage');

        // Crear personas nuevas del archivo es escritura del directorio.
        if ($this->counts['new'] > 0) {
            $this->authorize('directory.write');
        }

        $rowNumbers = [];
        $proposedBibs = [];

        foreach ($this->rows as $row) {
            if ($row['verdict'] === 'new' || $row['verdict'] === 'existing') {
                $rowNumbers[] = (int) $row['n'];
                $proposedBibs[(int) $row['n']] = $row['bib'];
            }
        }

        try {
            $imported = app(RunImportBatch::class)(
                $this->eventUlid,
                $this->race,
                $this->wave,
                $this->path(),
                $this->mapping,
                $rowNumbers,
                $proposedBibs,
            );
        } catch (Throwable) {
            // Defensa: la Action ya traduce lo esperable; lo inesperado no
            // deja rastro del archivo.
            $this->deleteFile();
            $this->resetImport();
            $this->dispatch('toast', type: 'error', message: __('ui.events.import_toast_failed'));

            return;
        } finally {
            $this->deleteFile();
        }

        $this->ok = $imported['ok'];
        $this->failed = $imported['failed'];
        $this->aborted = $imported['aborted'];
        $this->abortMessage = (string) ($imported['message'] ?? '');
        $this->report = $imported['rows'];
        $this->step = 'done';

        $this->dispatch(
            'toast',
            type: $this->aborted ? 'error' : 'success',
            message: $this->aborted
                ? __('ui.events.import_err_aborted')
                : trans_choice('ui.events.import_toast_done', $this->ok, ['count' => $this->ok]),
        );
    }

    /** Descarta el archivo en cualquier paso y vuelve a la carga. */
    public function discard(): void
    {
        $this->deleteFile();
        $this->resetImport();
    }

    /** Desde el informe: empezar de cero con otro archivo. */
    public function startOver(): void
    {
        $this->deleteFile();
        $this->resetImport();
    }

    public function render(): View
    {
        $waves = app(ListWaves::class)($this->eventUlid);
        $pageSize = max(1, (int) config('tc-ui.imports.page_size', 25));

        $data = [
            'eventName' => $waves['name'],
            'races' => $waves['races'],
            'pageSize' => $pageSize,
            'fields' => self::FIELDS,
            'verdictVariants' => ['new' => 'success', 'existing' => 'info', 'duplicate' => 'warning', 'error' => 'danger'],
        ];

        if ($this->step === 'preview') {
            $offset = ((int) $this->getPage() - 1) * $pageSize;
            $data['paginator'] = new LengthAwarePaginator(
                array_slice($this->rows, $offset, $pageSize),
                count($this->rows),
                $pageSize,
                (int) $this->getPage(),
            );
        }

        return view('livewire.events.entry-import', $data);
    }

    /** Ruta absoluta del archivo guardado (vacía si ya no hay archivo). */
    private function path(): string
    {
        return Storage::disk('local')->path('import/'.$this->token.'.'.$this->storedExtension);
    }

    /** Suelta el temporal de Livewire: el dato vive ya en storage/import. */
    private function deleteTemporaryUpload(): void
    {
        if ($this->file !== null) {
            $this->file->delete();
        }

        $this->file = null;
    }

    /** Borra el archivo de storage/import (PII: sin residuos). */
    private function deleteFile(): void
    {
        if ($this->token !== '') {
            Storage::disk('local')->delete('import/'.$this->token.'.'.$this->storedExtension);
        }

        $this->token = '';
        $this->storedExtension = '';
    }

    private function resetImport(): void
    {
        $this->step = 'upload';
        $this->deleteTemporaryUpload();
        $this->headers = [];
        $this->mapping = [
            'document' => null,
            'first_name' => null,
            'last_name' => null,
            'gender' => null,
            'birthdate' => null,
            'bib' => null,
            'team' => null,
        ];
        $this->race = '';
        $this->wave = '';
        $this->rows = [];
        $this->counts = ['new' => 0, 'existing' => 0, 'duplicate' => 0, 'error' => 0, 'valid' => 0];
        $this->total = 0;
        $this->report = [];
        $this->ok = 0;
        $this->failed = 0;
        $this->aborted = false;
        $this->abortMessage = '';
        $this->resetPage();
    }

    /**
     * Límites del archivo: extensión/tipo por contenido y tamaño en KB,
     * configurables por config tc-ui.imports.
     *
     * @return list<string>
     */
    private function fileRules(): array
    {
        return [
            'required', 'file',
            'mimes:csv,txt,xlsx',
            'max:'.(int) config('tc-ui.imports.max_kb', 2048),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function fileMessages(): array
    {
        return [
            'file.required' => __('ui.events.import_err_required'),
            'file.file' => __('ui.events.import_err_required'),
            'file.mimes' => __('ui.events.import_err_extension'),
            'file.max' => __('ui.events.import_err_size', ['max' => (int) config('tc-ui.imports.max_kb', 2048)]),
        ];
    }
}
