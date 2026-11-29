<?php

use App\Actions\Events\ListEventDistances;
use App\Models\Event;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
| ISSUE-127 (TQ-041) — Pantalla de Distancias: mapa de LECTURA de las
| carreras del evento — una tarjeta por distancia con sus oleadas (hora
| programada H:i:s.v en mono, zona del evento), las categorías en uso y
| los KPIs de inscritos/llegadas efectivas. Pantalla = componente Volt
| funcional (ISSUE-106); el dato sale de la Action de dominio y nada se
| calcula aquí (ADR-011/ADR-012). La distancia vive en el nombre de la
| carrera (TQ-025): la EDICIÓN queda delegada al gestor de eventos
| (?edit) y su enlace solo aparece con events.manage — la UI oculta, el
| servidor autoriza. Ver exige events.view (ruta, matriz ISSUE-159).
*/

new #[Layout('components.layouts.panel')] #[Title('Distancias')] class extends Component
{
    public Event $event;

    public function mount(Event $event): void
    {
        $this->event = $event;
    }

    /**
     * @return array<string, mixed>
     */
    public function with(): array
    {
        return app(ListEventDistances::class)($this->event);
    }
}

?>

<div class="flex flex-col gap-4">
    <x-ui.page-header :title="__('ui.events.distances_title')" subtitle="{{ $event->name }} · {{ __('ui.events.distances_text') }}">
        <x-slot:actions>
            {{-- La edición de carreras vive en el gestor de eventos (TQ-025):
                 enlace ?edit que precarga el modal; solo con events.manage. --}}
            @can('events.manage')
                <x-ui.button
                    variant="outline"
                    icon="pencil"
                    href="{{ route('events.index', ['edit' => $event->ulid]) }}"
                >
                    {{ __('ui.events.dist_edit') }}
                </x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    @if (count($rows) === 0)
        <x-ui.card padding="none">
            <x-ui.empty-state
                icon="route"
                :title="__('ui.events.dist_empty_title')"
                :text="__('ui.events.dist_empty_text')"
            >
                @can('events.manage')
                    <x-ui.button
                        variant="outline"
                        icon="pencil"
                        href="{{ route('events.index', ['edit' => $event->ulid]) }}"
                    >
                        {{ __('ui.events.wave_no_races_cta') }}
                    </x-ui.button>
                @endcan
            </x-ui.empty-state>
        </x-ui.card>
    @else
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            @foreach ($rows as $race)
                <div class="card">
                    <div class="card-body flex flex-col gap-4">
                        <h3 class="text-2xl font-bold text-strong">{{ $race['name'] }}</h3>

                        <div class="flex flex-col gap-2">
                            <span class="text-xs uppercase tracking-wide text-muted">{{ __('ui.events.dist_waves_label') }}</span>
                            @if (count($race['waves']) === 0)
                                <p class="text-sm text-muted">{{ __('ui.events.dist_no_waves') }}</p>
                            @else
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($race['waves'] as $wave)
                                        <span class="chip">
                                            <x-ui.icon name="clock" />
                                            <span>{{ $wave['name'] }}</span>
                                            <span class="mono">{{ $wave['scheduled'] ?? '—' }}</span>
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div class="flex flex-col gap-2">
                            <span class="text-xs uppercase tracking-wide text-muted">{{ __('ui.events.dist_categories_label') }}</span>
                            @if (count($race['categories']) === 0)
                                <p class="text-sm text-muted">{{ __('ui.events.dist_no_categories') }}</p>
                            @else
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($race['categories'] as $category)
                                        <x-ui.badge :variant="$category['for_teams'] ? 'info' : 'neutral'" :icon="$category['for_teams'] ? 'users' : null">
                                            {{ $category['name'] }}@if ($category['for_teams'])<span class="sr-only"> ({{ __('ui.events.cat_type_teams') }})</span>@endif
                                        </x-ui.badge>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <x-ui.kpi :label="__('ui.events.header_entries')" :value="(string) $race['entries_total']" icon="users" />
                            <x-ui.kpi :label="__('ui.events.results_kpi_arrived')" :value="(string) $race['arrivals']" icon="medal" />
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
