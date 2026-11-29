<?php

use App\Actions\Start\CheckInEntry;
use App\Actions\Start\GetEventClock;
use App\Actions\Start\ListWaveBoard;
use App\Actions\Start\ListWaveCheckIn;
use App\Actions\Start\MarkWaveStart;
use App\Actions\Start\UncheckInEntry;
use App\Actions\Start\UndoWaveStart;
use App\Models\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/*
| ISSUE-132/133 (TQ-013, versión mínima F1) — Tablero de salidas: reloj
| vivo contra la hora oficial del servidor y salida real de oleada. El
| componente no consulta la base (ADR-011/ADR-012): lee por ListWaveBoard
| (inscritos sobre el TOTAL de la oleada, RF-16) y escribe por
| MarkWaveStart/UndoWaveStart, que guardan la hora del servidor sin tocar
| la programada (RF-15) y rechazan fuera de orden con errores de negocio
| consumibles como toasts. El reloj pica en Alpine con offset contra el
| server_now sembrado en el render y se re-resincroniza cada 60 s con
| syncClock (RF-42).
|
| TQ-018 (EP-26, ISSUE-142): el tablero reacciona por WS — puente tcBridge
| (patrón compartido, ver arrival-capture) que escucha `wave.started` y
| `wave.undone` en ops y los retransmite como evento Livewire `tc-wave`.
| Los eventos de oleada no versionan datos (seq null): al recibirlos se
| refresca el tablero dirigido (with() → ListWaveBoard) y el reloj NO se
| toca — su offset es local y se re-resincroniza solo. Sondeo de respaldo
| a 15 s (RF-76).
|
| ISSUE-165 (TQ-042, heredada ISSUE-052) — Check-in del día de carrera:
| cada oleada abre (icon-button) su lista paginada server-side de 10
| (ListWaveCheckIn, búsqueda ?q por dorsal exacto o nombre parcial) con
| el toggle confirmar/desmarcar por fila. Escribe por
| CheckInEntry/UncheckInEntry con Gate start.manage y evento no cerrado
| (la UI oculta el botón, el servidor siempre autoriza, ADR-011); la hora
| la pone el servidor (jamás el cliente) y el wire:poll.15s existente
| refresca contadores y lista. Los KPIs de cabecera y las columnas por
| oleada salen de ListWaveBoard: sobre el TOTAL, jamás la página (RF-16).
*/

new #[Layout('components.layouts.panel')] #[Title('Salidas')] class extends Component
{
    use WithPagination;

    public Event $event;

    /** ULID de la oleada con su lista de check-in abierta ('' = plegado). */
    public string $checkinWave = '';

    /** Búsqueda de la lista abierta: dorsal exacto o nombre parcial. */
    #[Url(as: 'q', except: '')]
    public string $checkinQuery = '';

    /** Puente WS→Livewire (tcBridge en la vista): salida marcada o deshecha. */
    #[On('tc-wave')]
    public function onWaveChanged(): void
    {
        // wave.started/wave.undone no llevan seq: refresco dirigido del
        // tablero — la respuesta al evento re-renderiza y ListWaveBoard
        // vuelve a leer el estado real de las oleadas.
    }

    /** Hora oficial (ms de época) para re-resincronizar el reloj del cliente. */
    public function syncClock(): int
    {
        return app(GetEventClock::class)($this->event)['server_now'];
    }

    public function markStart(string $waveUlid): void
    {
        try {
            $result = app(MarkWaveStart::class)($this->event, $waveUlid);
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'danger', message: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->dispatch('toast', type: 'success', message: __('ui.events.start_toast_marked', [
            'name' => $result['name'],
            'time' => $result['actual'],
        ]));
    }

    public function undoStart(string $waveUlid): void
    {
        try {
            $result = app(UndoWaveStart::class)($this->event, $waveUlid);
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'danger', message: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->dispatch('toast', type: 'success', message: __('ui.events.start_toast_undone', [
            'name' => $result['name'],
        ]));
    }

    /**
     * Abre/_cierra la lista de check-in de una oleada: solo UNA abierta a
     * la vez (sección bajo su fila); cambiar de oleada limpia la búsqueda
     * — el foco del oficial pasa a otra tarea.
     */
    public function toggleCheckin(string $waveUlid): void
    {
        $this->checkinWave = $this->checkinWave === $waveUlid ? '' : $waveUlid;
        $this->checkinQuery = '';
        $this->resetPage();
    }

    public function updatedCheckinQuery(): void
    {
        // La búsqueda cambia el universo visible: devuelve a la página 1.
        $this->resetPage();
    }

    public function checkIn(string $entryUlid): void
    {
        Gate::authorize('start.manage');

        try {
            $result = app(CheckInEntry::class)($this->event, $entryUlid);
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'danger', message: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->dispatch('toast', type: $result['already'] ? 'info' : 'success', message: __(
            $result['already'] ? 'ui.events.checkin_toast_again' : 'ui.events.checkin_toast_done',
            ['bib' => $result['bib'], 'athlete' => $result['athlete'], 'time' => $result['checked_in']],
        ));
    }

    public function uncheckIn(string $entryUlid): void
    {
        Gate::authorize('start.manage');

        try {
            $result = app(UncheckInEntry::class)($this->event, $entryUlid);
        } catch (ValidationException $exception) {
            $this->dispatch('toast', type: 'danger', message: (string) collect($exception->errors())->flatten()->first());

            return;
        }

        $this->dispatch('toast', type: 'success', message: __('ui.events.checkin_toast_undone', [
            'bib' => $result['bib'],
            'athlete' => $result['athlete'],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        $clock = app(GetEventClock::class)($this->event);
        $waves = app(ListWaveBoard::class)($this->event);

        $checkin = null;

        if ($this->checkinWave !== '') {
            try {
                $checkin = app(ListWaveCheckIn::class)($this->event, $this->checkinWave, $this->checkinQuery);
            } catch (ValidationException) {
                // La oleada abierta desapareció del evento (reprogramada en
                // otra pestaña): se pliega la sección sin romper el render.
                $this->checkinWave = '';
            }
        }

        return [
            'waves' => $waves,
            'serverNow' => $clock['server_now'],
            'clockTimezone' => $clock['timezone'],
            'checkin' => $checkin,
            'canCheckin' => Gate::allows('start.manage') && $this->event->status !== 'closed',
            'eventClosed' => $this->event->status === 'closed',
            'totals' => [
                'total' => array_sum(array_column($waves, 'entries_total')),
                'confirmed' => array_sum(array_column($waves, 'entries_confirmed')),
                'finished' => array_sum(array_column($waves, 'entries_finished')),
            ],
        ];
    }
}

?>

<div
    class="flex flex-col gap-4"
    wire:poll.15s
    x-data="tcBridge(@js(['channel' => 'event.'.$event->ulid.'.ops', 'events' => ['.wave.started' => 'tc-wave', '.wave.undone' => 'tc-wave']]))"
>
    <x-ui.page-header :title="__('ui.events.start_title')" subtitle="{{ $event->name }}">
        <x-slot:actions>
            {{-- Indicador de conexión WS ligado a tc-echo-status (G13, TQ-018). --}}
            <x-ui.live-indicator :wire="true" />
        </x-slot:actions>
    </x-ui.page-header>

    {{-- KPIs de cabecera del check-in (ISSUE-165): Confirmados y Finalizados
         SOBRE el TOTAL de inscritos del evento — suma de los contadores por
         oleada de ListWaveBoard, jamás de una página (RF-16). --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <x-ui.kpi
            :label="__('ui.events.checkin_kpi_confirmed')"
            :value="$totals['confirmed']"
            :note="__('ui.events.checkin_kpi_over_total', ['total' => $totals['total']])"
            icon="user-check"
        />
        <x-ui.kpi
            :label="__('ui.events.checkin_kpi_finished')"
            :value="$totals['finished']"
            :note="__('ui.events.checkin_kpi_over_total', ['total' => $totals['total']])"
            icon="flag"
        />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 items-start">
        {{-- Reloj oficial: wire:ignore — el tick vive en Alpine y wire:poll
             no debe morfarlo; la re-resincronización va por syncClock. --}}
        <x-ui.card :title="__('ui.events.start_clock_title')" :subtitle="__('ui.events.start_clock_text')">
            <div wire:ignore x-data="tcStartClock(@js(['server_now' => $serverNow, 'timezone' => $clockTimezone]))">
                <p class="mono py-8 text-center text-5xl font-bold sm:text-6xl" x-text="clock" x-cloak>—</p>
                <p class="text-center text-sm text-muted">{{ $clockTimezone }}</p>
            </div>
        </x-ui.card>

        {{-- Tablero de oleadas: botón «Marcar salida» solo en la primera sin
             real; «Deshacer salida» en las iniciadas (ISSUE-133, RF-15). --}}
        <x-ui.card class="lg:col-span-2" padding="none" :title="__('ui.events.start_table_title')" :subtitle="__('ui.events.start_table_text')">
            @if (count($waves) === 0)
                <x-ui.empty-state
                    icon="layers"
                    :title="__('ui.events.start_none_title')"
                    :text="__('ui.events.no_waves')"
                />
            @else
                <x-ui.table :headers="[
                    __('ui.events.header_wave'),
                    ['label' => __('ui.events.header_scheduled'), 'align' => 'right', 'class' => 'mono'],
                    ['label' => __('ui.events.header_actual'), 'align' => 'right', 'class' => 'mono'],
                    ['label' => __('ui.events.header_entries'), 'align' => 'right', 'class' => 'mono'],
                    ['label' => __('ui.events.header_confirmed'), 'align' => 'right', 'class' => 'mono'],
                    ['label' => __('ui.events.header_finished'), 'align' => 'right', 'class' => 'mono'],
                    __('ui.events.header_status'),
                    __('ui.events.header_actions'),
                ]">
                    @foreach ($waves as $wave)
                        <tr wire:key="wave-{{ $wave['ulid'] }}">
                            <td>
                                <span class="font-medium text-strong">{{ $wave['name'] }}</span>
                                <span class="text-muted"> · {{ $wave['race'] }}</span>
                            </td>
                            <td class="td-right mono">{{ $wave['scheduled'] ?? '—' }}</td>
                            <td class="td-right mono {{ $wave['differs'] ? 'font-semibold text-accent-600 dark:text-accent-400' : '' }}"@if ($wave['differs']) title="{{ __('ui.events.start_differs_title') }}"@endif>
                                {{ $wave['actual'] ?? '—' }}
                            </td>
                            <td class="td-right mono">{{ $wave['entries_total'] }}</td>
                            <td class="td-right mono">{{ $wave['entries_confirmed'] }}</td>
                            <td class="td-right mono">{{ $wave['entries_finished'] }}</td>
                            <td>
                                <x-ui.badge :variant="$wave['status'] === 'started' ? 'success' : 'neutral'" :dot="$wave['status'] === 'started'">
                                    {{ $wave['status'] === 'started' ? __('ui.events.start_status_started') : __('ui.events.start_status_pending') }}
                                </x-ui.badge>
                            </td>
                            <td>
                                <div class="flex items-center justify-end gap-1">
                                    {{-- Check-in de la oleada (ISSUE-165): abre/cierra la sección
                                         de inscritos bajo esta fila; disponible siempre, incluso
                                         con la salida ya marcada (el día de carrera se confirma
                                         antes y después de largar). --}}
                                    <x-ui.icon-button
                                        icon="clipboard-check"
                                        :tip="__('ui.events.start_checkin_tip')"
                                        wire:click="toggleCheckin('{{ $wave['ulid'] }}')"
                                        wire:loading.attr="disabled"
                                        wire:target="toggleCheckin"
                                    />
                                    @if ($wave['is_next'])
                                        <x-ui.button
                                            variant="primary"
                                            size="sm"
                                            icon="play"
                                            x-data
                                            wire:loading.attr="disabled"
                                            wire:target="markStart"
                                            @click="tcConfirm({
                                                title: @js(__('ui.events.start_confirm_mark_title')),
                                                message: @js(__('ui.events.start_confirm_mark', ['name' => $wave['name']])) + ' ' + ($store.tcClock ? $store.tcClock.now : ''),
                                            }).then((ok) => ok && $wire.markStart('{{ $wave['ulid'] }}'))"
                                        >{{ __('ui.events.start_mark') }}</x-ui.button>
                                    @elseif ($wave['actual'] !== null)
                                        <x-ui.button
                                            variant="danger-soft"
                                            size="sm"
                                            icon="rotate-ccw"
                                            x-data
                                            wire:loading.attr="disabled"
                                            wire:target="undoStart"
                                            @click="tcConfirm({
                                                title: @js(__('ui.events.start_confirm_undo_title')),
                                                message: @js(__('ui.events.start_confirm_undo', ['name' => $wave['name']])),
                                                danger: true,
                                            }).then((ok) => ok && $wire.undoStart('{{ $wave['ulid'] }}'))"
                                        >{{ __('ui.events.start_undo') }}</x-ui.button>
                                    @else
                                        <span class="text-sm text-muted">{{ __('ui.events.start_wait') }}</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if ($checkinWave === $wave['ulid'])
                            {{-- Sección de check-in de la oleada (ISSUE-165): bajo su fila, una
                                 sola abierta. Lista paginada server-side (10) con búsqueda y el
                                 toggle Confirmar/Desmarcar (start.manage y evento no cerrado);
                                 el wire:poll.15s del tablero la refresca junto a los contadores. --}}
                            <tr wire:key="checkin-{{ $wave['ulid'] }}">
                                <td colspan="8" class="border-t border-neutral-200 bg-neutral-50 px-4 py-4 dark:border-neutral-800 dark:bg-neutral-900/40">
                                    <div class="flex flex-col gap-3">
                                        <div class="flex flex-wrap items-center justify-between gap-3">
                                            <p class="text-sm text-muted">
                                                {{ __('ui.events.checkin_summary', [
                                                    'total' => $wave['entries_total'],
                                                    'confirmed' => $wave['entries_confirmed'],
                                                    'finished' => $wave['entries_finished'],
                                                ]) }}
                                            </p>
                                            @if ($eventClosed)
                                                <x-ui.badge variant="warning" icon="lock">{{ __('ui.events.checkin_closed_note') }}</x-ui.badge>
                                            @endif
                                        </div>

                                        <label class="search max-w-xs">
                                            <x-ui.icon name="search" />
                                            <input
                                                type="search"
                                                class="form-control"
                                                placeholder="{{ __('ui.events.checkin_search_placeholder') }}"
                                                aria-label="{{ __('ui.events.checkin_search_aria') }}"
                                                wire:model.live.debounce.400ms="checkinQuery"
                                            >
                                        </label>

                                        <x-ui.table compact :headers="[
                                            ['label' => __('ui.events.header_bib'), 'align' => 'right', 'class' => 'mono'],
                                            __('ui.events.header_athlete'),
                                            __('ui.events.checkin_header_state'),
                                            __('ui.events.header_actions'),
                                        ]">
                                            @forelse ($checkin as $row)
                                                <tr wire:key="checkin-entry-{{ $row['ulid'] }}">
                                                    <td class="td-right mono">{{ $row['bib'] }}</td>
                                                    <td><span class="text-strong">{{ $row['athlete'] }}</span></td>
                                                    <td>
                                                        <x-ui.badge :variant="$row['checked_in'] !== null ? 'success' : 'neutral'" :dot="$row['checked_in'] !== null">
                                                            {{ $row['checked_in'] !== null ? __('ui.events.checkin_state_confirmed') : __('ui.events.checkin_state_pending') }}
                                                        </x-ui.badge>
                                                        @if ($row['checked_in'] !== null)
                                                            <span class="mono text-muted"> · {{ $row['checked_in'] }}</span>
                                                        @endif
                                                    </td>
                                                    <td>
                                                        @if ($canCheckin)
                                                            @if ($row['checked_in'] !== null)
                                                                <x-ui.button
                                                                    variant="danger-soft"
                                                                    size="sm"
                                                                    icon="x"
                                                                    wire:click="uncheckIn('{{ $row['ulid'] }}')"
                                                                    wire:loading.attr="disabled"
                                                                    wire:target="uncheckIn"
                                                                >{{ __('ui.events.checkin_unconfirm') }}</x-ui.button>
                                                            @else
                                                                <x-ui.button
                                                                    variant="primary"
                                                                    size="sm"
                                                                    icon="check"
                                                                    wire:click="checkIn('{{ $row['ulid'] }}')"
                                                                    wire:loading.attr="disabled"
                                                                    wire:target="checkIn"
                                                                >{{ __('ui.events.checkin_confirm') }}</x-ui.button>
                                                            @endif
                                                        @else
                                                            <span class="text-sm text-muted">—</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="4" class="text-sm text-muted">{{ __('ui.events.checkin_none') }}</td>
                                                </tr>
                                            @endforelse
                                            <x-slot:footer>
                                                {{ $checkin->links('components.ui.pagination') }}
                                            </x-slot:footer>
                                        </x-ui.table>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    </div>
</div>

@once
    <script>
        /* Reloj vivo del tablero (ISSUE-132, RF-42): offset = server_now −
           Date.now() del navegador; el tick deriva del reloj local y cada
           60 s vuelve a pedir la hora oficial ($wire.syncClock), así la
           deriva queda < 1 s/h. El store tcClock publica la hora formateada
           para que las confirmaciones muestren la hora de sistema. */
        window.tcStartClock ||= (config) => ({
            offsetMs: 0,
            clock: '',
            init() {
                this.applyServerNow(config.server_now);
                this.tick();
                setInterval(() => this.tick(), 500);
                setInterval(async () => {
                    try {
                        this.applyServerNow(await this.$wire.syncClock());
                    } catch (error) {
                        /* sin respuesta: el offset vigente sigue mandando */
                    }
                }, 60000);
            },
            applyServerNow(serverNow) {
                if (! Number.isFinite(serverNow)) {
                    return;
                }
                this.offsetMs = serverNow - Date.now();
                window.Alpine?.store('tcClock', { now: this.clock, offsetMs: this.offsetMs });
            },
            tick() {
                const moment = new Date(Date.now() + this.offsetMs);
                this.clock = this.format(moment);
                window.Alpine?.store('tcClock', { now: this.clock, offsetMs: this.offsetMs });
            },
            format(moment) {
                try {
                    return new Intl.DateTimeFormat('es-VE', {
                        hour: '2-digit',
                        minute: '2-digit',
                        second: '2-digit',
                        hourCycle: 'h23',
                        timeZone: config.timezone,
                    }).format(moment);
                } catch (error) {
                    return moment.toTimeString().slice(0, 8);
                }
            },
        });
    </script>
@endonce
