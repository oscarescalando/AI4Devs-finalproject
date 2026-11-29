<?php

declare(strict_types=1);

namespace App\Actions\Results;

use App\Models\Account;
use App\Models\Event;
use App\Models\Export;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Exportación de la clasificación (ISSUE-079/RF-67, TQ-050 — la pieza que
 * TQ-015 dejó diferida): CSV/XLSX con TODAS las filas del tablero, salidas
 * de ListEventClassification::allRows — la MISMA fuente del ranking (INV-07:
 * cero cálculo aquí; posiciones y netos tal como los escribió el motor).
 *
 * Columnas público-seguras FIJAS (RNF-13): posición, dorsal, nombre público
 * (INV-06: menores con iniciales), club/organización, carrera, categoría,
 * posición de categoría, neto y diferencia con el líder. SIN PII en ninguna
 * variante — no hay nada que configurar.
 *
 * Registro en `exports` (RNF-16) con kind `results`: quién, evento, filtros,
 * formato, nº de filas e IP; el contenido jamás se guarda. La escritura es
 * streaming con openspout como en la exportación de inscritos (TQ-049) y el
 * archivo temporal lo borra la respuesta al terminar la descarga.
 */
final readonly class ExportResults
{
    /**
     * @param  array{race?: string, category?: string}  $filters
     * @return array{filename: string, path: string, rows: int}
     */
    public function __invoke(Event $event, Account $account, string $format, string $ip, array $filters = []): array
    {
        $rows = app(ListEventClassification::class)->allRows(
            $event,
            (string) ($filters['race'] ?? ''),
            (string) ($filters['category'] ?? ''),
        );

        $directory = storage_path('app/export');

        if (is_dir($directory) === false) {
            mkdir($directory, 0775, true);
        }

        $path = $directory.'/'.str()->uuid()->toString().'.'.$format;

        $writer = $format === 'xlsx' ? new XlsxWriter : new CsvWriter(new CsvOptions);
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($this->headerRow()));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($this->row($row)));
        }

        $writer->close();

        Export::query()->create([
            'event_id' => $event->id,
            'account_id' => $account->id,
            'kind' => 'results',
            'format' => $format,
            'columns' => $this->columns(),
            'filters' => $filters,
            'row_count' => count($rows),
            'ip' => $ip,
        ]);

        return [
            'filename' => 'resultados-'.$event->slug.'-'.now()->format('Ymd-His').'.'.$format,
            'path' => $path,
            'rows' => count($rows),
        ];
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['rank_general', 'bib', 'athlete', 'club', 'race', 'category', 'rank_category', 'net', 'diff'];
    }

    /** @return list<string> */
    private function headerRow(): array
    {
        return [
            (string) __('ui.events.export_col_rank'),
            (string) __('ui.events.export_col_bib'),
            (string) __('ui.events.export_col_athlete'),
            (string) __('ui.events.export_col_club'),
            (string) __('ui.events.export_col_race'),
            (string) __('ui.events.export_col_category'),
            (string) __('ui.events.export_col_rank_category'),
            (string) __('ui.events.export_col_net'),
            (string) __('ui.events.export_col_diff'),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function row(array $row): array
    {
        return [
            (string) $row['rank_general'],
            (string) $row['bib'],
            (string) $row['athlete'],
            (string) ($row['club'] ?? ''),
            (string) $row['race'],
            (string) $row['category'],
            (string) $row['rank_category'],
            (string) $row['net'],
            (string) ($row['diff'] ?? ''),
        ];
    }
}
