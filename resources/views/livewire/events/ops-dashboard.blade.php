<?php

use App\Actions\Ops\GetOpsMetrics;
use App\Actions\Ops\GetSystemHealth;
use App\Models\Event;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
| RNF-24 (TQ-053, plan TQ-051) — Panel de operación del evento: métricas
| REALES del cronometraje (marcas recientes, pulso de la última llegada,
| recálculo pendiente, cola) y health checks de la infraestructura (BD,
| Redis, Reverb). Cero cálculo en pantalla: todo sale de las Actions
| (ADR-011/012). Ver exige results.view — el operador del día de carrera.
| Refresco manual y sondeo suave de 30 s (no reemplaza al tiempo real).
*/

new #[Layout('components.layouts.panel')] #[Title('Operación')] class extends Component
{
    public Event $event;

    /** @var array{marks_last_1h: int, marks_last_24h: int, last_mark_age: int|null, recalc_pending: int, queue_depth: int} */
    public array $metrics = [];

    /** @var array{database: bool, redis: bool, reverb: bool} */
    public array $health = [];

    public function mount(Event $event): void
    {
        $this->event = $event;
        $this->refresh();
    }

    public function refresh(): void
    {
        $this->metrics = app(GetOpsMetrics::class)($this->event);
        $this->health = app(GetSystemHealth::class)();
    }

    public function render(): View
    {
        return view('livewire.events.ops-dashboard', [
            'eventName' => $this->event->name,
        ]);
    }
}
?>

<div class="flex flex-col gap-4" wire:poll.30s>
    <x-ui.page-header :title="__('ui.events.ops_title')" :subtitle="$eventName">
        <x-slot:actions>
            <x-ui.button variant="outline" icon="refresh-cw" wire:click="refresh" wire:loading.attr="disabled" wire:target="refresh">
                {{ __('ui.events.ops_refresh') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <x-ui.kpi :label="__('ui.events.ops_kpi_marks_1h')" :value="$metrics['marks_last_1h']" icon="zap" />
        <x-ui.kpi :label="__('ui.events.ops_kpi_marks_24h')" :value="$metrics['marks_last_24h']" icon="clock" />
        <x-ui.kpi
            :label="__('ui.events.ops_kpi_last_mark')"
            :value="$metrics['last_mark_age'] !== null ? $metrics['last_mark_age'].' s' : __('ui.events.ops_last_mark_none')"
            icon="heart-pulse"
        />
        <x-ui.kpi :label="__('ui.events.ops_kpi_recalc')" :value="$metrics['recalc_pending']" icon="refresh-cw" />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <x-ui.card padding="none">
            <div class="p-4 flex flex-col gap-3">
                <h3 class="font-medium text-strong">{{ __('ui.events.ops_health') }}</h3>
                <div class="flex flex-wrap gap-2" data-field="ops-health">
                    @foreach ([
                        'database' => __('ui.events.ops_health_database'),
                        'redis' => __('ui.events.ops_health_redis'),
                        'reverb' => __('ui.events.ops_health_reverb'),
                    ] as $service => $label)
                        <x-ui.badge :variant="$health[$service] ? 'success' : 'danger'" dot>
                            {{ $label }}
                        </x-ui.badge>
                    @endforeach
                </div>
                <p class="text-sm text-muted">{{ __('ui.events.ops_health_hint') }}</p>
            </div>
        </x-ui.card>

        <x-ui.card padding="none">
            <div class="p-4 flex flex-col gap-3">
                <h3 class="font-medium text-strong">{{ __('ui.events.ops_kpi_queue') }}</h3>
                <x-ui.kpi :label="__('ui.events.ops_kpi_queue')" :value="$metrics['queue_depth']" icon="layers" />
                <p class="text-sm text-muted">{{ __('ui.events.ops_queue_hint') }}</p>
            </div>
        </x-ui.card>
    </div>
</div>
