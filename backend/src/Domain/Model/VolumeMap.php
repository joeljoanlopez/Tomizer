<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Reparto capítulo -> tomo.
 *
 * Objeto de valor inmutable: todas las operaciones devuelven un mapa nuevo.
 * Es el dato que viaja entre la fuente que lo resuelve (Wikipedia, MangaDex o
 * manual) y el empaquetador, y el que el usuario puede editar por en medio.
 */
final class VolumeMap
{
    /** @var array<string, list<string>> volumen => capítulos, ambos normalizados */
    private array $volumes;

    /**
     * @param array<string, list<string>> $volumes
     */
    public function __construct(array $volumes = [])
    {
        $normalized = [];
        foreach ($volumes as $volume => $chapters) {
            $label = VolumeNumber::normalize((string) $volume);
            $numbers = [];
            foreach ($chapters as $chapter) {
                $numbers[] = ChapterNumber::format($chapter) ?? (string) $chapter;
            }
            // array_unique + values: una fuente puede listar el mismo capítulo
            // dos veces (dos columnas del índice que se solapan).
            $normalized[$label] = ChapterNumber::sortAll(array_values(array_unique($numbers)));
        }
        $this->volumes = $normalized;
    }

    public function isEmpty(): bool
    {
        return $this->volumes === [];
    }

    /**
     * @return list<string>
     */
    public function volumeLabels(): array
    {
        // `array_map('strval', ...)` no es cosmético: PHP convierte a int las
        // claves de array que son cadenas numéricas, así que sin esto el tomo
        // "1" saldría como int y rompería cualquier comparación estricta.
        return VolumeNumber::sortAll(array_map('strval', array_keys($this->volumes)));
    }

    /**
     * @return list<string>
     */
    public function chaptersOf(string $volume): array
    {
        return $this->volumes[VolumeNumber::normalize($volume)] ?? [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->volumeLabels() as $label) {
            $out[$label] = $this->volumes[$label];
        }

        return $out;
    }

    public function totalChapters(): int
    {
        return array_sum(array_map('count', $this->volumes));
    }

    /**
     * Los capítulos numéricos repetidos entre tomos delatan una lista de
     * novela ligera, donde cada volumen numera desde 1. Un índice de tankōbon
     * nunca repite.
     */
    public function hasCoherentNumbering(): bool
    {
        $all = array_merge(...array_values($this->volumes)) ?: [];

        return count($all) === count(array_unique($all));
    }

    /**
     * Reasigna capítulos al tomo cuyo rango [primero, último] los contiene.
     *
     * Sin esto, cruzar el conjunto exacto de la fuente contra lo descargado
     * pierde todo lo que la fuente no lista: los extras (`15.5`, `22.1`,
     * omakes) y los capítulos que falten por un hueco del índice. Contarían
     * como "no asignados" y nunca entrarían en ningún cbz.
     *
     * Los capítulos por debajo del primer tomo o por encima del último NO se
     * fuerzan al más cercano: se dejan fuera a propósito (suelen ser one-shots
     * o material aún no recopilado) y quien llama los reporta.
     *
     * @param list<string> $availableChapters
     */
    public function bucketByRange(array $availableChapters): self
    {
        $ranges = [];
        foreach ($this->volumes as $label => $chapters) {
            $label = (string) $label;
            $numeric = array_values(array_filter($chapters, ChapterNumber::isNumeric(...)));
            if ($numeric === []) {
                continue;
            }
            $numeric = ChapterNumber::sortAll($numeric);
            $ranges[] = [(float) $numeric[0], (float) $numeric[count($numeric) - 1], $label];
        }

        if ($ranges === []) {
            return $this;
        }
        usort($ranges, static fn (array $a, array $b) => $a[0] <=> $b[0]);

        $out = $this->volumes;
        foreach ($availableChapters as $chapter) {
            if (!ChapterNumber::isNumeric($chapter)) {
                continue;
            }
            $value = (float) $chapter;
            foreach ($ranges as $i => [$start, $end, $label]) {
                if ($value >= $start && $value <= $end) {
                    $out[$label][] = ChapterNumber::format($value);
                    break;
                }
                // Hueco entre dos tomos: se lo queda el anterior, que es donde
                // caen los extras publicados entre tomo y tomo (p.ej. 15.5).
                if ($value < $start) {
                    if ($i > 0) {
                        $out[$ranges[$i - 1][2]][] = ChapterNumber::format($value);
                    }
                    break;
                }
            }
        }

        return new self($out);
    }

    /**
     * Capítulos disponibles que no caen en ningún tomo del mapa.
     *
     * @param list<string> $availableChapters
     * @return list<string>
     */
    public function chaptersNotCovered(array $availableChapters): array
    {
        $assigned = array_merge(...array_values($this->volumes)) ?: [];
        $assigned = array_flip($assigned);

        $leftover = array_values(array_filter(
            $availableChapters,
            static fn (string $chapter) => !isset($assigned[$chapter]),
        ));

        return ChapterNumber::sortAll($leftover);
    }

    /**
     * Solo los tomos que tienen al menos un capítulo, para no generar cbz
     * vacíos de tomos que la fuente lista pero aún no se han descargado.
     */
    public function withoutEmptyVolumes(): self
    {
        return new self(array_filter($this->volumes, static fn (array $c) => $c !== []));
    }
}
