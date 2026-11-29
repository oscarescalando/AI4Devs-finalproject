<?php

declare(strict_types=1);

namespace App\Support;

use Monolog\LogRecord;

/**
 * Procesador Monolog de los canales JSON (ISSUE-099, TQ-052): inyecta el
 * LogContext de la petición en el `extra` de cada registro — así toda línea
 * del log lleva request_id/método/ruta/evento/cuenta sin que cada llamada a
 * Log:: tenga que repetirlos.
 */
final readonly class RequestContextProcessor
{
    public function __construct(private readonly LogContext $context) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(extra: array_merge($record->extra, $this->context->all()));
    }
}
