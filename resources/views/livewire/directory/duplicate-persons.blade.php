<?php

/*
| RF-24 (TQ-056) — Duplicados del directorio: pares candidatos con el
| documento ENMASCARADO (RNF-13) y la fusión detrás de tcConfirm (la señal
| por nombre puede ser un homónimo). Solo componentes del kit x-ui.*.
*/

?>

<div class="flex flex-col gap-4">
    <x-ui.page-header :title="__('ui.directory.dup_title')" :subtitle="__('ui.directory.dup_subtitle')" />

    @if (count($pairs) === 0)
        <x-ui.card padding="none">
            <x-ui.empty-state
                icon="check-circle-2"
                :title="__('ui.directory.dup_none_title')"
                :text="__('ui.directory.dup_none_text')"
            />
        </x-ui.card>
    @else
        <div class="grid grid-cols-1 gap-4" data-field="dup-pairs">
            @foreach ($pairs as $index => $pair)
                @php($reasonLabel = $pair['reason'] === 'document'
                    ? __('ui.directory.dup_reason_document')
                    : __('ui.directory.dup_reason_name'))
                <x-ui.card padding="none" wire:key="dup-{{ $pair['canonical']['ulid'] }}-{{ $pair['duplicate']['ulid'] }}">
                    <div class="p-4 flex flex-col gap-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <x-ui.badge :variant="$pair['reason'] === 'document' ? 'danger' : 'warning'" icon="copy">
                                {{ $reasonLabel }}
                            </x-ui.badge>
                            <span class="text-sm text-muted">{{ trans_choice('ui.directory.dup_entries', $pair['duplicate']['entries']) }}</span>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            {{-- Canónica: la que conserva la fila y el historial. --}}
                            <div class="rounded-lg border border-default p-3 flex flex-col gap-1">
                                <span class="text-xs font-medium uppercase tracking-wide text-muted">{{ __('ui.directory.dup_keeps') }}</span>
                                <span class="font-medium text-strong">{{ $pair['canonical']['name'] }}</span>
                                <span class="mono text-sm">{{ $pair['canonical']['document'] }}</span>
                                <span class="text-sm text-muted">{{ trans_choice('ui.directory.dup_entries', $pair['canonical']['entries']) }}</span>
                            </div>

                            {{-- Duplicada: desaparece; sus inscripciones pasan a la canónica. --}}
                            <div class="rounded-lg border border-dashed p-3 flex flex-col gap-1">
                                <span class="text-xs font-medium uppercase tracking-wide text-muted">{{ __('ui.directory.dup_merges') }}</span>
                                <span class="font-medium">{{ $pair['duplicate']['name'] }}</span>
                                <span class="mono text-sm">{{ $pair['duplicate']['document'] }}</span>
                                @if ($pair['duplicate']['has_account'])
                                    <x-ui.badge variant="warning" icon="triangle-alert">{{ __('ui.directory.dup_has_account') }}</x-ui.badge>
                                @endif
                            </div>
                        </div>

                        @if ($canWrite)
                            <div class="flex justify-end">
                                <x-ui.button
                                    variant="danger"
                                    icon="git-merge"
                                    x-data
                                    @click="tcConfirm({
                                        title: @js(__('ui.directory.dup_confirm_title')),
                                        message: @js(__('ui.directory.dup_confirm', [
                                            'duplicate' => $pair['duplicate']['name'],
                                            'canonical' => $pair['canonical']['name'],
                                        ])),
                                    }).then((ok) => ok && $wire.merge('{{ $pair['canonical']['ulid'] }}', '{{ $pair['duplicate']['ulid'] }}'))"
                                >
                                    {{ __('ui.directory.dup_merge') }}
                                </x-ui.button>
                            </div>
                        @endif
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    @endif
</div>
