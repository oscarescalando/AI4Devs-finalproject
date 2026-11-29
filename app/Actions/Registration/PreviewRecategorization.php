<?php

declare(strict_types=1);

namespace App\Actions\Registration;

use App\Models\Category;
use App\Models\Event;
use App\Support\CategoryMatch;
use Illuminate\Support\Collection;

/**
 * ISSUE-164 fase 2 (TQ-038, hereda ISSUE-131) — Previsualización de la
 * recategorización en bloque: recalcula con la regla VIGENTE
 * (CategoryMatch: edad al día del evento + género sobre las categorías
 * del evento) la categoría de cada inscripción ACTIVA del evento y
 * devuelve el ANTES/DESPUÉS por fila SIN mutar nada — la operación jamás
 * es silenciosa: lo que ve el operador en el modal es exactamente lo que
 * ApplyRecategorization tocará (misma fuente, igual que
 * PreviewEntryCategory/CreateEntry en el alta).
 *
 * Fila: {ulid, dorsal, atleta público (menores con iniciales, INV-06),
 * categoría actual, categoría nueva o null}. Con target null la regla
 * vigente YA no cubre a la persona (los rangos cambiaron): es la fila
 * «sin categoría» que NO se toca y se lista como advertencia — las
 * inscripciones canceladas y las de equipo quedan fuera: la primera no
 * compite y la segunda no se deriva por edad/género de persona.
 */
final readonly class PreviewRecategorization
{
    /**
     * @return array{
     *     rows: list<array{ulid: string, bib: int, athlete: string|null, current: string|null, target: string|null, target_id: int|null, changes: bool}>,
     *     summary: array{total: int, changing: int, unmatched: int}
     * } target_id viaja para que ApplyRecategorization agrupe los UPDATE
     *   sin recalcular la regla (el id entero no sale del backend, ADR-015)
     */
    public function __invoke(string $eventUlid): array
    {
        $event = Event::query()->where('ulid', $eventUlid)->firstOrFail();

        $categories = $this->categories($event);

        $entries = $event->entries()
            ->where('status', 'registered')
            ->whereNotNull('person_id')
            ->with(['person', 'category'])
            ->orderBy('bib')
            ->get();

        $rows = [];
        $changing = 0;
        $unmatched = 0;

        foreach ($entries as $entry) {
            $person = $entry->person;

            if ($person === null) {
                continue; // defensivo: el filtro pide person_id NOT NULL (FK)
            }

            $age = (int) $person->birthdate->diff($event->date)->y;
            $target = CategoryMatch::find($categories, $person->gender, $age);

            if ($target === null) {
                $unmatched++;

                $rows[] = [
                    'ulid' => $entry->ulid,
                    'bib' => $entry->bib,
                    'athlete' => $person->publicName(),
                    // category_id es NOT NULL con FK (esquema 000003): la
                    // categoría actual siempre resuelve.
                    'current' => $entry->category->name,
                    'target' => null,
                    'target_id' => null,
                    'changes' => false,
                ];

                continue;
            }

            $changes = $target->id !== $entry->category_id;

            if ($changes) {
                $changing++;
            }

            $rows[] = [
                'ulid' => $entry->ulid,
                'bib' => $entry->bib,
                'athlete' => $person->publicName(),
                'current' => $entry->category->name,
                'target' => $target->name,
                'target_id' => $target->id,
                'changes' => $changes,
            ];
        }

        return [
            'rows' => $rows,
            'summary' => ['total' => count($rows), 'changing' => $changing, 'unmatched' => $unmatched],
        ];
    }

    /**
     * @return Collection<int, Category>
     */
    private function categories(Event $event): Collection
    {
        return $event->categories()->orderBy('min_age')->orderBy('id')->get();
    }
}
