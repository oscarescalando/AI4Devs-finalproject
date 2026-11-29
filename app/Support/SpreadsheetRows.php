<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeInterface;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Lectura streaming de hojas de cálculo para la importación de
 * inscripciones (ISSUE-166/TQ-046): XLSX y CSV con openspout, primera hoja
 * solamente, celdas normalizadas a texto (una celda de fecha sale como
 * Y-m-d y un dorsal numérico no arrastra decimales) y filas totalmente
 * vacías fuera del recorrido. La detección de formato es por extensión y el
 * CSV acepta coma o punto y coma oliendo la primera línea (las exportaciones
 * VE de Excel usan «;»).
 */
final class SpreadsheetRows
{
    /**
     * Encabezados (primera fila) del archivo; lista vacía si no hay filas.
     *
     * @return list<string>
     */
    public static function headers(string $path): array
    {
        foreach (self::rows($path) as $row) {
            return $row;
        }

        return [];
    }

    /**
     * Filas de datos: tras el encabezado, numeradas desde 1 y sin filas
     * vacías — el número es el «número de fila» del informe de importación.
     *
     * @return \Generator<int, list<string>>
     */
    public static function data(string $path): \Generator
    {
        $n = 0;

        foreach (self::rows($path) as $index => $row) {
            if ($index === 0 || self::isEmpty($row)) {
                continue;
            }

            $n++;
            yield $n => $row;
        }
    }

    /**
     * Todas las filas de la primera hoja tal cual salen del archivo.
     *
     * @return \Generator<int, list<string>>
     */
    private static function rows(string $path): \Generator
    {
        $reader = self::reader($path);
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    yield self::texts($row->toArray());
                }

                break; // solo la primera hoja: el importador no mezcla hojas
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * Lector por extensión: .xlsx abre el lector de hoja de cálculo; todo lo
     * demás (csv/txt) se trata como CSV con el delimitador olfateado.
     */
    private static function reader(string $path): XlsxReader|CsvReader
    {
        if (mb_strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xlsx') {
            return new XlsxReader;
        }

        return new CsvReader(new CsvOptions(
            FIELD_DELIMITER: self::sniffDelimiter($path),
        ));
    }

    /** Coma o punto y coma: gana el que más aparezca en la primera línea. */
    private static function sniffDelimiter(string $path): string
    {
        $head = (string) substr((string) file_get_contents($path), 0, 8192);
        $semicolons = substr_count($head, ';');
        $commas = substr_count($head, ',');

        return $semicolons > $commas ? ';' : ',';
    }

    /**
     * Celdas a texto: las fechas de celda a Y-m-d y el resto como cadena
     * recortada (los dorsales numéricos de Excel no salen «300.0»).
     *
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    private static function texts(array $values): array
    {
        $texts = [];

        foreach ($values as $value) {
            if ($value instanceof DateTimeInterface) {
                $texts[] = $value->format('Y-m-d');

                continue;
            }

            $texts[] = trim((string) ($value ?? ''));
        }

        return $texts;
    }

    /**
     * @param  list<string>  $row
     */
    private static function isEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== '') {
                return false;
            }
        }

        return true;
    }
}
