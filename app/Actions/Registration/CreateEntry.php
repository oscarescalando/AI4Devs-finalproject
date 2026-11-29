<?php

declare(strict_types=1);

namespace App\Actions\Registration;

use App\Models\Category;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Person;
use App\Models\Race;
use App\Models\Team;
use App\Models\Wave;
use App\Support\CategoryMatch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Alta de inscripción individual o de equipo (ISSUE-164/TQ-039). El sujeto
 * llega por su ULID del directorio y es EXACTAMENTE UNO: person_ulid o
 * team_ulid, mutuamente excluyentes en validación — el CHECK persona XOR
 * equipo (INV-05) queda garantizado por construcción (el otro viaja null).
 *
 * Individual (ISSUE-162/TQ-030): no puede repetirse en el evento (UNIQUE
 * event+person, INV-04 — cubre también las canceladas, que se reactivan, no
 * se duplican) y la categoría NO se elige: se deriva en el servidor por edad
 * al día del evento + género (CategoryMatch); sin coincidencia no hay alta,
 * con error accionable.
 *
 * Equipo: el UNIQUE (event, person) NO aplica (person_id null), así que el
 * «una sola inscripción por evento» es guarda de negocio sobre team_id —
 * igual que la persona, cubre las canceladas (se reactivan). La categoría se
 * toma SOLO de las for_teams del evento: automática si hay exactamente una,
 * select obligatorio (category_ulid) si hay varias y error accionable si no
 * hay ninguna — un equipo no tiene edad/género que derivar.
 *
 * Común: la carrera debe ser del evento y la oleada, de esa carrera; el
 * dorsal es editable (1-99999, único en el evento, INV-03) y cuando no viene
 * se asigna MAX(bib)+1. Todo en UNA transacción — y si dos operadores
 * colisionan en la carrera fina, la base lo impide y el choque se traduce a
 * error de campo claro.
 */
final readonly class CreateEntry
{
    /**
     * @param  array<string, mixed>  $data  person_ulid|team_ulid (exclusivos), category_ulid (solo equipo, opcional), race_ulid, wave_ulid, bib (opcional)
     *
     * @throws ValidationException
     */
    public function __invoke(string $eventUlid, array $data): Entry
    {
        $event = Event::query()->where('ulid', $eventUlid)->firstOrFail();

        // El sujeto es EXACTAMENTE UNO: person_ulid o team_ulid. El «al menos
        // uno» vive en las MISMAS reglas del validador para que el formulario
        // vacío reporte person/carrera/oleada en una sola pasada; el «no
        // ambos» es guarda posterior (la UI de save() no puede enviarlos
        // juntos por modo).
        $validated = Validator::make($data, [
            'person_ulid' => ['nullable', 'string', 'required_without:team_ulid'],
            'team_ulid' => ['nullable', 'string'],
            'category_ulid' => ['nullable', 'string'],
            'race_ulid' => ['required', 'string'],
            'wave_ulid' => ['required', 'string'],
            'bib' => ['nullable', 'integer', 'min:1', 'max:99999'],
        ], [
            'person_ulid.required_without' => __('ui.events.entry_err_subject_none'),
        ])->validate();

        $personUlid = trim((string) ($validated['person_ulid'] ?? ''));
        $teamUlid = trim((string) ($validated['team_ulid'] ?? ''));

        if ($personUlid !== '' && $teamUlid !== '') {
            throw ValidationException::withMessages([
                'person_ulid' => __('ui.events.entry_err_subject_both'),
                'team_ulid' => __('ui.events.entry_err_subject_both'),
            ]);
        }

        [$race, $wave] = $this->raceAndWave($event, $validated);
        $bib = $this->bib($event, $race, $validated['bib'] ?? null);

        return $teamUlid !== ''
            ? $this->teamEntry($event, $teamUlid, trim((string) ($validated['category_ulid'] ?? '')), [$race, $wave], $bib)
            : $this->personEntry($event, $personUlid, [$race, $wave], $bib);
    }

    /**
     * Rama individual: categoría automática por edad al DÍA del evento +
     * género de la persona (CategoryMatch).
     *
     * @param  array{0: Race, 1: Wave}  $context
     */
    private function personEntry(Event $event, string $personUlid, array $context, int $bib): Entry
    {
        [$race, $wave] = $context;

        $person = Person::query()->where('ulid', $personUlid)->first();

        if ($person === null) {
            throw ValidationException::withMessages([
                'person_ulid' => __('ui.directory.persons.toast_missing'),
            ]);
        }

        if (Entry::query()->where('event_id', $event->id)->where('person_id', $person->id)->exists()) {
            throw ValidationException::withMessages([
                'person_ulid' => __('ui.events.entry_err_duplicate', ['name' => $person->publicName()]),
            ]);
        }

        $age = (int) $person->birthdate->diff($event->date)->y;
        $category = CategoryMatch::find($this->categories($event), $person->gender, $age);

        if ($category === null) {
            throw ValidationException::withMessages([
                'person_ulid' => __('ui.events.entry_err_no_category', ['age' => $age, 'gender' => $person->gender]),
            ]);
        }

        return $this->store(
            ['person_id' => $person->id, 'team_id' => null], // CHECK XOR: individual
            $event,
            $category,
            $race,
            $wave,
            $bib,
            'person_ulid',
            __('ui.events.entry_err_duplicate', ['name' => $person->publicName()]),
        );
    }

    /**
     * Rama equipo (TQ-039): categoría SOLO de las for_teams del evento —
     * auto con exactamente una, select obligatorio con varias, error
     * accionable con cero. El «no repetido en el evento» es guarda de
     * negocio: el UNIQUE (event, person) no aplica con person_id null.
     *
     * @param  array{0: Race, 1: Wave}  $context
     */
    private function teamEntry(Event $event, string $teamUlid, string $categoryUlid, array $context, int $bib): Entry
    {
        [$race, $wave] = $context;

        $team = Team::query()->where('ulid', $teamUlid)->first();

        if ($team === null) {
            throw ValidationException::withMessages([
                'team_ulid' => __('ui.events.entry_err_team_missing'),
            ]);
        }

        if (Entry::query()->where('event_id', $event->id)->where('team_id', $team->id)->exists()) {
            throw ValidationException::withMessages([
                'team_ulid' => __('ui.events.entry_err_team_duplicate', ['name' => $team->name]),
            ]);
        }

        $category = $this->teamCategory($event, $categoryUlid);

        return $this->store(
            ['person_id' => null, 'team_id' => $team->id], // CHECK XOR: equipo
            $event,
            $category,
            $race,
            $wave,
            $bib,
            'team_ulid',
            __('ui.events.entry_err_team_duplicate', ['name' => $team->name]),
        );
    }

    /**
     * Categoría del equipo entre las for_teams del evento: la elegida si
     * viene (debe ser una de ellas), automática si hay exactamente una y
     * error accionable si el evento no tiene ninguna.
     */
    private function teamCategory(Event $event, string $categoryUlid): Category
    {
        /** @var Collection<int, Category> $forTeams */
        $forTeams = $event->categories()
            ->where('for_teams', true)
            ->orderBy('min_age')
            ->orderBy('id')
            ->get();

        if ($forTeams->isEmpty()) {
            throw ValidationException::withMessages([
                'team_ulid' => __('ui.events.entry_err_no_team_category'),
            ]);
        }

        if ($categoryUlid !== '') {
            $chosen = $forTeams->firstWhere('ulid', $categoryUlid);

            if ($chosen === null) {
                throw ValidationException::withMessages([
                    'category_ulid' => __('ui.events.entry_err_team_category_foreign'),
                ]);
            }

            return $chosen;
        }

        if ($forTeams->count() > 1) {
            throw ValidationException::withMessages([
                'category_ulid' => __('ui.events.entry_err_team_category_required'),
            ]);
        }

        return $forTeams->first(); // exactamente una: automática
    }

    /**
     * Carrera del evento y oleada de esa carrera, con su error de campo.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: Race, 1: Wave}
     */
    private function raceAndWave(Event $event, array $validated): array
    {
        $race = Race::query()
            ->where('ulid', (string) $validated['race_ulid'])
            ->where('event_id', $event->id)
            ->first();

        if ($race === null) {
            throw ValidationException::withMessages([
                'race_ulid' => __('ui.events.entry_err_race'),
            ]);
        }

        $wave = Wave::query()
            ->where('ulid', (string) $validated['wave_ulid'])
            ->where('race_id', $race->id)
            ->first();

        if ($wave === null) {
            throw ValidationException::withMessages([
                'wave_ulid' => __('ui.events.entry_err_wave'),
            ]);
        }

        return [$race, $wave];
    }

    /**
     * Dorsal: el pedido si viene libre; sin valor → siguiente libre — ahora
     * con el RANGO de la carrera (RF-29, TQ-055): NextEntryBib salta al
     * bloque cuando la carrera lo tiene y agotado lo rechaza.
     */
    private function bib(Event $event, Race $race, ?int $requested): int
    {
        if ($requested !== null && Entry::query()->where('event_id', $event->id)->where('bib', $requested)->exists()) {
            throw ValidationException::withMessages([
                'bib' => __('ui.events.entry_err_bib_taken', ['bib' => $requested]),
            ]);
        }

        return $requested ?? app(NextEntryBib::class)($event->ulid, $race->ulid);
    }

    /**
     * Persistencia única: transacción + traducción de la carrera fina entre
     * operadores (INV-03 dorsal; INV-04 persona o su par de negocio equipo)
     * al campo que la causó, con mensaje claro.
     *
     * @param  array{person_id: int|null, team_id: int|null}  $subject
     */
    private function store(array $subject, Event $event, Category $category, Race $race, Wave $wave, int $bib, string $subjectField, string $duplicateMessage): Entry
    {
        try {
            /** @var Entry $entry */
            $entry = DB::transaction(function () use ($subject, $event, $category, $race, $wave, $bib): Entry {
                return Entry::query()->create([
                    'event_id' => $event->id,
                    'category_id' => $category->id,
                    'race_id' => $race->id,
                    'wave_id' => $wave->id,
                    'person_id' => $subject['person_id'],
                    'team_id' => $subject['team_id'],
                    'bib' => $bib,
                ]);
            });

            return $entry;
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(
                str_contains($e->getMessage(), 'bib')
                    ? ['bib' => __('ui.events.entry_err_bib_taken', ['bib' => $bib])]
                    : [$subjectField => $duplicateMessage],
            );
        }
    }

    /**
     * @return Collection<int, Category>
     */
    private function categories(Event $event): Collection
    {
        return $event->categories()->orderBy('min_age')->orderBy('id')->get();
    }
}
