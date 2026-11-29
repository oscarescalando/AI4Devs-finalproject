<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Contexto técnico de la petición para los logs estructurados (ISSUE-099,
 * TQ-052): lo fija el middleware BindLogContext al entrar la request y el
 * RequestContextProcessor lo inyecta en cada línea. SOLO identificadores
 * técnicos (request_id, método, ruta, ULID de evento, id interno de cuenta):
 * sin PII jamás — ni documento, ni correo, ni nombre (regla del proyecto).
 */
final class LogContext
{
    /** @var array<string, mixed> */
    private array $fields = [];

    /**
     * Añade campos al contexto (los repetidos se sobreescriben).
     *
     * @param  array<string, mixed>  $fields
     */
    public function merge(array $fields): void
    {
        $this->fields = array_merge($this->fields, $fields);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->fields;
    }
}
