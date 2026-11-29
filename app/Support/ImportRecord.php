<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

/**
 * Fila del archivo de importación llevada al contrato del importador
 * (ISSUE-166/TQ-046): aplica el mapeo columna→campo y la MISMA normalización
 * de entrada que exigen las Actions reutilizadas — el documento en mayúsculas
 * recortadas (calco de CreatePerson, que no acepta otro formato) y el género
 * en la misma clave M/F/X. El nacimiento acepta Y-m-d, d/m/Y o d-m-Y y sale
 * SIEMPRE como Y-m-d cuando parsea; cuando no parsea se conserva crudo para
 * que el validador de CreatePerson produzca su mensaje exacto.
 */
final class ImportRecord
{
    /**
     * @param  list<string>  $values  celdas de la fila (salida de SpreadsheetRows::data)
     * @param  array{document: int|null, first_name: int|null, last_name: int|null, gender: int|null, birthdate: int|null, bib: int|null, team: int|null}  $mapping
     * @return array{document: string, first_name: string, last_name: string, gender: string, birthdate: string, bib: string, team: string}
     */
    public static function fromRow(array $values, array $mapping): array
    {
        $pick = static fn (?int $index): string => $index !== null && array_key_exists($index, $values)
            ? trim((string) $values[$index])
            : '';

        return [
            'document' => self::document($pick($mapping['document'])),
            'first_name' => $pick($mapping['first_name']),
            'last_name' => $pick($mapping['last_name']),
            'gender' => self::gender($pick($mapping['gender'])),
            'birthdate' => self::birthdate($pick($mapping['birthdate'])) ?? $pick($mapping['birthdate']),
            'bib' => $pick($mapping['bib']),
            'team' => $pick($mapping['team']),
        ];
    }

    /** Mayúsculas recortadas: exactamente lo que CreatePerson acepta. */
    public static function document(string $raw): string
    {
        return mb_strtoupper(trim($raw));
    }

    /** La clave del esquema persons.gender (M/F/X), en mayúsculas. */
    public static function gender(string $raw): string
    {
        return mb_strtoupper(trim($raw));
    }

    /**
     * Nacimiento a Y-m-d aceptando los formatos que llegan en los archivos
     * de inscriptiones (Y-m-d, d/m/Y, d-m-Y); null cuando no parsea.
     */
    public static function birthdate(string $raw): ?string
    {
        $value = trim($raw);

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);

            if ($date !== false && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
