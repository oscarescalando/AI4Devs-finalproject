<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Event;
use App\Support\StationAccounts;
use Illuminate\Console\Command;

/**
 * ISSUE-147 (TQ-021, ADR-014) — Token de estación para el emparejamiento
 * manual de F1: valida el evento por su ULID público, crea una persona y
 * una cuenta sintéticas dedicadas (INV-13: sin datos reales) SIN ningún
 * rol, y emite un token Sanctum con la ability device:marks — el único
 * permiso que la estación necesita para el lote de marcas (ADR-012). El
 * token plano se imprime una sola vez: la pantalla /station lo pega para
 * emparejarse y validarlo contra GET /api/v1/time. La pantalla de QR
 * llega con ISSUE-149.
 */
final class StationToken extends Command
{
    protected $signature = 'station:token
        {eventUlid : ULID público (26 caracteres) del evento}';

    protected $description = 'Emite un token de estación (ability device:marks) para emparejar la pantalla /station';

    public function handle(): int
    {
        $ulid = strtolower(trim((string) $this->argument('eventUlid')));

        $event = Event::query()->where('ulid', $ulid)->first();

        if ($event === null) {
            $this->error("No existe ningún evento con ULID {$ulid}.");

            return self::FAILURE;
        }

        // Persona + cuenta sintéticas dedicadas y token device:marks: la
        // emisión vive en StationAccounts, compartida con ensayo:m3.
        $provisioned = StationAccounts::provision($event, 'estacion');

        $token = $provisioned['token'];

        $this->info("Evento: {$event->name} ({$event->ulid})");
        $this->info('Endpoint del lote: '.url("/api/v1/events/{$event->ulid}/timing-marks"));
        $this->newLine();
        $this->line("token: {$token}");
        $this->newLine();
        $this->warn('Guárdalo ahora: no vuelve a mostrarse. Pégalo en /station para emparejar la estación.');

        return self::SUCCESS;
    }
}
