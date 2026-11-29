<?php

declare(strict_types=1);

namespace App\Http\Controllers\Registration;

use App\Actions\Events\FindEvent;
use App\Actions\Registration\ExportEntries;
use App\Http\Controllers\Controller;
use App\Models\Account;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Descarga de la exportación de inscritos (ISSUE-079/RF-67, TQ-049): el
 * gestor enlaza aquí con un formulario GET que lleva los filtros vigentes en
 * el query string (misma convención «descarga directa sin JS» que la planilla
 * PDF, TQ-034). El controlador valida y orquesta la respuesta; el dominio
 * vive en la Action ExportEntries (fuente de filtros compartida con
 * ListEntries) y el archivo se borra al terminar la descarga.
 *
 * Autorización: sesión + entries.view en la ruta; las columnas PII exigen
 * además la habilidad directory.write (Gate admin/superadmin, ISSUE-109) —
 * pedirlas sin ella es un 422 de validación, nunca un silencio.
 */
final class ExportEntriesController extends Controller
{
    public function __invoke(Request $request, string $event): StreamedResponse
    {
        $model = app(FindEvent::class)($event);

        if ($model === null) {
            abort(404);
        }

        $account = $request->user();
        assert($account instanceof Account);

        $validated = $request->validate([
            'format' => ['required', 'string', Rule::in(['csv', 'xlsx'])],
            'columns' => ['required', 'array', 'min:1'],
            'columns.*' => ['string', Rule::in([...ExportEntries::BASIC_COLUMNS, ...ExportEntries::PII_COLUMNS]), $this->piiGate($account)],
            'q' => ['nullable', 'string', 'max:150'],
            'race' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
            'status' => ['nullable', 'string', Rule::in(['registered', 'cancelled'])],
        ]);

        $built = app(ExportEntries::class)(
            $model,
            $account,
            [
                'q' => (string) ($validated['q'] ?? ''),
                'race' => (string) ($validated['race'] ?? ''),
                'category' => (string) ($validated['category'] ?? ''),
                'status' => (string) ($validated['status'] ?? ''),
            ],
            array_values(array_map(static fn (mixed $column): string => (string) $column, (array) $validated['columns'])),
            (string) $validated['format'],
            (string) $request->ip(),
        );

        // Descarga en streaming: el archivo temporal viaja al cliente y se
        // borra al terminar de leerse (nada queda en storage/app/export).
        return response()->streamDownload(
            function () use ($built): void {
                readfile($built['path']);
                unlink($built['path']);
            },
            $built['filename'],
            [
                'Content-Type' => $validated['format'] === 'xlsx'
                    ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    : 'text/csv',
            ],
        );
    }

    /**
     * Columna PII sin la habilidad directory.write: rechazada en la
     * validación con mensaje propio (la UI ni la ofrece, el servidor decide).
     */
    private function piiGate(Account $account): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($account): void {
            if (is_string($value) && in_array($value, ExportEntries::PII_COLUMNS, true) && ! $account->can('directory.write')) {
                $fail(__('ui.events.export_err_pii'));
            }
        };
    }
}
