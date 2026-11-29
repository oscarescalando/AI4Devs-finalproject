<?php

declare(strict_types=1);

namespace App\Livewire\Directory;

use App\Actions\Directory\Person\FindDuplicateCandidates;
use App\Actions\Directory\Person\MergePersons;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Duplicados del directorio (RF-24/ISSUE-059, TQ-056): pantalla de LECTURA
 * con los pares candidatos (documento enmascarado, RNF-13) y la fusión como
 * acción explícita — CRUD con acciones = CLASE Livewire (convención del
 * proyecto). Ver exige directory.view (ruta); fusionar exige además la
 * habilidad directory.write (Gate admin/superadmin, ISSUE-109) y SIEMPRE la
 * confirmación del operador (tcConfirm): la señal por nombre puede ser un
 * homónimo. La fusión deja auditoría (person_merges, RNF-16).
 */
#[Layout('components.layouts.panel')]
#[Title('Duplicados')]
final class DuplicatePersons extends Component
{
    use AuthorizesRequests;

    /** @var list<array{canonical: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, duplicate: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, reason: string}> */
    public array $pairs = [];

    public function mount(): void
    {
        $this->load();
    }

    public function load(): void
    {
        $this->pairs = app(FindDuplicateCandidates::class)();
    }

    /** Fusiona la duplicada en la canónica (confirmada en pantalla). */
    public function merge(string $canonicalUlid, string $duplicateUlid): void
    {
        $this->authorize('directory.write');

        try {
            $merged = app(MergePersons::class)($canonicalUlid, $duplicateUlid);
        } catch (ValidationException $e) {
            $this->dispatch(
                'toast',
                type: 'error',
                title: __('ui.directory.merge_toast_failed'),
                message: (string) collect($e->errors())->flatten()->first(),
            );

            return;
        }

        $this->load();

        $this->dispatch('toast', type: 'success', message: __('ui.directory.dup_toast_merged', [
            'name' => $merged->publicName(),
        ]));
    }

    public function render(): View
    {
        return view('livewire.directory.duplicate-persons', [
            'canWrite' => auth()->user()?->can('directory.write') ?? false,
        ]);
    }
}
