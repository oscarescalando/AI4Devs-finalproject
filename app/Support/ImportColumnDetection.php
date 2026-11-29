<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Autodetección del mapeo columna→campo para la importación (ISSUE-166,
 * TQ-046): compara cada encabezado (normalizado: minúsculas, sin acentos y
 * sin signos) contra los sinónimos en español de cada campo del importador.
 * Es una SUGERENCIA para arrancar el paso de mapeo con las columnas ya
 * asociadas; el operador corrige lo que no encaje antes de previsualizar.
 */
final class ImportColumnDetection
{
    /** Sinónimos de encabezados por campo, ya normalizados. */
    private const SYNONYMS = [
        'document' => ['documento', 'cedula', 'cedula de identidad', 'documento de identidad', 'dni', 'doc', 'ci'],
        'first_name' => ['nombre', 'nombres', 'primer nombre', 'name'],
        'last_name' => ['apellido', 'apellidos', 'surname'],
        'gender' => ['genero', 'sexo'],
        'birthdate' => ['nacimiento', 'fecha de nacimiento', 'fecha nacimiento', 'fecha nac', 'nac'],
        'bib' => ['dorsal', 'bib', 'numero', 'numero de dorsal', 'nro'],
        'team' => ['equipo', 'equipo nombre', 'nombre de equipo', 'club'],
    ];

    /**
     * Primer encabezado que encaje con los sinónimos de cada campo.
     *
     * @param  list<string>  $headers
     * @return array{document: int|null, first_name: int|null, last_name: int|null, gender: int|null, birthdate: int|null, bib: int|null, team: int|null}
     */
    public static function detect(array $headers): array
    {
        $mapping = [
            'document' => null,
            'first_name' => null,
            'last_name' => null,
            'gender' => null,
            'birthdate' => null,
            'bib' => null,
            'team' => null,
        ];

        $normalized = [];

        foreach ($headers as $index => $header) {
            $normalized[$index] = self::normalize((string) $header);
        }

        foreach (self::SYNONYMS as $field => $synonyms) {
            foreach ($normalized as $index => $header) {
                if ($header !== '' && in_array($header, $synonyms, true)) {
                    $mapping[$field] = $index;

                    break;
                }
            }
        }

        return $mapping;
    }

    /** Minúsculas, sin acentos, espacios en lugar de signos y sin dobles. */
    public static function normalize(string $header): string
    {
        $plain = strtr(
            mb_strtolower(trim($header)),
            ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n'],
        );
        $plain = (string) preg_replace('/[^a-z0-9]+/', ' ', $plain);

        return trim((string) preg_replace('/\s+/', ' ', $plain));
    }
}
