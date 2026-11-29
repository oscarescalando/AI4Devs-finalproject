<?php

declare(strict_types=1);

namespace App\Actions\Directory\Person;

use App\Models\Person;
use App\Support\MaskDocument;
use Illuminate\Support\Collection;

/**
 * Candidatas a duplicado del directorio (RF-24/ISSUE-059, TQ-056): pares por
 * documento EXACTO o por nombre+nacimiento exactos. La canónica del par es
 * la persona con MÁS inscripciones (empate: la más antigua) — la que arrastra
 * el historial. El documento viaja ENMASCARADO (RNF-13): la pantalla es de
 * lectura del directorio, la PII fuerte no viaja completa.
 */
final readonly class FindDuplicateCandidates
{
    /**
     * Par candidato: canónica (conserva) y duplicada (se fusiona), con la
     * señal que las emparejó.
     *
     * @return list<array{canonical: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, duplicate: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, reason: string}>
     */
    public function __invoke(): array
    {
        /** @var array<string, array{canonical: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, duplicate: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, reason: string}> $pairs */
        $pairs = [];

        // Mismo documento (índice del esquema): la señal fuerte.
        $documents = Person::query()
            ->select('document')
            ->groupBy('document')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('document');

        foreach ($this->groups(Person::query()->whereIn('document', $documents)->get()) as $group) {
            $this->pair($group, 'document', $pairs);
        }

        // Mismo nombre + nacimiento: la señal suave (homónimos posibles: la
        // fusión SIEMPRE la confirma el operador con tcConfirm).
        $triples = Person::query()
            ->select('first_name', 'last_name', 'birthdate')
            ->groupBy('first_name', 'last_name', 'birthdate')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($triples as $triple) {
            $group = Person::query()
                ->where('first_name', $triple->first_name)
                ->where('last_name', $triple->last_name)
                ->where('birthdate', $triple->birthdate)
                ->get();
            $this->pair($group, 'name', $pairs);
        }

        return array_values($pairs);
    }

    /**
     * Grupos por documento (solo los de N > 1).
     *
     * @param  Collection<int, Person>  $persons
     * @return list<Collection<int, Person>>
     */
    private function groups(Collection $persons): array
    {
        $groups = [];

        foreach ($persons->groupBy('document') as $group) {
            if ($group->count() > 1) {
                $groups[] = $group->values();
            }
        }

        return $groups;
    }

    /**
     * Del grupo (N > 1) salen N-1 pares contra la canónica, deduplicados por
     * la pareja de ULIDs CONTRA EL MAPA ACUMULADO: un mismo par por documento
     * y por nombre cuenta UNA vez, con la razón fuerte.
     *
     * @param  Collection<int, Person>  $group
     * @param  array<string, array{canonical: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, duplicate: array{ulid: string, name: string, document: string, entries: int, has_account: bool}, reason: string}>  $pairs
     */
    private function pair(Collection $group, string $reason, array &$pairs): void
    {
        if ($group->count() < 2) {
            return;
        }

        $ordered = $group
            ->sortByDesc(fn (Person $person): int => $person->entries()->count())
            ->values();

        $canonical = $ordered->first();

        if ($canonical === null) {
            return;
        }

        foreach ($ordered->slice(1) as $duplicate) {
            $ids = [$canonical->ulid, $duplicate->ulid];
            sort($ids);
            $key = implode('|', $ids);

            if (array_key_exists($key, $pairs) && $reason === 'name') {
                continue; // ya reportado por documento (señal fuerte)
            }

            $pairs[$key] = [
                'canonical' => $this->summary($canonical),
                'duplicate' => $this->summary($duplicate),
                'reason' => $reason,
            ];
        }
    }

    /** @return array{ulid: string, name: string, document: string, entries: int, has_account: bool} */
    private function summary(Person $person): array
    {
        return [
            'ulid' => $person->ulid,
            'name' => $person->publicName(),
            'document' => MaskDocument::mask($person->document),
            'entries' => $person->entries()->count(),
            'has_account' => $person->account()->exists(),
        ];
    }
}
