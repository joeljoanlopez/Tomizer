<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Ordenación de etiquetas de volumen.
 *
 * Separado de `ChapterNumber` porque un volumen puede no ser numérico
 * ("Omnibus 1", "Extra") y esos van después de los numéricos, en orden
 * alfabético, en vez de amontonarse todos en el mismo valor.
 */
final class VolumeNumber
{
    private function __construct()
    {
    }

    public static function normalize(string $label): string
    {
        return ChapterNumber::format($label) ?? $label;
    }

    /**
     * @return array{0: int, 1: float, 2: string}
     */
    public static function sortKey(string $label): array
    {
        return ChapterNumber::isNumeric($label)
            ? [0, (float) $label, '']
            : [1, 0.0, $label];
    }

    /**
     * @param list<string> $labels
     * @return list<string>
     */
    public static function sortAll(array $labels): array
    {
        usort($labels, static fn (string $a, string $b) => self::sortKey($a) <=> self::sortKey($b));

        return $labels;
    }
}
