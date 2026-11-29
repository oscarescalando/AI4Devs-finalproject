<?php

declare(strict_types=1);

namespace App\Actions\Ops;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Health checks de la infraestructura del día de carrera (RNF-24, TQ-053):
 * BD (la suite corre contra MySQL real), Redis (colas/broadcast) y Reverb
 * (websocket, TCP al host/puerto del servidor). Cada comprobación es
 * best-effort: un servicio caído es `false`, nunca una excepción — el panel
 * lo pinta, no lo tumba.
 */
final readonly class GetSystemHealth
{
    /** @return array{database: bool, redis: bool, reverb: bool} */
    public function __invoke(): array
    {
        return [
            'database' => $this->database(),
            'redis' => $this->redis(),
            'reverb' => self::tcp(
                (string) (config('reverb.servers.reverb.hostname') ?: '127.0.0.1'),
                (int) config('reverb.servers.reverb.port', 8080),
            ),
        ];
    }

    private function database(): bool
    {
        try {
            DB::select('SELECT 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function redis(): bool
    {
        try {
            Redis::connection()->ping();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** ¿El host:puerto acepta conexiones TCP? (best-effort, 0,5 s). */
    public static function tcp(string $host, int $port): bool
    {
        $socket = @fsockopen($host, $port, $errorCode, $errorMessage, 0.5);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
