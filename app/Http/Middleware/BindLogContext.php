<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Account;
use App\Support\LogContext;
use Closure;
use Illuminate\Http\Request;
use Stringable;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fija el contexto técnico de la petición para los logs JSON (ISSUE-099,
 * TQ-052): id corto de request, método y ruta; el ULID del evento cuando la
 * ruta es por evento (llega como cadena de 26 o ya enlazado como modelo) y
 * el id INTERNO de la cuenta autenticada — nunca correo ni documento
 * (regla de PII del proyecto). La estación también pasa por aquí (grupo api):
 * su contexto identifica la request sin token en el log.
 */
final class BindLogContext
{
    public function __construct(private readonly LogContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->merge([
            'request_id' => substr((string) str()->uuid(), 0, 8),
            'method' => $request->getMethod(),
            'path' => '/'.ltrim($request->getPathInfo(), '/'),
        ]);

        $event = $request->route('event');

        if (is_string($event) && preg_match('/^[0-9A-Za-z]{26}$/', $event) === 1) {
            $this->context->merge(['event_ulid' => $event]);
        } elseif ($event instanceof Stringable || (is_object($event) && isset($event->ulid))) {
            $this->context->merge(['event_ulid' => (string) $event->ulid]);
        }

        $account = $request->user();

        if ($account instanceof Account) {
            $this->context->merge(['account_id' => $account->id]);
        }

        return $next($request);
    }
}
