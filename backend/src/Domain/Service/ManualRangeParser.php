<?php

declare(strict_types=1);

namespace Tomizer\Domain\Service;

use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Domain\Model\VolumeMap;

/**
 * Parsea el rango manual: `"1:1-7;2:8-15,15.5;3:16"`.
 *
 * Dominio puro: es la gramática con la que el usuario expresa el reparto, no
 * un detalle de la capa HTTP.
 */
final class ManualRangeParser
{
    public function parse(string $spec): VolumeMap
    {
        $volumes = [];

        foreach (explode(';', $spec) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $pieces = explode(':', $part, 2);
            $volume = trim($pieces[0]);
            $range = isset($pieces[1]) ? trim($pieces[1]) : '';

            if (count($pieces) < 2 || $volume === '' || $range === '') {
                throw new InvalidVolumeMap(
                    sprintf("Rango mal formado (se esperaba 'volumen:rango'): %s", var_export($part, true)),
                );
            }

            $chapters = [];
            foreach (explode(',', $range) as $chunk) {
                $chunk = trim($chunk);
                if ($chunk === '') {
                    continue;
                }
                array_push($chapters, ...$this->expand($chunk));
            }
            $volumes[$volume] = $chapters;
        }

        return new VolumeMap($volumes);
    }

    /**
     * @return list<string>
     */
    private function expand(string $chunk): array
    {
        if (!str_contains($chunk, '-')) {
            if (!ChapterNumber::isNumeric($chunk)) {
                throw new InvalidVolumeMap(
                    sprintf('Número de capítulo inválido: %s', var_export($chunk, true)),
                );
            }

            return [(string) ChapterNumber::format($chunk)];
        }

        [$startRaw, $endRaw] = explode('-', $chunk, 2);
        if (!ChapterNumber::isNumeric($startRaw) || !ChapterNumber::isNumeric($endRaw)) {
            throw new InvalidVolumeMap(
                sprintf('Rango numérico inválido: %s', var_export($chunk, true)),
            );
        }

        $out = [];
        // El paso es 1 a propósito: "1-7" son los capítulos enteros del tomo,
        // no incluye los .5, que se recogen aparte por rango al empaquetar.
        for ($n = (float) $startRaw; $n <= (float) $endRaw + 1e-9; $n++) {
            $out[] = (string) ChapterNumber::format($n);
        }

        return $out;
    }
}
