<?php

/*
| ISSUE-162 (TQ-030) — Gestor de inscripciones: solo componentes del kit
| x-ui.* y clases del sistema; sin CSS/JS ad-hoc. Dorsal mono tabular (§1.3),
| menores con nombre público (INV-06) y documento ausente de la pantalla; el
| picker enmascara el documento (RNF-13). Estados visibles siempre: esqueleto
| en carga, vacíos (con y sin filtros), errores bajo el campo, toasts y
| confirmación en la baja lógica (spec/09-ui-estilo.md §6).
*/

?>

<div
    class="flex flex-col gap-4"
    x-data="{ entryModal: false, adjustmentModal: false, recategorizeModal: false, exportModal: false }"
    @open-entry-modal.window="entryModal = true"
    @close-entry-modal.window="entryModal = false"
    @open-adjustment-modal.window="adjustmentModal = true"
    @close-adjustment-modal.window="adjustmentModal = false"
    @open-recategorize-modal.window="recategorizeModal = true"
    @close-recategorize-modal.window="recategorizeModal = false"
>
    <x-ui.page-header :title="__('ui.events.entries_title')" :subtitle="$eventName">
        <x-slot:actions>
            {{-- Exportación de inscritos (ISSUE-079/RF-67, TQ-049): visible
                 para todo entries.view; el modal es un formulario GET puro
                 con los filtros vigentes y las columnas elegibles. --}}
            <x-ui.button
                variant="outline"
                icon="download"
                @click="exportModal = true"
            >
                {{ __('ui.events.export_btn') }}
            </x-ui.button>
            @can('entries.manage')
                {{-- Recategorización en bloque (ISSUE-164 fase 2, TQ-038):
                     solo con el evento abierto; el servidor revalida igual. --}}
                @if (! $eventClosed)
                    <x-ui.button
                        variant="outline"
                        icon="refresh-cw"
                        wire:click="startRecategorization"
                        wire:loading.attr="disabled"
                        wire:target="startRecategorization"
                    >
                        {{ __('ui.events.recategorize_btn') }}
                    </x-ui.button>
                @endif
                {{-- Importación masiva (ISSUE-166, TQ-046): pantalla por pasos
                     con previsualización fiel y lotes transaccionales. --}}
                <x-ui.button
                    variant="outline"
                    icon="upload"
                    :href="route('events.entries.import', $eventUlid)"
                >
                    {{ __('ui.events.import_link') }}
                </x-ui.button>
                <x-ui.button variant="primary" icon="user-plus" wire:click="startCreate">
                    {{ __('ui.events.entry_new') }}
                </x-ui.button>
            @endcan
        </x-slot:actions>
    </x-ui.page-header>

    @if (count($races) === 0)
        {{-- Sin carreras no hay alta posible: el evento se configura primero. --}}
        <x-ui.card padding="none">
            <x-ui.empty-state
                icon="clipboard-list"
                :title="__('ui.events.entry_no_setup_title')"
                :text="__('ui.events.entry_no_setup_text')"
            >
                <x-ui.button
                    variant="outline"
                    icon="pencil"
                    href="{{ route('events.index', ['edit' => $eventUlid]) }}"
                >
                    {{ __('ui.events.wave_no_races_cta') }}
                </x-ui.button>
            </x-ui.empty-state>
        </x-ui.card>
    @endif

    <x-ui.card padding="none">
        <div class="toolbar">
            <label class="search">
                <x-ui.icon name="search" />
                <input
                    type="search"
                    class="form-control"
                    placeholder="{{ __('ui.events.entry_search_placeholder') }}"
                    aria-label="{{ __('ui.events.entry_search_aria') }}"
                    wire:model.live.debounce.400ms="q"
                >
            </label>

            <select
                class="form-control"
                aria-label="{{ __('ui.events.entry_filter_race') }}"
                wire:model.live="race"
            >
                <option value="">{{ __('ui.events.entry_filter_all_races') }}</option>
                @foreach ($races as $raceOption)
                    <option value="{{ $raceOption['ulid'] }}">{{ $raceOption['name'] }}</option>
                @endforeach
            </select>

            <select
                class="form-control"
                aria-label="{{ __('ui.events.entry_filter_category') }}"
                wire:model.live="category"
            >
                <option value="">{{ __('ui.events.entry_filter_all_categories') }}</option>
                @foreach ($categories as $categoryOption)
                    <option value="{{ $categoryOption['ulid'] }}">{{ $categoryOption['name'] }}</option>
                @endforeach
            </select>

            <select
                class="form-control"
                aria-label="{{ __('ui.events.entry_filter_status') }}"
                wire:model.live="status"
            >
                <option value="">{{ __('ui.events.entry_filter_all_statuses') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="{{ $statusOption }}">{{ __('ui.events.entry_status_'.$statusOption) }}</option>
                @endforeach
            </select>

            @if (trim($q) !== '' || $race !== '' || $category !== '' || $status !== '')
                <span class="chip" wire:key="entry-count">
                    <x-ui.icon name="list-filter" />
                    {{ $entries->total() }} {{ trans_choice('ui.events.entry_results', $entries->total()) }}
                </span>
                <x-ui.button variant="ghost" size="sm" icon="x" wire:click="clearFilters">
                    {{ __('ui.events.entry_filter_clear') }}
                </x-ui.button>
            @endif
        </div>

        {{-- Carga: esqueleto acotado a la tabla mientras consulta (P4/G13) --}}
        <div wire:loading.delay wire:target="gotoPage,previousPage,nextPage,q,race,category,status" class="flex flex-col gap-2 p-4">
            @foreach (range(1, 6) as $row)
                <div class="skeleton h-9" wire:key="skeleton-{{ $row }}"></div>
            @endforeach
        </div>

        <div wire:loading.remove.delay wire:target="gotoPage,previousPage,nextPage,q,race,category,status">
            @if ($entries->isEmpty())
                @php($filtered = trim($q) !== '' || $race !== '' || $category !== '' || $status !== '')
                <x-ui.empty-state
                    icon="clipboard-list"
                    :title="$filtered ? __('ui.events.entry_empty_filtered_title') : __('ui.events.entries_none_title')"
                    :text="$filtered ? __('ui.events.entry_empty_filtered_text') : __('ui.events.entries_none_text')"
                >
                    @if (! $filtered)
                        @can('entries.manage')
                            <x-ui.button variant="primary" icon="user-plus" wire:click="startCreate">
                                {{ __('ui.events.entry_new') }}
                            </x-ui.button>
                        @endcan
                    @endif
                </x-ui.empty-state>
            @else
                <x-ui.table :headers="$headers">
                    @foreach ($entries as $entry)
                        <tr wire:key="entry-{{ $entry->ulid }}">
                            <td class="td-right mono">{{ $entry->bib }}</td>
                            <td class="font-medium text-strong">
                                @if ($entry->team !== null)
                                    {{-- Fila de equipo (TQ-039): el nombre del equipo con su
                                         badge; sin PII de integrantes (INV-06). --}}
                                    <span class="inline-flex flex-wrap items-center gap-2">
                                        <span data-field="entry-team-name">{{ $entry->team->name }}</span>
                                        <x-ui.badge variant="neutral" icon="users">{{ __('ui.events.entry_team_badge') }}</x-ui.badge>
                                    </span>
                                @else
                                    {{ $entry->person?->publicName() ?? '—' }}
                                @endif
                            </td>
                            <td>{{ $entry->category?->name ?? '—' }}</td>
                            <td>{{ $entry->race?->name ?? '—' }}</td>
                            <td>
                                @if ($entry->status === 'cancelled')
                                    <x-ui.badge variant="danger">{{ __('ui.events.entry_status_cancelled') }}</x-ui.badge>
                                @else
                                    <x-ui.badge variant="success" dot>{{ __('ui.events.entry_status_registered') }}</x-ui.badge>
                                @endif
                            </td>
                            <td class="td-right">
                                <span class="inline-flex items-center justify-end gap-1">
                                    {{-- Planilla PDF (ISSUE-163, TQ-034): descarga directa
                                         por <a href> — sin JS; la ruta autoriza con
                                         entries.view, el mismo permiso de la pantalla. --}}
                                    @can('entries.view')
                                        <x-ui.icon-button
                                            icon="file-text"
                                            :tip="__('ui.events.entry_planilla_tip')"
                                            :href="route('entries.planilla', $entry->ulid)"
                                        />
                                        {{-- Ajustes de tiempo (ISSUE-164 fase 1, TQ-037):
                                             abre el modal con el historial; alta/borrado
                                             quedan dentro, gated por entries.manage y
                                             bloqueados si el evento cerró. --}}
                                        <x-ui.icon-button
                                            icon="scale"
                                            :tip="__('ui.events.adjust_tip')"
                                            wire:click="openAdjustments('{{ $entry->ulid }}')"
                                            wire:loading.attr="disabled"
                                            wire:target="openAdjustments"
                                        />
                                    @endcan
                                    @can('entries.manage')
                                        @if ($entry->status === 'cancelled')
                                            <x-ui.icon-button
                                                icon="rotate-ccw"
                                                :tip="__('ui.events.entry_reactivate_tip')"
                                                wire:click="reactivateEntry('{{ $entry->ulid }}')"
                                            />
                                        @else
                                            <x-ui.icon-button
                                                icon="ban"
                                                :tip="__('ui.events.entry_cancel_tip')"
                                                color="danger"
                                                wire:click="cancelEntry('{{ $entry->ulid }}')"
                                                wire:confirm="{{ __('ui.events.entry_cancel_confirm', ['name' => $entry->person?->publicName() ?? $entry->team?->name ?? '—', 'bib' => $entry->bib]) }}"
                                            />
                                        @endif
                                    @endcan
                                </span>
                            </td>
                        </tr>
                    @endforeach

                    <x-slot:footer>
                        {{ $entries->links('components.ui.pagination') }}
                    </x-slot:footer>
                </x-ui.table>
            @endif
        </div>
    </x-ui.card>

    {{-- Alta individual (ISSUE-162): picker de personas, categoría automática
         previsualizada y dorsal sugerido editable. --}}
    <x-ui.modal
        show="entryModal"
        :title="__('ui.events.entry_new')"
        :subtitle="$mode === 'team' ? __('ui.events.entry_modal_subtitle_team') : __('ui.events.entry_modal_subtitle')"
        size="lg"
    >
        <form wire:submit="save" id="entry-form" class="flex flex-col gap-4">
            {{-- Tipo de inscripción (ISSUE-164 fase final, TQ-039): persona O
                 equipo; cambiar suelta al sujeto elegido, no la carrera/oleada/dorsal. --}}
            <div
                class="grid grid-cols-2 gap-1 rounded-[12px] border border-neutral-200 p-1 dark:border-neutral-800"
                role="group"
                aria-label="{{ __('ui.events.entry_mode_aria') }}"
                data-field="entry-mode"
            >
                <button
                    type="button"
                    class="flex items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-colors {{ $mode === 'person' ? 'bg-neutral-900 text-white dark:bg-neutral-100 dark:text-neutral-900' : 'text-muted hover:bg-neutral-100 dark:hover:bg-neutral-900' }}"
                    wire:click="changeMode('person')"
                >
                    <x-ui.icon name="user" />
                    {{ __('ui.events.entry_mode_person') }}
                </button>
                <button
                    type="button"
                    class="flex items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium transition-colors {{ $mode === 'team' ? 'bg-neutral-900 text-white dark:bg-neutral-100 dark:text-neutral-900' : 'text-muted hover:bg-neutral-100 dark:hover:bg-neutral-900' }}"
                    wire:click="changeMode('team')"
                >
                    <x-ui.icon name="users" />
                    {{ __('ui.events.entry_mode_team') }}
                </button>
            </div>

            @if ($mode === 'person')
                <x-ui.form-group
                    :label="__('ui.events.entry_athlete')"
                    for="entry-person"
                    required
                    :help="$selected === null ? __('ui.events.entry_athlete_help') : null"
                    :error="$errors->first('form.person_ulid')"
                >
                    @if ($selected === null)
                    <input
                        id="entry-person"
                        type="search"
                        class="form-control"
                        placeholder="{{ __('ui.events.entry_athlete_placeholder') }}"
                        aria-label="{{ __('ui.events.entry_search_aria') }}"
                        wire:model.live.debounce.400ms="personQuery"
                    >

                    @if ($personResults !== null)
                        <div wire:loading.delay wire:target="personQuery" class="flex flex-col gap-2">
                            <div class="skeleton h-10" wire:key="picker-loading"></div>
                        </div>

                        <div wire:loading.remove.delay wire:target="personQuery" class="flex flex-col gap-2">
                            @if ($personResults->isEmpty())
                                <x-ui.empty-state
                                    icon="users"
                                    :title="__('ui.events.entry_picker_none_title')"
                                    :text="__('ui.events.entry_picker_none_text')"
                                />
                            @else
                                <ul class="flex flex-col gap-2">
                                    @foreach ($personResults as $person)
                                        <li wire:key="picker-{{ $person->ulid }}">
                                            <button
                                                type="button"
                                                class="flex w-full flex-wrap items-center gap-2 rounded-[12px] border border-neutral-200 p-3 text-left hover:bg-neutral-50 dark:border-neutral-800 dark:hover:bg-neutral-900"
                                                wire:click="selectPerson('{{ $person->ulid }}')"
                                            >
                                                <span class="font-medium">{{ $person->publicName() }}</span>
                                                <span class="mono text-xs text-muted">{{ \App\Support\MaskDocument::mask($person->document) }}</span>
                                                <span class="chip">{{ $person->gender }}</span>
                                                <span class="ml-auto mono text-xs text-muted">{{ $person->birthdate->age }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endif
                @else
                    <div class="flex flex-col gap-3 rounded-[12px] border border-neutral-200 p-3 dark:border-neutral-800">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium text-strong">{{ $selected['name'] }}</span>
                            <span class="mono text-xs text-muted">{{ $selected['document'] }}</span>
                            <span class="chip">{{ $selected['gender'] }}</span>
                            <span class="ml-auto">
                                <x-ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="changePerson">
                                    {{ __('ui.events.entry_picker_change') }}
                                </x-ui.button>
                            </span>
                        </div>

                        {{-- Previsualización en vivo de la categoría que se asignará:
                             la MISMA regla que aplicará CreateEntry al guardar. --}}
                        <div class="flex flex-wrap items-center gap-2" data-field="entry-category-preview">
                            <span class="text-xs text-muted">{{ __('ui.events.entry_preview_age', ['age' => $selected['age']]) }}</span>
                            @if ($selected['category'] !== null)
                                <x-ui.badge variant="info" icon="tag">{{ $selected['category'] }}</x-ui.badge>
                            @else
                                <x-ui.badge variant="danger" icon="triangle-alert">
                                    {{ __('ui.events.entry_preview_none', ['age' => $selected['age'], 'gender' => $selected['gender']]) }}
                                </x-ui.badge>
                            @endif
                        </div>
                    </div>
                @endif
            </x-ui.form-group>
            @else
                {{-- Sujeto equipo (TQ-039): picker por nombre con su
                     organización; sin PII de integrantes (INV-06). --}}
                <x-ui.form-group
                    :label="__('ui.events.entry_team')"
                    for="entry-team"
                    required
                    :help="$selectedTeam === null ? __('ui.events.entry_team_help') : null"
                    :error="$errors->first('form.team_ulid')"
                >
                    @if ($selectedTeam === null)
                        <input
                            id="entry-team"
                            type="search"
                            class="form-control"
                            placeholder="{{ __('ui.events.entry_team_placeholder') }}"
                            aria-label="{{ __('ui.events.entry_team_search_aria') }}"
                            wire:model.live.debounce.400ms="teamQuery"
                        >

                        @if ($teamResults !== null)
                            <div wire:loading.delay wire:target="teamQuery" class="flex flex-col gap-2">
                                <div class="skeleton h-10" wire:key="team-picker-loading"></div>
                            </div>

                            <div wire:loading.remove.delay wire:target="teamQuery" class="flex flex-col gap-2">
                                @if ($teamResults->isEmpty())
                                    <x-ui.empty-state
                                        icon="users"
                                        :title="__('ui.events.entry_team_picker_none_title')"
                                        :text="__('ui.events.entry_team_picker_none_text')"
                                    />
                                @else
                                    <ul class="flex flex-col gap-2">
                                        @foreach ($teamResults as $team)
                                            <li wire:key="team-picker-{{ $team->ulid }}">
                                                <button
                                                    type="button"
                                                    class="flex w-full flex-wrap items-center gap-2 rounded-[12px] border border-neutral-200 p-3 text-left hover:bg-neutral-50 dark:border-neutral-800 dark:hover:bg-neutral-900"
                                                    wire:click="selectTeam('{{ $team->ulid }}')"
                                                >
                                                    <span class="font-medium">{{ $team->name }}</span>
                                                    <span class="chip">{{ $team->organization?->name ?? '—' }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endif
                    @else
                        <div class="flex flex-wrap items-center gap-2 rounded-[12px] border border-neutral-200 p-3 dark:border-neutral-800">
                            <span class="font-medium text-strong">{{ $selectedTeam['name'] }}</span>
                            <span class="chip">{{ $selectedTeam['organization'] }}</span>
                            <span class="ml-auto">
                                <x-ui.button variant="ghost" size="sm" icon="refresh-cw" wire:click="changeTeam">
                                    {{ __('ui.events.entry_team_picker_change') }}
                                </x-ui.button>
                            </span>
                        </div>
                    @endif
                </x-ui.form-group>

                {{-- Categoría de equipo (TQ-039): SOLO las for_teams del
                     evento — auto con exactamente una, select obligatorio
                     con varias y aviso accionable con cero (un equipo no
                     tiene edad/género que derivar). --}}
                @if (count($teamCategories) === 0)
                    <x-ui.alert type="warning">{{ __('ui.events.entry_err_no_team_category') }}</x-ui.alert>
                @elseif (count($teamCategories) === 1)
                    <div class="flex flex-wrap items-center gap-2" data-field="entry-team-category-preview">
                        <span class="text-xs text-muted">{{ __('ui.events.entry_team_category_auto') }}</span>
                        <x-ui.badge variant="info" icon="tag">{{ $teamCategories[0]['name'] }}</x-ui.badge>
                    </div>
                @else
                    <x-ui.form-group
                        :label="__('ui.events.entry_team_category')"
                        for="entry-team-category"
                        required
                        :error="$errors->first('form.category_ulid')"
                    >
                        <select id="entry-team-category" class="form-control" wire:model="form.category_ulid">
                            <option value="" disabled>{{ __('ui.events.entry_team_category_placeholder') }}</option>
                            @foreach ($teamCategories as $teamCategory)
                                <option value="{{ $teamCategory['ulid'] }}">{{ $teamCategory['name'] }}</option>
                            @endforeach
                        </select>
                    </x-ui.form-group>
                @endif
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.form-group
                    :label="__('ui.events.entry_race')"
                    for="entry-race"
                    required
                    :error="$errors->first('form.race_ulid')"
                >
                    <select id="entry-race" class="form-control" wire:model.live="form.race_ulid">
                        <option value="" disabled>{{ __('ui.events.entry_race_placeholder') }}</option>
                        @foreach ($races as $raceOption)
                            <option value="{{ $raceOption['ulid'] }}">{{ $raceOption['name'] }}</option>
                        @endforeach
                    </select>
                </x-ui.form-group>

                <x-ui.form-group
                    :label="__('ui.events.entry_wave')"
                    for="entry-wave"
                    required
                    :help="__('ui.events.entry_wave_help')"
                    :error="$errors->first('form.wave_ulid')"
                >
                    @php($currentRace = collect($races)->first(fn ($raceOption) => $raceOption['ulid'] === $form['race_ulid']))
                    <select id="entry-wave" class="form-control" wire:model="form.wave_ulid">
                        <option value="" disabled>{{ __('ui.events.entry_wave_placeholder') }}</option>
                        @foreach (($currentRace['waves'] ?? []) as $waveOption)
                            <option value="{{ $waveOption['ulid'] }}">{{ $waveOption['name'] }}</option>
                        @endforeach
                    </select>
                </x-ui.form-group>
            </div>

            <x-ui.form-group
                :label="__('ui.events.entry_bib')"
                for="entry-bib"
                :help="__('ui.events.entry_bib_help')"
                :error="$errors->first('form.bib')"
            >
                <input
                    id="entry-bib"
                    type="number"
                    class="form-control mono"
                    min="1"
                    max="99999"
                    inputmode="numeric"
                    wire:model="form.bib"
                >
            </x-ui.form-group>
        </form>

        <x-slot:footer>
            <x-ui.button variant="ghost" icon="x" @click="entryModal = false">{{ __('ui.events.cancel') }}</x-ui.button>
            <x-ui.button variant="primary" icon="check" type="submit" form="entry-form" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ __('ui.events.create') }}</span>
                <span wire:loading wire:target="save" class="spinner" aria-hidden="true"></span>
            </x-ui.button>
        </x-slot:footer>
    </x-ui.modal>

    {{-- Ajustes de tiempo de la inscripción (ISSUE-164 fase 1, TQ-037):
         historial acumulable (tipo badge, delta mono, motivo, cuándo) +
         alta y borrado físico SOLO en evento no cerrado; cada cambio
         dispara el recálculo del net. --}}
    <x-ui.modal
        show="adjustmentModal"
        :title="__('ui.events.adjust_modal_title')"
        :subtitle="__('ui.events.adjust_modal_subtitle')"
        size="lg"
    >
        @if ($adjustment !== null)
            @php($canAdjust = auth()->user()?->can('entries.manage') && ! $adjustment['closed'])
            <div class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                    <span class="mono text-base font-semibold">#{{ $adjustment['bib'] }}</span>
                    <span class="font-medium text-strong">{{ $adjustment['athlete'] ?? '—' }}</span>
                    <span class="ml-auto flex items-center gap-2">
                        <span class="text-xs text-muted">{{ __('ui.events.adjust_total') }}</span>
                        <span class="mono text-base font-semibold">{{ $adjustment['total'] }}</span>
                    </span>
                </div>

                @if ($adjustment['closed'])
                    <x-ui.alert type="warning">{{ __('ui.events.adjust_err_closed') }}</x-ui.alert>
                @endif

                @if (count($adjustment['adjustments']) === 0)
                    <x-ui.empty-state
                        icon="scale"
                        :title="__('ui.events.adjust_none_title')"
                        :text="__('ui.events.adjust_none_text')"
                    />
                @else
                    <ul class="flex flex-col gap-3">
                        @foreach ($adjustment['adjustments'] as $item)
                            <li
                                class="flex flex-col gap-1 rounded-[12px] border border-neutral-200 p-3 dark:border-neutral-800"
                                wire:key="adjustment-{{ $item['ulid'] }}"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-ui.badge :variant="$adjustmentVariants[$item['type']] ?? 'neutral'">
                                        {{ __('ui.events.adjust_type_'.$item['type']) }}
                                    </x-ui.badge>
                                    <span class="mono text-sm font-semibold">{{ $item['delta'] }}</span>
                                    <span class="ml-auto mono text-xs text-muted">{{ $item['when'] }}</span>
                                    @if ($canAdjust)
                                        <x-ui.icon-button
                                            icon="trash-2"
                                            :tip="__('ui.events.adjust_delete_tip')"
                                            color="danger"
                                            wire:click="removeAdjustment('{{ $item['ulid'] }}')"
                                            wire:confirm="{{ __('ui.events.adjust_delete_confirm', ['delta' => $item['delta'], 'reason' => $item['reason']]) }}"
                                            wire:loading.attr="disabled"
                                            wire:target="removeAdjustment"
                                        />
                                    @endif
                                </div>
                                <p class="text-sm">{{ $item['reason'] }}</p>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($canAdjust)
                    <form wire:submit="saveAdjustment" id="adjustment-form" class="flex flex-col gap-4 border-t border-neutral-200 pt-4 dark:border-neutral-800">
                        <p class="font-medium text-strong">{{ __('ui.events.adjust_new_section') }}</p>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-ui.form-group :label="__('ui.events.adjust_type')" for="adjustment-type" required>
                                <select id="adjustment-type" class="form-control" wire:model="adjType">
                                    @foreach ($adjustmentTypes as $typeOption)
                                        <option value="{{ $typeOption }}">{{ __('ui.events.adjust_type_'.$typeOption) }}</option>
                                    @endforeach
                                </select>
                            </x-ui.form-group>

                            <x-ui.form-group
                                :label="__('ui.events.adjust_seconds')"
                                for="adjustment-seconds"
                                required
                                :help="__('ui.events.adjust_seconds_help')"
                            >
                                <input
                                    id="adjustment-seconds"
                                    type="number"
                                    step="0.1"
                                    class="form-control mono"
                                    placeholder="{{ __('ui.events.adjust_seconds_placeholder') }}"
                                    wire:model="adjSeconds"
                                >
                            </x-ui.form-group>
                        </div>

                        <x-ui.form-group :label="__('ui.events.adjust_reason')" for="adjustment-reason" required :help="__('ui.events.adjust_reason_help')">
                            <textarea
                                id="adjustment-reason"
                                class="form-control"
                                rows="3"
                                maxlength="255"
                                placeholder="{{ __('ui.events.adjust_reason_placeholder') }}"
                                wire:model="adjReason"
                            ></textarea>
                        </x-ui.form-group>
                    </form>
                @endif
            </div>

            <x-slot:footer>
                <x-ui.button variant="ghost" icon="x" wire:click="closeAdjustments">{{ __('ui.events.cancel') }}</x-ui.button>
                @if ($canAdjust)
                    <x-ui.button variant="primary" icon="plus" type="submit" form="adjustment-form" wire:loading.attr="disabled" wire:target="saveAdjustment">
                        <span wire:loading.remove wire:target="saveAdjustment">{{ __('ui.events.adjust_new_section') }}</span>
                        <span wire:loading wire:target="saveAdjustment" class="spinner" aria-hidden="true"></span>
                    </x-ui.button>
                @endif
            </x-slot:footer>
        @endif
    </x-ui.modal>

    {{-- Recategorización en bloque (ISSUE-164 fase 2, TQ-038): antes/después
         por inscripción con badge de cambio, advertencias «sin categoría» y
         confirmación tcConfirm con el N exacto. Nada se muta hasta aplicar. --}}
    <x-ui.modal
        show="recategorizeModal"
        :title="__('ui.events.recategorize_modal_title')"
        :subtitle="__('ui.events.recategorize_modal_subtitle')"
        size="lg"
    >
        @if ($recategorization !== null)
            @php($summary = $recategorization['summary'])
            @php($changingRows = collect($recategorization['rows'])->filter(fn (array $row): bool => $row['changes']))
            @php($unmatchedRows = collect($recategorization['rows'])->filter(fn (array $row): bool => $row['target'] === null))
            <div class="flex flex-col gap-4" data-field="recategorize-preview">
                {{-- Resumen: total activas, cuántas cambian y cuántas sin match. --}}
                <div class="flex flex-wrap items-center gap-2" data-field="recategorize-summary">
                    <span class="chip">{{ trans_choice('ui.events.recategorize_summary_total', $summary['total'], ['count' => $summary['total']]) }}</span>
                    <x-ui.badge variant="info" icon="refresh-cw">
                        {{ trans_choice('ui.events.recategorize_summary_changing', $summary['changing'], ['count' => $summary['changing']]) }}
                    </x-ui.badge>
                    @if ($summary['unmatched'] > 0)
                        <x-ui.badge variant="warning" icon="triangle-alert">
                            {{ trans_choice('ui.events.recategorize_summary_unmatched', $summary['unmatched'], ['count' => $summary['unmatched']]) }}
                        </x-ui.badge>
                    @endif
                </div>

                @if ($summary['changing'] === 0)
                    <x-ui.empty-state
                        icon="check-circle-2"
                        :title="__('ui.events.recategorize_none_title')"
                        :text="__('ui.events.recategorize_none_text')"
                    />
                @else
                    <div class="max-h-80 overflow-y-auto">
                        <x-ui.table :headers="[
                            ['label' => __('ui.events.header_bib'), 'align' => 'right', 'class' => 'mono'],
                            ['label' => __('ui.events.header_athlete')],
                            ['label' => __('ui.events.recategorize_header_current')],
                            ['label' => __('ui.events.recategorize_header_target')],
                        ]" :hover="false">
                            @foreach ($changingRows as $row)
                                <tr wire:key="recategorize-{{ $row['ulid'] }}">
                                    <td class="td-right mono">{{ $row['bib'] }}</td>
                                    <td class="font-medium text-strong">{{ $row['athlete'] ?? '—' }}</td>
                                    <td>{{ $row['current'] ?? '—' }}</td>
                                    <td>
                                        <span class="inline-flex flex-wrap items-center gap-2">
                                            <span class="font-medium">{{ $row['target'] }}</span>
                                            <x-ui.badge variant="warning">{{ __('ui.events.recategorize_badge_change') }}</x-ui.badge>
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                    </div>
                @endif

                @if ($unmatchedRows->isNotEmpty())
                    <x-ui.alert type="warning" :title="__('ui.events.recategorize_unmatched_title')">
                        <p>{{ __('ui.events.recategorize_unmatched_text') }}</p>
                        <ul class="mt-2 flex flex-col gap-1 text-sm">
                            @foreach ($unmatchedRows as $row)
                                <li wire:key="recategorize-unmatched-{{ $row['ulid'] }}" class="flex flex-wrap items-center gap-2">
                                    <span class="mono">#{{ $row['bib'] }}</span>
                                    <span class="font-medium">{{ $row['athlete'] ?? '—' }}</span>
                                    <span class="text-muted">· {{ $row['current'] ?? '—' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </x-ui.alert>
                @endif
            </div>

            <x-slot:footer>
                <x-ui.button variant="ghost" icon="x" wire:click="closeRecategorization">{{ __('ui.events.cancel') }}</x-ui.button>
                @if ($summary['changing'] > 0)
                    <x-ui.button
                        variant="primary"
                        icon="check"
                        x-data
                        wire:loading.attr="disabled"
                        wire:target="applyRecategorization"
                        @click="tcConfirm({
                            title: @js(__('ui.events.recategorize_confirm_title')),
                            message: @js(trans_choice('ui.events.recategorize_confirm', $summary['changing'], ['count' => $summary['changing']])),
                        }).then((ok) => ok && $wire.applyRecategorization())"
                    >
                        <span wire:loading.remove wire:target="applyRecategorization">{{ __('ui.events.recategorize_apply') }}</span>
                        <span wire:loading wire:target="applyRecategorization" class="spinner" aria-hidden="true"></span>
                    </x-ui.button>
                @endif
            </x-slot:footer>
        @endif
    </x-ui.modal>

    {{-- Exportación de inscritos (ISSUE-079/RF-67, TQ-049): formulario GET
         puro, sin estado Livewire — los filtros vigentes viajan ocultos, el
         navegador recibe la descarga y la página no se recarga. La PII solo
         se ofrece (y el servidor solo la autoriza) con directory.write. --}}
    <x-ui.modal
        show="exportModal"
        :title="__('ui.events.export_modal_title')"
        :subtitle="__('ui.events.export_modal_subtitle')"
    >
        <form id="export-form" method="GET" action="{{ route('events.entries.export', $eventUlid) }}" class="flex flex-col gap-4" data-field="export-form">
            <input type="hidden" name="q" value="{{ $q }}">
            <input type="hidden" name="race" value="{{ $race }}">
            <input type="hidden" name="category" value="{{ $category }}">
            <input type="hidden" name="status" value="{{ $status }}">

            <fieldset class="flex flex-col gap-2">
                <legend class="text-sm font-medium text-strong">{{ __('ui.events.export_format') }}</legend>
                <label class="flex items-center gap-2">
                    <input type="radio" name="format" value="csv" checked>
                    <span>{{ __('ui.events.export_format_csv') }}</span>
                </label>
                <label class="flex items-center gap-2">
                    <input type="radio" name="format" value="xlsx">
                    <span>{{ __('ui.events.export_format_xlsx') }}</span>
                </label>
            </fieldset>

            <fieldset class="flex flex-col gap-2">
                <legend class="text-sm font-medium text-strong">{{ __('ui.events.export_columns') }}</legend>
                <div class="grid grid-cols-2 gap-2">
                    @foreach (['bib', 'athlete', 'category', 'race', 'status', 'checked_in'] as $column)
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="columns[]" value="{{ $column }}" checked>
                            <span>{{ __('ui.events.export_col_'.$column) }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>

            @can('directory.write')
                <fieldset class="flex flex-col gap-2">
                    <legend class="text-sm font-medium text-strong">{{ __('ui.events.export_col_document') }} · {{ __('ui.events.export_col_birthdate') }}</legend>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (['document', 'birthdate'] as $column)
                            <label class="flex items-center gap-2">
                                <input type="checkbox" name="columns[]" value="{{ $column }}">
                                <span>{{ __('ui.events.export_col_'.$column) }}</span>
                            </label>
                        @endforeach
                    </div>
                    <p class="text-sm text-muted">{{ __('ui.events.export_pii_hint') }}</p>
                </fieldset>
            @endcan
        </form>

        <x-slot:footer>
            <x-ui.button variant="ghost" icon="x" @click="exportModal = false">{{ __('ui.events.cancel') }}</x-ui.button>
            <x-ui.button variant="primary" icon="download" type="submit" form="export-form">
                {{ __('ui.events.export_submit') }}
            </x-ui.button>
        </x-slot:footer>
    </x-ui.modal>
</div>
