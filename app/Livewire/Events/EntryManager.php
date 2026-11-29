<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Actions\Directory\Person\ListPersons;
use App\Actions\Directory\Team\FindTeam;
use App\Actions\Directory\Team\ListTeams;
use App\Actions\Events\FindEvent;
use App\Actions\Events\ListCategories;
use App\Actions\Events\ListWaves;
use App\Actions\Registration\Adjustment\AddAdjustment;
use App\Actions\Registration\Adjustment\DeleteAdjustment;
use App\Actions\Registration\Adjustment\ListAdjustments;
use App\Actions\Registration\ApplyRecategorization;
use App\Actions\Registration\CancelEntry;
use App\Actions\Registration\CreateEntry;
use App\Actions\Registration\ListEntries;
use App\Actions\Registration\NextEntryBib;
use App\Actions\Registration\PreviewEntryCategory;
use App\Actions\Registration\PreviewRecategorization;
use App\Actions\Registration\ReactivateEntry;
use App\Support\FormatDuration;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Gestor de inscripciones del evento (ISSUE-162/TQ-030): sustituye al
 * adelanto Volt entry-list. CRUD con acciones = CLASE Livewire (convención
 * del proyecto); el evento llega por su ULID del path (ADR-015) y el
 * componente no toca la base ni importa modelos: lee y escribe vía Actions
 * de dominio (ADR-011/ADR-012, custodiado por Pest Arch).
 *
 * Alta individual con picker de personas (ListPersons: documento
 * enmascarado, RNF-13), categoría AUTOMÁTICA previsualizada en vivo por
 * edad al día del evento + género (PreviewEntryCategory aplica la misma
 * regla que CreateEntry) y dorsal sugerido siguiente libre (editable). La
 * baja es lógica (status cancelled) y se revierte con la reactivación —
 * nunca se borra una fila.
 *
 * Autorización: la ruta exige `entries.view` (ISSUE-159) y cada acción que
 * muta comprueba `entries.manage` — la UI oculta el botón, el servidor
 * siempre autoriza (ADR-011).
 *
 * Ajustes de tiempo por inscripción (ISSUE-164 fase 1, TQ-037): cada fila
 * abre su modal «Ajustes» (icon-button scale) con el historial acumulable
 * que el motor suma al net (penalty/bonus/historical con delta_ms con
 * signo y motivo obligatorio). Alta y borrado físico SOLO en evento no
 * cerrado; cada cambio dispara el job de recálculo afterCommit (mismo
 * patrón que las correcciones, INV-08). Autorización igual que el resto de
 * la gestión: ver con entries.view, mutar con entries.manage.
 *
 * Recategorización en bloque (ISSUE-164 fase 2, TQ-038): botón
 * «Recategorizar» con entries.manage en evento no cerrado → modal grande
 * con el antes/después por inscripción (PreviewRecategorization, sin
 * mutar) y confirmación tcConfirm con el N de cambios;
 * ApplyRecategorization mueve SOLO las filas que cambian, deja intactas
 * las «sin categoría» (advertencia) y dispara el recálculo afterCommit.
 * Nunca silenciosa (ISSUE-131 heredada).
 *
 * Alta de equipo (ISSUE-164 fase final, TQ-039): el mismo modal conmuta
 * Individual/Equipo; el picker es de equipos del directorio (ListTeams:
 * nombre + organización, sin PII de integrantes) y la categoría sale de
 * las for_teams del evento — automática con una, select obligatorio con
 * varias, aviso accionable con cero. El listado pinta el nombre del
 * equipo con badge «Equipo» en la columna del atleta.
 */
#[Layout('components.layouts.panel')]
#[Title('Inscripciones')]
final class EntryManager extends Component
{
    use AuthorizesRequests;
    use WithPagination;

    /** Estados del filtro: los del esquema 000003 (default registered). */
    private const STATUSES = ['registered', 'cancelled'];

    /** Tipos de ajuste del esquema (entry_adjustments.type, migración 000003). */
    private const ADJUSTMENT_TYPES = ['penalty', 'bonus', 'historical'];

    #[Url(as: 'q', except: '')]
    public string $q = '';

    #[Url(as: 'race', except: '')]
    public string $race = '';

    #[Url(as: 'category', except: '')]
    public string $category = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    public string $eventUlid = '';

    /** Tipo de sujeto del alta (ISSUE-164 fase final, TQ-039): persona o equipo. */
    public string $mode = 'person';

    /** Búsqueda del picker de personas dentro del modal. */
    public string $personQuery = '';

    /** Búsqueda del picker de equipos dentro del modal (TQ-039). */
    public string $teamQuery = '';

    /** @var array{person_ulid: string, team_ulid: string, category_ulid: string, race_ulid: string, wave_ulid: string, bib: string} */
    public array $form = [
        'person_ulid' => '',
        'team_ulid' => '',
        'category_ulid' => '',
        'race_ulid' => '',
        'wave_ulid' => '',
        'bib' => '',
    ];

    /**
     * Resumen de la persona elegida y de la categoría que se asignará.
     *
     * @var array{name: string, document: string, age: int, gender: string, category: string|null}|null
     */
    public ?array $selected = null;

    /**
     * Resumen del equipo elegido (TQ-039): solo su nombre y el de su
     * organización — sin PII de sus integrantes (INV-06).
     *
     * @var array{name: string, organization: string}|null
     */
    public ?array $selectedTeam = null;

    /**
     * Contexto de la inscripción abierta en el modal de ajustes
     * (ListAdjustments): ficha, historial y suma aplicada al net.
     *
     * @var array<string, mixed>|null
     */
    public ?array $adjustment = null;

    public string $adjType = 'penalty';

    /** Segundos con signo y hasta un decimal; la Action los convierte a ms. */
    public string $adjSeconds = '';

    public string $adjReason = '';

    /**
     * El dorsal del alta fue editado a mano (RF-29, TQ-055): cambiar de
     * carrera NO vuelve a sugerir mientras esto esté en true.
     */
    public bool $bibTouched = false;

    /**
     * Previsualización de la recategorización en bloque (ISSUE-164 fase 2,
     * TQ-038): filas antes/después + resumen; SIN mutar hasta confirmar.
     *
     * @var array{rows: list<array<string, mixed>>, summary: array{total: int, changing: int, unmatched: int}}|null
     */
    public ?array $recategorization = null;

    public function mount(string $event): void
    {
        $model = app(FindEvent::class)($event);

        if ($model === null) {
            abort(404);
        }

        $this->eventUlid = $model->ulid;
    }

    /**
     * Hook genérico de actualización: los filtros devuelven al primer bloque
     * de resultados y cambiar la carrera del alta reencierra la oleada (la
     * oleada debe pertenecer a la carrera elegida) y vuelve a sugerir el
     * dorsal del RANGO de esa carrera — salvo que el operador lo haya
     * editado a mano (RF-29, TQ-055).
     */
    public function updated(string $name): void
    {
        if (in_array($name, ['q', 'race', 'category', 'status'], true)) {
            $this->resetPage();

            return;
        }

        if ($name === 'form.bib') {
            $this->bibTouched = true;

            return;
        }

        if ($name === 'form.race_ulid') {
            $this->form['wave_ulid'] = '';

            if (! $this->bibTouched && $this->form['race_ulid'] !== '') {
                try {
                    $this->form['bib'] = (string) app(NextEntryBib::class)($this->eventUlid, $this->form['race_ulid']);
                } catch (ValidationException $e) {
                    $this->form['bib'] = '';
                    $this->dispatch('toast', type: 'error', message: (string) collect($e->errors())->flatten()->first());
                }
            }
        }
    }

    /** Suelta los cuatro filtros (búsqueda, carrera, categoría y estado). */
    public function clearFilters(): void
    {
        $this->q = '';
        $this->race = '';
        $this->category = '';
        $this->status = '';
        $this->resetPage();
    }

    public function startCreate(): void
    {
        $this->resetForm();
        $this->resetValidation();
        // Dorsal sugerido: siguiente libre del evento (editable en el modal).
        $this->form['bib'] = (string) app(NextEntryBib::class)($this->eventUlid);
        $this->dispatch('open-entry-modal');
    }

    /**
     * Elige una persona del picker: fija su ULID y pinta la previsualización
     * de la categoría (edad al día del evento + género) ANTES de guardar.
     */
    public function selectPerson(string $ulid): void
    {
        $preview = app(PreviewEntryCategory::class)($this->eventUlid, $ulid);

        if ($preview === null) {
            $this->dispatch('toast', type: 'error', message: __('ui.directory.persons.toast_missing'));

            return;
        }

        $this->form['person_ulid'] = $ulid;
        $this->selected = $preview;
        $this->resetValidation('form.person_ulid');
    }

    /** Suelta la persona elegida para buscar otra en el picker. */
    public function changePerson(): void
    {
        $this->form['person_ulid'] = '';
        $this->selected = null;
        $this->personQuery = '';
    }

    /*
    | Alta de equipo (ISSUE-164 fase final, TQ-039).
    */

    /**
     * Cambia el tipo de inscripción del modal (persona ↔ equipo): suelta al
     * sujeto elegido y su búsqueda, pero conserva carrera/oleada/dorsal —
     * el resto del formulario es común.
     */
    public function changeMode(string $mode): void
    {
        if (! in_array($mode, ['person', 'team'], true)) {
            return;
        }

        $this->mode = $mode;
        $this->form['person_ulid'] = '';
        $this->form['team_ulid'] = '';
        $this->form['category_ulid'] = '';
        $this->selected = null;
        $this->selectedTeam = null;
        $this->personQuery = '';
        $this->teamQuery = '';
    }

    /**
     * Elige un equipo del picker: fija su ULID y pinta el resumen sin PII
     * (nombre + organización); la categoría de equipo se resuelve con las
     * for_teams del evento (auto o select, TQ-039).
     */
    public function selectTeam(string $ulid): void
    {
        $team = app(FindTeam::class)($ulid);

        if ($team === null) {
            $this->dispatch('toast', type: 'error', message: __('ui.events.entry_err_team_missing'));

            return;
        }

        $organization = $team->organization;

        $this->form['team_ulid'] = $ulid;
        $this->selectedTeam = [
            'name' => $team->name,
            'organization' => $organization !== null ? $organization->name : '—',
        ];
        $this->resetValidation('form.team_ulid');
    }

    /** Suelta el equipo elegido para buscar otro en el picker. */
    public function changeTeam(): void
    {
        $this->form['team_ulid'] = '';
        $this->selectedTeam = null;
        $this->teamQuery = '';
    }

    public function cancel(): void
    {
        $this->resetForm();
        $this->resetValidation();
        $this->dispatch('close-entry-modal');
    }

    public function save(): void
    {
        // La UI oculta el modal sin permiso de gestión; el servidor
        // autoriza igual (ISSUE-109/ISSUE-159).
        $this->authorize('entries.manage');

        $bib = trim($this->form['bib']);

        // El sujeto depende del modo: persona O equipo, nunca ambos
        // (CreateEntry valida la exclusión mutua igualmente).
        $payload = [
            'race_ulid' => $this->form['race_ulid'],
            'wave_ulid' => $this->form['wave_ulid'],
            'bib' => $bib === '' ? null : (int) $bib,
        ];

        if ($this->mode === 'team') {
            $payload['team_ulid'] = $this->form['team_ulid'];
            $payload['category_ulid'] = $this->form['category_ulid'] !== '' ? $this->form['category_ulid'] : null;
        } else {
            $payload['person_ulid'] = $this->form['person_ulid'];
        }

        try {
            $entry = app(CreateEntry::class)($this->eventUlid, $payload);
        } catch (ValidationException $e) {
            // El error del servidor viaja al campo del formulario: es la
            // única fuente de verdad.
            throw ValidationException::withMessages($this->prefixFormKeys($e->errors()));
        }

        $name = $entry->person?->publicName() ?? $entry->team?->name;

        $this->resetForm();
        $this->resetValidation();
        $this->dispatch('close-entry-modal');
        $this->dispatch('toast', type: 'success', message: __('ui.events.entry_toast_created', [
            'name' => $name,
            'bib' => $entry->bib,
        ]));
    }

    public function cancelEntry(string $ulid): void
    {
        $this->authorize('entries.manage');

        try {
            $entry = app(CancelEntry::class)($this->eventUlid, $ulid);
        } catch (ValidationException $e) {
            $this->dispatch(
                'toast',
                type: 'error',
                title: __('ui.events.entry_toast_failed'),
                message: (string) collect($e->errors())->flatten()->first(),
            );

            return;
        }

        $this->dispatch('toast', type: 'success', message: __('ui.events.entry_toast_cancelled', [
            'name' => $entry->person?->publicName() ?? $entry->team?->name,
            'bib' => $entry->bib,
        ]));
    }

    public function reactivateEntry(string $ulid): void
    {
        $this->authorize('entries.manage');

        try {
            $entry = app(ReactivateEntry::class)($this->eventUlid, $ulid);
        } catch (ValidationException $e) {
            $this->dispatch(
                'toast',
                type: 'error',
                title: __('ui.events.entry_toast_failed'),
                message: (string) collect($e->errors())->flatten()->first(),
            );

            return;
        }

        $this->dispatch('toast', type: 'success', message: __('ui.events.entry_toast_reactivated', [
            'name' => $entry->person?->publicName() ?? $entry->team?->name,
            'bib' => $entry->bib,
        ]));
    }

    /*
    | Recategorización en bloque con previsualización (ISSUE-164 fase 2, TQ-038).
    */

    /**
     * Abre el modal con el antes/después de recalcular la categoría de
     * TODAS las inscripciones activas con la regla vigente (lectura, sin
     * mutar): lo que se ve es lo que ApplyRecategorization tocará.
     */
    public function startRecategorization(): void
    {
        $this->recategorization = app(PreviewRecategorization::class)($this->eventUlid);
        $this->dispatch('open-recategorize-modal');
    }

    /** Cierra el modal de recategorización y suelta la previsualización. */
    public function closeRecategorization(): void
    {
        $this->recategorization = null;
        $this->dispatch('close-recategorize-modal');
    }

    /**
     * Aplica la recategorización confirmada: mueve SOLO las filas que
     * cambian, dispara el recálculo y refresca el listado (el render que
     * sigue al toast ya pinta las categorías nuevas).
     */
    public function applyRecategorization(): void
    {
        // La UI oculta el botón sin permiso; el servidor autoriza igual.
        $this->authorize('entries.manage');

        try {
            $count = app(ApplyRecategorization::class)($this->eventUlid);
        } catch (ValidationException $e) {
            $this->dispatch(
                'toast',
                type: 'error',
                title: __('ui.events.entry_toast_failed'),
                message: (string) collect($e->errors())->flatten()->first(),
            );

            return;
        }

        $this->recategorization = null;
        $this->dispatch('close-recategorize-modal');
        $this->dispatch('toast', type: 'success', message: trans_choice('ui.events.recategorize_toast_applied', $count, ['count' => $count]));
    }

    /*
    | Ajustes de tiempo por inscripción (ISSUE-164 fase 1, TQ-037).
    */

    /** Abre el modal de ajustes de una fila con su historial (ListAdjustments). */
    public function openAdjustments(string $ulid): void
    {
        $context = app(ListAdjustments::class)($this->eventUlid, $ulid);

        if ($context === null) {
            $this->dispatch('toast', type: 'error', message: __('ui.events.adjust_err_missing'));

            return;
        }

        $this->adjustment = $context;
        $this->resetAdjustmentForm();
        $this->resetValidation();
        $this->dispatch('open-adjustment-modal');
    }

    /** Cierra el modal de ajustes y suelta su contexto. */
    public function closeAdjustments(): void
    {
        $this->adjustment = null;
        $this->resetAdjustmentForm();
        $this->resetValidation();
        $this->dispatch('close-adjustment-modal');
    }

    /**
     * Añade un ajuste acumulable: la Action valida (tipo, segundos con
     * signo, motivo), rechaza en evento cerrado y dispara el recálculo.
     */
    public function saveAdjustment(): void
    {
        $this->authorize('entries.manage');

        if ($this->adjustment === null) {
            $this->dispatch('toast', type: 'error', message: __('ui.events.adjust_err_missing'));

            return;
        }

        try {
            $adjustment = app(AddAdjustment::class)(
                $this->eventUlid,
                (string) $this->adjustment['ulid'],
                $this->adjType,
                $this->adjSeconds,
                $this->adjReason,
            );
        } catch (ValidationException $e) {
            $this->dispatch(
                'toast',
                type: 'error',
                title: __('ui.events.adjust_toast_failed'),
                message: (string) collect($e->errors())->flatten()->first(),
            );

            return;
        }

        // Refresca el historial del modal con el ajuste recién creado.
        $this->adjustment = app(ListAdjustments::class)($this->eventUlid, (string) $this->adjustment['ulid']);
        $this->resetAdjustmentForm();
        $this->resetValidation();

        $this->dispatch('toast', type: 'success', message: __('ui.events.adjust_toast_added', [
            'delta' => $this->delta((int) $adjustment->delta_ms),
        ]));
    }

    /** Borra FÍSICAMENTE un ajuste del historial y dispara el recálculo. */
    public function removeAdjustment(string $adjustmentUlid): void
    {
        $this->authorize('entries.manage');

        if ($this->adjustment === null) {
            $this->dispatch('toast', type: 'error', message: __('ui.events.adjust_err_missing'));

            return;
        }

        try {
            $deleted = app(DeleteAdjustment::class)($this->eventUlid, (string) $this->adjustment['ulid'], $adjustmentUlid);
        } catch (ValidationException $e) {
            $this->dispatch(
                'toast',
                type: 'error',
                title: __('ui.events.adjust_toast_failed'),
                message: (string) collect($e->errors())->flatten()->first(),
            );

            return;
        }

        $this->adjustment = app(ListAdjustments::class)($this->eventUlid, (string) $this->adjustment['ulid']);

        $this->dispatch('toast', type: 'success', message: __('ui.events.adjust_toast_deleted', [
            'delta' => $this->delta((int) $deleted->delta_ms),
        ]));
    }

    public function render(): View
    {
        $waves = app(ListWaves::class)($this->eventUlid);
        $categories = app(ListCategories::class)($this->eventUlid);
        $event = app(FindEvent::class)($this->eventUlid);

        return view('livewire.events.entry-manager', [
            'eventName' => $waves['name'],
            // La recategorización (como el alta) solo opera con el evento
            // abierto: con la clasificación oficial no se tocan categorías.
            'eventClosed' => $event !== null && $event->status === 'closed',
            'entries' => app(ListEntries::class)($this->eventUlid, [
                'q' => $this->q,
                'race' => $this->race,
                'category' => $this->category,
                'status' => $this->status,
            ]),
            'races' => $waves['races'],
            'categories' => $categories['rows'],
            // Categorías de equipo del evento (TQ-039): la del alta en modo
            // equipo es auto con una, select con varias y error con cero.
            'teamCategories' => collect($categories['rows'])->where('for_teams', true)->values()->all(),
            'personResults' => trim($this->personQuery) !== ''
                ? app(ListPersons::class)(['q' => $this->personQuery])
                : null,
            'teamResults' => $this->mode === 'team' && trim($this->teamQuery) !== ''
                ? app(ListTeams::class)(['q' => $this->teamQuery])
                : null,
            'statuses' => self::STATUSES,
            'adjustmentTypes' => self::ADJUSTMENT_TYPES,
            'adjustmentVariants' => ['penalty' => 'danger', 'bonus' => 'success', 'historical' => 'info'],
            'headers' => [
                ['label' => __('ui.events.header_bib'), 'align' => 'right', 'class' => 'mono'],
                ['label' => __('ui.events.header_athlete')],
                ['label' => __('ui.events.entry_header_category')],
                ['label' => __('ui.events.entry_header_race')],
                ['label' => __('ui.events.header_status')],
                ['label' => __('ui.events.header_actions'), 'align' => 'right'],
            ],
        ]);
    }

    private function resetForm(): void
    {
        $this->form = [
            'person_ulid' => '',
            'team_ulid' => '',
            'category_ulid' => '',
            'race_ulid' => '',
            'wave_ulid' => '',
            'bib' => '',
        ];
        $this->mode = 'person';
        $this->personQuery = '';
        $this->teamQuery = '';
        $this->selected = null;
        $this->selectedTeam = null;
        $this->bibTouched = false;
    }

    private function resetAdjustmentForm(): void
    {
        $this->adjType = 'penalty';
        $this->adjSeconds = '';
        $this->adjReason = '';
    }

    /** Delta con signo explícito y décimas para los toasts (mono en pantalla). */
    private function delta(int $ms): string
    {
        $text = FormatDuration::fromMs($ms, true);

        return $ms > 0 ? '+'.$text : $text;
    }

    /**
     * Mueve las claves de error de la Action (bib, person_ulid…) al camino
     * del formulario Livewire (form.*) para que el kit las pinte bajo el
     * campo.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    private function prefixFormKeys(array $errors): array
    {
        $prefixed = [];

        foreach ($errors as $key => $messages) {
            $prefixed['form.'.$key] = $messages;
        }

        return $prefixed;
    }
}
