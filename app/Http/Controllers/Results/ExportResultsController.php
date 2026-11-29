<?php

declare(strict_types=1);

namespace App\Http\Controllers\Results;

use App\Actions\Events\FindEvent;
use App\Actions\Results\ExportResults;
use App\Http\Controllers\Controller;
use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Descarga de la exportación de la clasificación (ISSUE-079/RF-67, TQ-050):
 * enlaces directos desde el ranking del panel con el formato y los filtros
 * de carrera/categoría vigentes en el query string (sin JS, como la planilla
 * PDF y la exportación de inscritos). Columnas público-seguras fijas — sin
 * PII en ninguna variante — y registro en `exports` (RNF-16).
 *
 * Autorización: sesión + results.view en la ruta.
 */
final class ExportResultsController extends Controller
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
            'race' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
        ]);

        $built = app(ExportResults::class)(
            $model,
            $account,
            (string) $validated['format'],
            (string) $request->ip(),
            [
                'race' => (string) ($validated['race'] ?? ''),
                'category' => (string) ($validated['category'] ?? ''),
            ],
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
}
