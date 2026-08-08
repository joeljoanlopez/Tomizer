<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

/**
 * Una tabla de tomos de un artículo, antes de convertirse en dominio.
 */
final class ParsedVolumeList
{
    /**
     * @param array<string, list<string>> $volumes
     * @param array<string, array{original: ?string, licensed: ?string}> $isbns
     * @param list<string> $unnumbered tomos cuyos capítulos el artículo no numera
     * @param int $extras entradas sin número (omakes, "Bonus")
     */
    public function __construct(
        public readonly string $title,
        public readonly array $volumes,
        public readonly array $isbns,
        public readonly array $unnumbered,
        public readonly int $extras,
    ) {
    }

    public function chapterCount(): int
    {
        return array_sum(array_map('count', $this->volumes));
    }

    /**
     * ¿La numeración es continua a lo largo de toda la obra?
     *
     * Un índice de tankōbon nunca repite un número de capítulo entre tomos.
     * Las novelas ligeras sí: cada volumen numera desde 1. Si el artículo
     * documenta las dos cosas (`List of The Apothecary Diaries volumes` trae
     * novela y manga), esto es lo que las distingue -- y el manga es el único
     * de los dos que sirve para mapear capítulos descargados.
     */
    public function isCoherent(): bool
    {
        $flat = $this->volumes === [] ? [] : array_merge(...array_values($this->volumes));

        return count($flat) === count(array_unique($flat));
    }
}
