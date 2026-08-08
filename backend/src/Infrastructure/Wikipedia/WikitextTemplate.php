<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

final class WikitextTemplate
{
    /**
     * @param list<WikitextParam> $params
     */
    public function __construct(
        public readonly string $name,
        public readonly array $params,
    ) {
    }

    public function has(string $name): bool
    {
        return $this->get($name) !== null;
    }

    public function get(string $name): ?string
    {
        $name = strtolower($name);
        foreach ($this->params as $param) {
            if ($param->name === $name) {
                return $param->value;
            }
        }

        return null;
    }

    /**
     * Parámetros sin nombre. En `{{Numbered list|start=5|a|b}}` son los ítems
     * de la lista, y su cantidad es la única pista de cuántos capítulos hay
     * cuando el índice no los numera.
     *
     * @return list<WikitextParam>
     */
    public function positional(): array
    {
        return array_values(array_filter($this->params, static fn (WikitextParam $p) => $p->name === null));
    }

    /**
     * Parámetros con nombre que empiezan por el prefijo dado, ordenados por el
     * número que llevan al final.
     *
     * Numérico y no alfabético a propósito: "ChapterListCol10" va después de
     * "ChapterListCol2", no antes, y ese es el orden en que se leen los
     * capítulos del tomo.
     *
     * @return list<WikitextParam>
     */
    public function namedStartingWith(string $prefix): array
    {
        $prefix = strtolower($prefix);
        $matching = array_values(array_filter(
            $this->params,
            static fn (WikitextParam $p) => $p->name !== null && str_starts_with($p->name, $prefix),
        ));

        usort($matching, static function (WikitextParam $a, WikitextParam $b) {
            $rank = static fn (WikitextParam $p) => (float) (Wikitext::firstNumber((string) $p->name) ?? '0');

            return $rank($a) <=> $rank($b);
        });

        return $matching;
    }
}
