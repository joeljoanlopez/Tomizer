<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Formato canónico de un número de capítulo o volumen.
 *
 * Vive en el dominio porque tres adaptadores distintos necesitan exactamente
 * la misma convención y, si divergen, el mapeo deja de encajar en silencio:
 * Suwayomi devuelve floats, Wikipedia y MangaDex devuelven texto ("001",
 * "15.5", "7").
 *
 * La convención: entero sin decimal cuando el número es entero, y con decimal
 * cuando no ("7" y "15.5", nunca "7.0" ni "007").
 */
final class ChapterNumber
{
    private function __construct()
    {
    }

    public static function isNumeric(mixed $value): bool
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)));
    }

    /**
     * Normaliza a la forma canónica. Devuelve null si no es un número.
     */
    public static function format(mixed $value): ?string
    {
        if (!self::isNumeric($value)) {
            return null;
        }
        $number = (float) $value;

        // `== (int)` en vez de is_int: "7.0" y 7.0 deben dar ambos "7".
        if ($number == (int) $number) {
            return (string) (int) $number;
        }

        // rtrim de ceros: 15.50 -> "15.5". Sin él, dos representaciones del
        // mismo capítulo no cruzarían como la misma clave de diccionario.
        return rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
    }

    /**
     * Clave de ordenación de capítulos: los no numéricos van al final en vez
     * de romper el sort.
     */
    public static function sortKey(string $value): float
    {
        return self::isNumeric($value) ? (float) $value : PHP_FLOAT_MAX;
    }

    /**
     * @param list<string> $numbers
     * @return list<string>
     */
    public static function sortAll(array $numbers): array
    {
        usort($numbers, static fn (string $a, string $b) => self::sortKey($a) <=> self::sortKey($b));

        return $numbers;
    }
}
