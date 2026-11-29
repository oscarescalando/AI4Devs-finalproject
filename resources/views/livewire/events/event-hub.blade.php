<?php

use App\Actions\Events\CloseEvent;
use App\Actions\Events\GetEventHub;
use App\Actions\Events\PreviewCloseEvent;
use App\Actions\Events\ReopenEvent;
use App\Models\Event;
use App\Support\Ui\EventStatus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
| ISSUE-115 (TQ-004) — Hub del evento: puerta a las cuatro operativas
| (Inscripciones/Salidas/Registros/Clasificación), visibles solo con el
| permiso real del servidor (la UI oculta; el servidor autoriza, ADR-011).
| Al abrirlo fija el evento activo en sesión (tc.event_ulid) para que el
| grupo Operación del menú enlace con este ULID, y avisa de forma
| accionable si al evento le falta configuración (categorías/oleadas).
|
| ISSUE-163 (TQ-034) — Cierre/publicación: botón «Cerrar evento» con
| results.publish (el permiso que la matriz de ISSUE-159 asigna a
| publicar: organizer/superadmin; official ve la clasificación pero no
| publica). La confirmación consulta PreviewCloseEvent para pintar las
| guardas incumplidas ANTES de ejecutar; el servidor revalida igual en
| CloseEvent — la UI informa, el servidor autoriza.
|
| ISSUE-164 fase 1 (TQ-037) — Reversibilidad: botón «Reabrir evento» SOLO
| en estado cerrado y con el MISMO results.publish del cierre. La
| confirmación explicita las consecuencias (resultados vuelven a
| provisional y la pública deja de mostrar OFICIAL); ReopenEvent revalida
| en el servidor y emite event.reopened dual tras el commit.
*/

new #[Layout('components.layouts.panel')] #[Title('Evento')] class extends Component
{
    public Event $event;

    /** @var array{races: int, categories: int, waves: int, entries: int} */
    public array $counts = [];

    public function mount(Event $event): void
    {
        $this->event = $event;
        $this->counts = app(GetEventHub::class)($event);

        session(['tc.event_ulid' => $event->ulid]);
    }

    /**
     * Guardas del cierre para la confirmación (lectura, sin mutar): el
     * Alpine del botón la espera y arma el mensaje del tcConfirm con los
     * blockers — mismos criterios que rechazarán en el servidor.
     *
     * @return array{can: bool, blockers: list<string>}
     */
    public function previewClose(): array
    {
        return app(PreviewCloseEvent::class)($this->event);
    }

    /** Ejecuta el cierre: estado closed + recálculo oficial + event.closed. */
    public function close(): void
    {
        Gate::authorize('results.publish');

        try {
            $result = app(CloseEvent::class)($this->event);
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'danger', message: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        // El badge/KPI de estado viven del modelo: rehidrata el cierre.
        $this->event->refresh();

        $this->dispatch('toast', type: 'success', message: __('ui.events.close_toast', [
            'count' => $result['results'],
        ]));
    }

    /**
     * Ejecuta la reapertura del cierre (ISSUE-164 fase 1, TQ-037): estado
     * closed → live, recálculo provisional síncrono y event.reopened dual.
     * Mismo permiso que cerrar: la UI oculta; el servidor autoriza.
     */
    public function reopen(): void
    {
        Gate::authorize('results.publish');

        try {
            $result = app(ReopenEvent::class)($this->event);
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'danger', message: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        // El badge/KPI de estado viven del modelo: rehidrata la reapertura.
        $this->event->refresh();

        $this->dispatch('toast', type: 'success', message: __('ui.events.reopen_toast', [
            'count' => $result['results'],
        ]));
    }
}

?>

<div class="flex flex-col gap-4">
    <x-ui.page-header
        title="{{ $event->name }}"
        :subtitle="__('ui.events.hub_date', ['date' => \App\Support\FormatDate::date($event->date)])"
    >
        <x-slot:actions>
            {{-- Editor del evento (ISSUE-160 fase 1, TQ-025): abre el listado
                 con el modal de edición precargado (?edit=ULID). --}}
            @can('events.manage')
                <x-ui.icon-button
                    icon="pencil"
                    :tip="__('ui.events.edit')"
                    :href="route('events.index', ['edit' => $event->ulid])"
                />
            @endcan
            <x-ui.badge
                :variant="EventStatus::badgeVariant($event->status)"
                :dot="$event->status === 'live'"
            >{{ EventStatus::label($event->status) }}</x-ui.badge>

            {{-- Cierre/publicación (ISSUE-163, TQ-034): solo con el permiso de
                 publicar (results.publish en la matriz ISSUE-159: organizer y
                 superadmin) y mientras el evento esté operable (live/finished).
                 La confirmación consulta las guardas al servidor (previewClose)
                 y pinta los blockers si faltan salidas o llegadas; confirmar
                 ejecuta close(), que revalida todo en el servidor. --}}
            @can('results.publish')
                @if (in_array($event->status, ['live', 'finished'], true))
                    <x-ui.button
                        variant="primary"
                        icon="lock"
                        x-data
                        wire:loading.attr="disabled"
                        wire:target="close"
                        @click="$wire.previewClose().then((preview) => {
                            const blockers = (preview && preview.blockers) || [];
                            const message = blockers.length > 0
                                ? @js(__('ui.events.close_blockers_prefix')) + ' ' + blockers.join(' · ')
                                : @js(__('ui.events.close_confirm', ['name' => $event->name]));
                            return tcConfirm({
                                title: @js(__('ui.events.close_confirm_title')),
                                message: message,
                            }).then((ok) => ok && $wire.close());
                        })"
                    >{{ __('ui.events.close_btn') }}</x-ui.button>
                @endif

                {{-- Reapertura (ISSUE-164 fase 1, TQ-037): SOLO cuando está
                     cerrado y con el mismo results.publish del cierre. La
                     confirmación explicita las consecuencias: los resultados
                     vuelven a provisional y la pública deja de mostrar
                     OFICIAL; el evento queda operable y puede volverse a
                     cerrar. --}}
                @if ($event->status === 'closed')
                    <x-ui.button
                        variant="secondary"
                        icon="unlock"
                        x-data
                        wire:loading.attr="disabled"
                        wire:target="reopen"
                        @click="tcConfirm({
                            title: @js(__('ui.events.reopen_confirm_title')),
                            message: @js(__('ui.events.reopen_confirm', ['name' => $event->name])),
                        }).then((ok) => ok && $wire.reopen())"
                    >{{ __('ui.events.reopen_btn') }}</x-ui.button>
                @endif
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    @if ($counts['categories'] === 0 || $counts['waves'] === 0)
        <x-ui.alert type="warning" :title="__('ui.events.missing_setup')">
            @if ($counts['categories'] === 0)
                <p>
                    {{ __('ui.events.no_categories') }}
                    @can('events.manage')
                        <a href="{{ route('events.categories', $event) }}">{{ __('ui.events.configure_categories') }}</a>.
                    @else
                        {{ __('ui.events.setup_ep25') }}
                    @endcan
                </p>
            @endif
            @if ($counts['waves'] === 0)
                <p>
                    {{ __('ui.events.no_waves') }}
                    @can('events.manage')
                        <a href="{{ route('events.waves', $event) }}">{{ __('ui.events.configure_waves') }}</a>.
                    @else
                        {{ __('ui.events.setup_ep25') }}
                    @endcan
                </p>
            @endif
        </x-ui.alert>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <x-ui.kpi :label="__('ui.events.kpi_categories')" :value="(string) $counts['categories']" icon="tags" />
        <x-ui.kpi :label="__('ui.events.kpi_waves')" :value="(string) $counts['waves']" icon="layers" />
        <x-ui.kpi :label="__('ui.events.kpi_entries')" :value="(string) $counts['entries']" icon="users" />
        <x-ui.kpi :label="__('ui.events.kpi_status')" :value="EventStatus::label($event->status)" icon="activity" />
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        @can('entries.view')
            <div class="card">
                <div class="card-body flex flex-col gap-3">
                    <span class="kpi-icon"><x-ui.icon name="clipboard-list" /></span>
                    <div>
                        <p class="card-title">{{ __('ui.events.op_entries') }}</p>
                        <p class="text-sm text-muted">{{ __('ui.events.op_entries_text') }}</p>
                    </div>
                    <x-ui.button variant="secondary" icon="arrow-right" href="{{ route('events.entries', $event) }}">{{ __('ui.events.open_section') }}</x-ui.button>
                </div>
            </div>
        @endcan

        @can('start.manage')
            <div class="card">
                <div class="card-body flex flex-col gap-3">
                    <span class="kpi-icon"><x-ui.icon name="flag" /></span>
                    <div>
                        <p class="card-title">{{ __('ui.events.op_start') }}</p>
                        <p class="text-sm text-muted">{{ __('ui.events.op_start_text') }}</p>
                    </div>
                    <x-ui.button variant="secondary" icon="arrow-right" href="{{ route('events.start', $event) }}">{{ __('ui.events.open_section') }}</x-ui.button>
                </div>
            </div>
        @endcan

        @can('marks.view')
            <div class="card">
                <div class="card-body flex flex-col gap-3">
                    <span class="kpi-icon"><x-ui.icon name="timer" /></span>
                    <div>
                        <p class="card-title">{{ __('ui.events.op_marks') }}</p>
                        <p class="text-sm text-muted">{{ __('ui.events.op_marks_text') }}</p>
                    </div>
                    <x-ui.button variant="secondary" icon="arrow-right" href="{{ route('events.marks', $event) }}">{{ __('ui.events.open_section') }}</x-ui.button>
                </div>
            </div>
        @endcan

        {{-- Captura de llegadas (ISSUE-130, TQ-012): escribir marcas exige
             marks.manage — la UI oculta, el servidor autoriza (ADR-011). --}}
        @can('marks.manage')
            <div class="card">
                <div class="card-body flex flex-col gap-3">
                    <span class="kpi-icon"><x-ui.icon name="keyboard" /></span>
                    <div>
                        <p class="card-title">{{ __('ui.events.op_arrivals') }}</p>
                        <p class="text-sm text-muted">{{ __('ui.events.op_arrivals_text') }}</p>
                    </div>
                    <x-ui.button variant="secondary" icon="arrow-right" href="{{ route('events.arrivals', $event) }}">{{ __('ui.events.open_section') }}</x-ui.button>
                </div>
            </div>
        @endcan

        @can('results.view')
            <div class="card">
                <div class="card-body flex flex-col gap-3">
                    <span class="kpi-icon"><x-ui.icon name="medal" /></span>
                    <div>
                        <p class="card-title">{{ __('ui.events.op_results') }}</p>
                        <p class="text-sm text-muted">{{ __('ui.events.op_results_text') }}</p>
                    </div>
                    <x-ui.button variant="secondary" icon="arrow-right" href="{{ route('events.results', $event) }}">{{ __('ui.events.open_section') }}</x-ui.button>
                </div>
            </div>
        @endcan

        {{-- Distancias (ISSUE-127, TQ-041): mapa de lectura de las carreras
             del evento; la edición de las carreras sigue en el gestor. El
             hub entero exige events.view — mismo permiso de la pantalla. --}}
        <div class="card">
            <div class="card-body flex flex-col gap-3">
                <span class="kpi-icon"><x-ui.icon name="route" /></span>
                <div>
                    <p class="card-title">{{ __('ui.events.op_distances') }}</p>
                    <p class="text-sm text-muted">{{ __('ui.events.op_distances_text') }}</p>
                </div>
                <x-ui.button variant="secondary" icon="arrow-right" href="{{ route('events.distances', $event) }}">{{ __('ui.events.open_section') }}</x-ui.button>
            </div>
        </div>
    </div>
</div>
