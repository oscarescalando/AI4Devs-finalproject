<?php

declare(strict_types=1);

namespace App\Actions\Directory\Person;

use App\Models\Account;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonMerge;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fusión de una persona duplicada en su canónica (RF-24/ISSUE-059, TQ-056):
 * transaccional, con conflicto de inscripción rechazado ANTES de tocar nada
 * (ambas inscritas en el mismo evento romperían el UNIQUE (event_id,
 * person_id), INV-04) y auditoría en `person_merges` (RNF-16) con el
 * snapshot de la duplicada — la fila desaparece, la evidencia queda.
 *
 * Qué se mueve: inscripciones (results incluidos: cuelgan de la entry),
 * memberships de equipo (la fila redundante contra la canónica se descarta,
 * el UNIQUE (team_id, person_id) queda a salvo) y la auditoría. Qué muere
 * con la duplicada (cascade del esquema): su cuenta de acceso, sus tokens,
 * sus memberships restantes.
 */
final readonly class MergePersons
{
    public function __invoke(string $canonicalUlid, string $duplicateUlid): Person
    {
        $actor = auth()->user();
        assert($actor instanceof Account);

        if ($canonicalUlid === $duplicateUlid) {
            throw ValidationException::withMessages([
                'merge' => __('ui.directory.merge_err_same'),
            ]);
        }

        $canonical = Person::query()->where('ulid', $canonicalUlid)->firstOrFail();
        $duplicate = Person::query()->where('ulid', $duplicateUlid)->firstOrFail();

        // Conflicto: ambas inscritas en el MISMO evento (INV-04). Nada se
        // persiste — el mensaje nombra el evento para accionar al operador.
        $conflict = Event::query()
            ->whereHas('entries', fn ($query) => $query->where('person_id', $canonical->id))
            ->whereHas('entries', fn ($query) => $query->where('person_id', $duplicate->id))
            ->orderBy('id')
            ->first();

        if ($conflict !== null) {
            throw ValidationException::withMessages([
                'merge' => __('ui.directory.merge_err_conflict', ['event' => $conflict->name]),
            ]);
        }

        return DB::transaction(function () use ($canonical, $duplicate, $actor): Person {
            Entry::query()->where('person_id', $duplicate->id)->update(['person_id' => $canonical->id]);

            // Memberships: si la canónica ya está en el equipo, la fila de la
            // duplicada sobra (UNIQUE); el resto se reasigna.
            $canonicalTeams = DB::table('team_user')->where('person_id', $canonical->id)->pluck('team_id');

            DB::table('team_user')
                ->where('person_id', $duplicate->id)
                ->whereIn('team_id', $canonicalTeams)
                ->delete();

            DB::table('team_user')->where('person_id', $duplicate->id)->update(['person_id' => $canonical->id]);

            PersonMerge::query()->create([
                'canonical_person_id' => $canonical->id,
                'duplicate_document' => $duplicate->document,
                'duplicate_name' => trim($duplicate->first_name.' '.$duplicate->last_name),
                'merged_by' => $actor->id,
            ]);

            $duplicate->delete();

            return $canonical->fresh() ?? $canonical;
        });
    }
}
