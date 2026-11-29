<?php

declare(strict_types=1);

namespace App\Actions\Registration;

use App\Models\Account;
use App\Models\Entry;
use App\Models\Event;
use App\Models\Export;
use Illuminate\Database\Eloquent\Collection;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Exportación de inscritos (ISSUE-079/RF-67, TQ-049): descarga CSV/XLSX con
 * los filtros vigentes del gestor — el conjunto sale de ListEntries::builder,
 * la MISMA fuente del listado (fuente única; lo que se ve es lo que se
 * exporta). Columnas elegibles en orden canónico; la PII (documento,
 * nacimiento) la autorizó el controlador con la habilidad directory.write y
 * aquí solo se materializa.
 *
 * Toda exportación se registra en `exports` (RNF-16): quién, evento, filtros,
 * columnas, nº de filas e IP — el contenido NUNCA se guarda.
 *
 * Escritura streaming con openspout (el paquete del importador): CSV con BOM
 * (Excel lo abre sin malentender UTF-8) y XLSX real, por lotes de 500 filas
 * con memoria acotada. El archivo vive en storage/app/export (fuera de git) y
 * la respuesta lo borra al terminar la descarga (deleteFileAfterSend).
 */
final readonly class ExportEntries
{
    /** Columnas básicas: disponibles para cualquiera con entries.view. */
    public const BASIC_COLUMNS = ['bib', 'athlete', 'category', 'race', 'status', 'checked_in'];

    /** Columnas PII (RNF-13): solo con la habilidad directory.write. */
    public const PII_COLUMNS = ['document', 'birthdate'];

    private const CHUNK = 500;

    /**
     * @param  array{q?: string, race?: string, category?: string, status?: string}  $filters
     * @param  list<string>  $columns
     * @return array{filename: string, path: string, rows: int}
     */
    public function __invoke(Event $event, Account $account, array $filters, array $columns, string $format, string $ip): array
    {
        // Orden canónico: el archivo sale siempre igual aunque el formulario
        // mande las columnas en otro orden.
        $ordered = array_values(array_intersect([...self::BASIC_COLUMNS, ...self::PII_COLUMNS], $columns));

        $directory = storage_path('app/export');

        if (is_dir($directory) === false) {
            mkdir($directory, 0775, true);
        }

        $path = $directory.'/'.str()->uuid()->toString().'.'.$format;

        $writer = $format === 'xlsx' ? new XlsxWriter : new CsvWriter(new CsvOptions);
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($this->headerRow($ordered)));

        $rows = 0;

        app(ListEntries::class)
            ->builder($event->ulid, $filters)
            ->orderBy('bib')
            ->chunk(self::CHUNK, function (Collection $entries) use ($writer, $ordered, &$rows): void {
                foreach ($entries as $entry) {
                    $writer->addRow(Row::fromValues($this->row($entry, $ordered)));
                    $rows++;
                }
            });

        $writer->close();

        Export::query()->create([
            'event_id' => $event->id,
            'account_id' => $account->id,
            'kind' => 'entries',
            'format' => $format,
            'columns' => $ordered,
            'filters' => $filters,
            'row_count' => $rows,
            'ip' => $ip,
        ]);

        return [
            'filename' => 'inscritos-'.$event->slug.'-'.now()->format('Ymd-His').'.'.$format,
            'path' => $path,
            'rows' => $rows,
        ];
    }

    /**
     * Encabezado legible por columna, en el idioma del panel.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function headerRow(array $columns): array
    {
        $labels = [
            'bib' => __('ui.events.export_col_bib'),
            'athlete' => __('ui.events.export_col_athlete'),
            'category' => __('ui.events.export_col_category'),
            'race' => __('ui.events.export_col_race'),
            'status' => __('ui.events.export_col_status'),
            'checked_in' => __('ui.events.export_col_checked_in'),
            'document' => __('ui.events.export_col_document'),
            'birthdate' => __('ui.events.export_col_birthdate'),
        ];

        $header = [];

        foreach ($columns as $column) {
            $header[] = (string) $labels[$column];
        }

        return $header;
    }

    /**
     * Fila por inscripción: nombre PÚBLICO (INV-06: menores con iniciales),
     * estado traducido y PII solo si la columna viaja (ya autorizada).
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function row(Entry $entry, array $columns): array
    {
        // XOR persona/equipo del esquema (ISSUE-157): uno de los dos, jamás
        // ambos — el atleta sale por su nombre público (persona) o por el
        // nombre del equipo, único dato que la fila de equipo expone.
        $person = $entry->person;
        $team = $entry->team;

        $athlete = '';

        if ($person !== null) {
            $athlete = $person->publicName();
        } elseif ($team !== null) {
            $athlete = $team->name ?? '';
        }

        $values = [];

        foreach ($columns as $column) {
            $values[] = match ($column) {
                'bib' => (string) $entry->bib,
                'athlete' => $athlete,
                'category' => $entry->category->name,
                'race' => $entry->race->name,
                'status' => (string) __("ui.events.entry_status_{$entry->status}"),
                'checked_in' => $entry->checked_in_at !== null ? $entry->checked_in_at->format('Y-m-d H:i') : '',
                'document' => $person !== null ? $person->document : '',
                'birthdate' => $person !== null ? $person->birthdate->format('Y-m-d') : '',
                default => '',
            };
        }

        return $values;
    }
}
