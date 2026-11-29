<?php

/*
| ISSUE-166 (TQ-046) — Importación de inscripciones: solo componentes del
| kit x-ui.* y clases del sistema; sin CSS/JS ad-hoc. PII (INV-06/RNF-13):
| el documento sale ENMASCARADO en la previsualización y el archivo se
| borra del servidor al terminar o descartar. Estados visibles siempre:
| carga dirigida por paso, errores bajo el campo, toasts y aviso cuando la
| importación se aborta (spec/09-ui-estilo.md §6).
*/

?>

<div class="flex flex-col gap-4">
    <x-ui.page-header :title="__('ui.events.import_title')" :subtitle="$eventName">
        <x-slot:actions>
            <x-ui.button
                variant="outline"
                icon="clipboard-list"
                :href="route('events.entries', $eventUlid)"
            >
                {{ __('ui.events.import_back') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @php($steps = ['upload', 'mapping', 'preview', 'done'])
    @php($current = (int) array_search($step, $steps, true))
    <div class="flex flex-wrap items-center gap-2" aria-label="{{ __('ui.events.import_steps_aria') }}">
        @foreach ($steps as $index => $name)
            <x-ui.badge
                :variant="$index === $current ? 'primary' : ($index < $current ? 'success' : 'neutral')"
                :dot="$index === $current"
            >
                {{ ($index + 1).'. '.__('ui.events.import_step_'.$name) }}
            </x-ui.badge>
        @endforeach
    </div>

    {{--====================================================================
    | Paso 1 · Carga del archivo
    ====================================================================--}}

    @if ($step === 'upload')
        <x-ui.card :title="__('ui.events.import_upload_title')" :subtitle="__('ui.events.import_upload_text')">
            <form wire:submit="upload" class="flex flex-col gap-4">
                <x-ui.form-group
                    :label="__('ui.events.import_file_label')"
                    for="import-file"
                    :help="__('ui.events.import_file_help', [
                        'mb' => max(1, (int) config('tc-ui.imports.max_kb', 2048)) / 1024,
                        'rows' => (int) config('tc-ui.imports.max_rows', 5000),
                    ])"
                    :error="$errors->first('file')"
                >
                    <input
                        id="import-file"
                        type="file"
                        class="form-control"
                        accept=".csv,.txt,.xlsx"
                        wire:model="file"
                    >
                </x-ui.form-group>

                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button
                        variant="primary"
                        icon="upload"
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="upload"
                    >
                        {{ __('ui.events.import_upload_btn') }}
                    </x-ui.button>
                    <div wire:loading.flex.delay wire:target="upload" class="items-center gap-2 text-sm text-muted">
                        <x-ui.icon name="loader-circle" />
                        {{ __('ui.events.import_reading') }}
                    </div>
                </div>
            </form>

            <p class="text-sm text-muted">{{ __('ui.events.import_privacy_note') }}</p>
        </x-ui.card>
    @endif

    {{--====================================================================
    | Paso 2 · Mapeo de columnas y destino
    ====================================================================--}}

    @if ($step === 'mapping')
        <x-ui.card :title="__('ui.events.import_mapping_title')" :subtitle="__('ui.events.import_mapping_text')">
            @if ($errors->has('mapping'))
                <x-ui.alert type="danger">{{ $errors->first('mapping') }}</x-ui.alert>
            @endif

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                @foreach ($fields as $field)
                    <x-ui.form-group
                        :label="__('ui.events.import_field_'.$field)"
                        :required="$field === 'document'"
                    >
                        <select class="form-control" wire:model="mapping.{{ $field }}">
                            <option value="">{{ __('ui.events.import_column_none') }}</option>
                            @foreach ($headers as $index => $header)
                                <option value="{{ $index }}">
                                    {{ $header !== '' ? $header : __('ui.events.import_column_unnamed') }} ({{ $index + 1 }})
                                </option>
                            @endforeach
                        </select>
                    </x-ui.form-group>
                @endforeach
            </div>

            @if ($mapping['team'] !== null)
                <x-ui.alert type="info">{{ __('ui.events.import_team_ignored') }}</x-ui.alert>
            @endif

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-ui.form-group
                    :label="__('ui.events.import_race')"
                    for="import-race"
                    :required="true"
                    :error="$errors->first('race')"
                >
                    <select id="import-race" class="form-control" wire:model.live="race">
                        <option value="">{{ __('ui.events.entry_race_placeholder') }}</option>
                        @foreach ($races as $raceOption)
                            <option value="{{ $raceOption['ulid'] }}">{{ $raceOption['name'] }}</option>
                        @endforeach
                    </select>
                </x-ui.form-group>

                @php($raceWaves = collect($races)->firstWhere('ulid', $race)['waves'] ?? [])
                <x-ui.form-group
                    :label="__('ui.events.import_wave')"
                    for="import-wave"
                    :required="true"
                    :error="$errors->first('wave')"
                >
                    <select id="import-wave" class="form-control" wire:model="wave">
                        <option value="">{{ __('ui.events.entry_wave_placeholder') }}</option>
                        @foreach ($raceWaves as $waveOption)
                            <option value="{{ $waveOption['ulid'] }}">{{ $waveOption['name'] }}</option>
                        @endforeach
                    </select>
                </x-ui.form-group>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <x-ui.button
                    variant="primary"
                    icon="table"
                    wire:click="analyze"
                    wire:loading.attr="disabled"
                    wire:target="analyze"
                >
                    {{ __('ui.events.import_analyze_btn') }}
                </x-ui.button>
                <x-ui.button variant="ghost" icon="trash-2" wire:click="discard">
                    {{ __('ui.events.import_discard_btn') }}
                </x-ui.button>
                <div wire:loading.flex.delay wire:target="analyze" class="items-center gap-2 text-sm text-muted">
                    <x-ui.icon name="loader-circle" />
                    {{ __('ui.events.import_reading') }}
                </div>
            </div>
        </x-ui.card>
    @endif

    {{--====================================================================
    | Paso 3 · Previsualización fiel (veredicto por fila, SIN ejecutar)
    ====================================================================--}}

    @if ($step === 'preview')
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <x-ui.kpi label="{{ __('ui.events.import_count_new') }}" :value="$counts['new']" icon="user-plus" />
            <x-ui.kpi label="{{ __('ui.events.import_count_existing') }}" :value="$counts['existing']" icon="users" />
            <x-ui.kpi label="{{ __('ui.events.import_count_duplicate') }}" :value="$counts['duplicate']" icon="copy" />
            <x-ui.kpi label="{{ __('ui.events.import_count_error') }}" :value="$counts['error']" icon="x-circle" />
        </div>

        <x-ui.card :title="__('ui.events.import_preview_title')" :subtitle="__('ui.events.import_preview_text', ['total' => $total])" padding="none">
            <x-ui.table :headers="[
                ['label' => __('ui.events.import_header_row')],
                ['label' => __('ui.events.import_header_athlete')],
                ['label' => __('ui.events.import_header_document')],
                ['label' => __('ui.events.import_header_gender')],
                ['label' => __('ui.events.import_header_age'), 'align' => 'right'],
                ['label' => __('ui.events.import_header_category')],
                ['label' => __('ui.events.import_header_bib'), 'align' => 'right', 'class' => 'mono'],
                ['label' => __('ui.events.import_header_verdict')],
            ]">
                @foreach ($paginator->items() as $row)
                    <tr wire:key="import-row-{{ $row['n'] }}">
                        <td class="mono">{{ $row['n'] }}</td>
                        <td class="font-medium text-strong">{{ $row['name'] !== '' ? $row['name'] : '—' }}</td>
                        <td class="mono">{{ $row['document'] }}</td>
                        <td>{{ $row['gender'] !== '' ? $row['gender'] : '—' }}</td>
                        <td class="td-right mono">{{ $row['age'] !== null ? $row['age'] : '—' }}</td>
                        <td>{{ $row['category'] ?? '—' }}</td>
                        <td class="td-right mono">
                            @if ($row['bib'] !== null)
                                {{ $row['bib'] }}
                                @if ($row['bib_auto'])
                                    <span class="chip">{{ __('ui.events.import_bib_auto') }}</span>
                                @endif
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            <span class="flex flex-col gap-1">
                                <x-ui.badge :variant="$verdictVariants[$row['verdict']]">
                                    {{ __('ui.events.import_verdict_'.$row['verdict']) }}
                                </x-ui.badge>
                                @if ($row['reason'] !== null && $row['reason'] !== '')
                                    <span class="text-xs text-muted">{{ $row['reason'] }}</span>
                                @endif
                            </span>
                        </td>
                    </tr>
                @endforeach

                <x-slot:footer>
                    {{ $paginator->links('components.ui.pagination') }}
                </x-slot:footer>
            </x-ui.table>
        </x-ui.card>

        <x-ui.card padding="none">
            <div class="card-body flex flex-wrap items-center gap-2">
                <x-ui.button
                    variant="primary"
                    icon="play"
                    wire:click="run"
                    wire:loading.attr="disabled"
                    wire:target="run"
                    :disabled="$counts['valid'] === 0"
                >
                    {{ __('ui.events.import_run_btn', ['count' => $counts['valid']]) }}
                </x-ui.button>
                <x-ui.button variant="ghost" icon="trash-2" wire:click="discard" wire:loading.attr="disabled" wire:target="run">
                    {{ __('ui.events.import_discard_btn') }}
                </x-ui.button>
                <div wire:loading.flex.delay wire:target="run" class="items-center gap-2 text-sm text-muted">
                    <x-ui.icon name="loader-circle" />
                    {{ __('ui.events.import_running', ['count' => $counts['valid']]) }}
                </div>
                @if ($counts['valid'] === 0)
                    <p class="text-sm text-muted">{{ __('ui.events.import_none_valid') }}</p>
                @endif
            </div>
        </x-ui.card>
    @endif

    {{--====================================================================
    | Paso 4 · Informe final
    ====================================================================--}}

    @if ($step === 'done')
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <x-ui.kpi label="{{ __('ui.events.import_report_ok') }}" :value="$ok" icon="check-circle-2" />
            <x-ui.kpi label="{{ __('ui.events.import_report_failed') }}" :value="$failed" icon="x-circle" />
        </div>

        @if ($aborted)
            <x-ui.alert type="danger" :title="__('ui.events.import_err_aborted_title')">
                {{ $abortMessage !== '' ? $abortMessage : __('ui.events.import_err_aborted') }}
            </x-ui.alert>
        @endif

        @if ($failed > 0)
            <x-ui.card :title="__('ui.events.import_report_errors_title')" :subtitle="__('ui.events.import_report_errors_text')" padding="none">
                <x-ui.table :headers="[
                    ['label' => __('ui.events.import_header_row')],
                    ['label' => __('ui.events.import_report_message')],
                ]">
                    @foreach ($report as $result)
                        @if (! $result['ok'])
                            <tr wire:key="import-failed-{{ $result['n'] }}">
                                <td class="mono">{{ $result['n'] }}</td>
                                <td>{{ $result['message'] ?? '—' }}</td>
                            </tr>
                        @endif
                    @endforeach
                </x-ui.table>
            </x-ui.card>
        @endif

        <div class="flex flex-wrap items-center gap-2">
            <x-ui.button variant="primary" icon="upload" wire:click="startOver">
                {{ __('ui.events.import_again_btn') }}
            </x-ui.button>
            <x-ui.button variant="outline" icon="clipboard-list" :href="route('events.entries', $eventUlid)">
                {{ __('ui.events.import_back') }}
            </x-ui.button>
        </div>
    @endif
</div>
