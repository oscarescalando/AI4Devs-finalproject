<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Account;
use App\Models\Event;
use App\Models\Person;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Cuentas sintéticas de estación de meta (ISSUE-147 / TQ-044).
 *
 * Una «estación» es una persona + cuenta sintéticas SIN ningún rol (INV-13:
 * sin datos reales) que existe únicamente para portar un token Sanctum con
 * la ability device:marks — el único permiso que necesita el lote de marcas
 * (ADR-012). Compartida por station:token (emparejamiento manual de /station)
 * y ensayo:m3 (estaciones del harness), para que ambos emitan exactamente
 * la misma clase de credencial.
 */
final class StationAccounts
{
    /**
     * Crea la persona/cuenta de la estación y emite su token de dispositivo.
     *
     * La cuenta nace inactiva y con contraseña aleatoria jamás impresa: no
     * entra al panel (RF-68 rechaza cuentas inactivas); el token es su único
     * propósito. active=false no afecta a Sanctum, que autentica por token.
     *
     * @return array{account: Account, token: string}
     */
    public static function provision(Event $event, string $tokenName): array
    {
        // Email y documento únicos por construcción: prefijo con el ULID del
        // evento más aleatoriedad, porque un evento puede abrir varias
        // estaciones de meta a la vez.
        $shortUlid = substr($event->ulid, 0, 8);
        $suffix = strtolower(Str::random(6));

        $person = Person::query()->create([
            'document' => "STATION-{$shortUlid}-{$suffix}",
            'first_name' => 'Estación',
            'last_name' => Str::title($event->slug),
            'birthdate' => '2000-01-01',
            'gender' => 'X',
        ]);

        $account = Account::query()->create([
            'person_id' => $person->id,
            'email' => "station-{$shortUlid}-{$suffix}@stations.tdchronos.test",
            'password' => Hash::make(Str::random(48)),
            'active' => false,
        ]);

        return [
            'account' => $account,
            'token' => (string) $account->createToken($tokenName, ['device:marks'])->plainTextToken,
        ];
    }
}
