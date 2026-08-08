<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

/**
 * Parser de wikitext mínimo, con lo justo para leer índices de tomos.
 *
 * Sustituye a `mwparserfromhell`, que no tiene equivalente en PHP. No aspira a
 * ser un parser general de MediaWiki: solo necesita localizar plantillas,
 * separar sus parámetros y limpiar valores. Aun así hay tres cosas que **no**
 * se pueden simplificar sin romper artículos reales:
 *
 * 1. Las plantillas anidan (`{{Graphic novel list|ChapterListCol1={{Numbered
 *    list|...}}}}`), así que buscar `}}` con una regex parte el texto por el
 *    sitio equivocado. Hace falta contar profundidad.
 * 2. Los `|` que separan parámetros conviven con los de los enlaces
 *    (`[[Foo|bar]]`) y los de plantillas anidadas. Solo separan a nivel 0.
 * 3. Los comentarios HTML pueden contener `|` y `=`, así que se quitan antes
 *    de separar nada.
 */
final class Wikitext
{
    /**
     * Todas las plantillas del texto, incluidas las anidadas.
     *
     * @return list<WikitextTemplate>
     */
    public static function templates(string $wikitext): array
    {
        // Los comentarios se quitan ANTES de calcular las posiciones y se
        // recorta sobre el mismo texto ya limpio: hacerlo sobre el original
        // desplazaría cada span tantos caracteres como ocupara el comentario.
        $clean = self::stripComments($wikitext);

        $out = [];
        foreach (self::templateSpans($clean) as [$start, $end]) {
            $out[] = self::parseTemplate(substr($clean, $start + 2, $end - $start - 4));
        }

        return $out;
    }

    /**
     * Plantillas cuyo nombre normalizado coincide con alguno de los dados.
     *
     * @param list<string> $names en minúsculas y con espacios, no guiones bajos
     * @return list<WikitextTemplate>
     */
    public static function templatesNamed(string $wikitext, array $names): array
    {
        $wanted = array_flip($names);

        return array_values(array_filter(
            self::templates($wikitext),
            static fn (WikitextTemplate $t) => isset($wanted[$t->name]),
        ));
    }

    /**
     * Equivalente a `strip_code()`: deja el texto legible que hay debajo del
     * marcado.
     *
     * Hace falta porque en los artículos reales aparecen cosas como
     * `VolumeNumber = 3<ref name="vol3"/>` o `start = 162 <!-- comentario -->`,
     * que rompen una conversión numérica directa.
     */
    public static function stripCode(string $value): string
    {
        $value = self::stripComments($value);
        // Refs completas y auto-cerradas. Van antes que las plantillas porque
        // suelen contener {{cite web|...}} dentro.
        $value = (string) preg_replace('#<ref[^>]*/>#i', '', $value);
        $value = (string) preg_replace('#<ref[^>]*>.*?</ref>#is', '', $value);
        $value = self::removeTemplates($value);
        // [[Página|texto]] -> texto ; [[Página]] -> Página
        $value = (string) preg_replace('#\[\[(?:[^\[\]|]*\|)?([^\[\]|]*)\]\]#', '$1', $value);
        $value = (string) preg_replace('#\[(?:https?|//)\S+\s+([^\]]*)\]#i', '$1', $value);
        $value = str_replace(["'''", "''"], '', $value);
        $value = (string) preg_replace('#<[^>]+>#', '', $value);

        return trim($value);
    }

    /**
     * Primer número del valor, ya limpio. `null` si no hay ninguno.
     */
    public static function firstNumber(string $value): ?string
    {
        return preg_match('#(\d+(?:\.\d+)?)#', self::stripCode($value), $m) === 1 ? $m[1] : null;
    }

    public static function stripComments(string $value): string
    {
        return (string) preg_replace('#<!--.*?-->#s', '', $value);
    }

    /**
     * Quita las plantillas enteras, respetando el anidamiento.
     */
    public static function removeTemplates(string $value): string
    {
        // Igual que en `templates()`: posiciones y recorte sobre el mismo
        // texto, o los índices dejan de corresponderse.
        $value = self::stripComments($value);
        $spans = self::templateSpans($value);
        if ($spans === []) {
            return $value;
        }

        // Solo las de nivel superior: borrar también las anidadas haría que se
        // solaparan los recortes.
        $top = [];
        foreach ($spans as [$start, $end]) {
            foreach ($top as [$s, $e]) {
                if ($start >= $s && $end <= $e) {
                    continue 2;
                }
            }
            $top[] = [$start, $end];
        }

        usort($top, static fn (array $a, array $b) => $b[0] <=> $a[0]);
        foreach ($top as [$start, $end]) {
            $value = substr($value, 0, $start) . substr($value, $end);
        }

        return $value;
    }

    /**
     * Secciones `== Título ==` con la posición donde empieza cada una.
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function headings(string $wikitext): array
    {
        if (preg_match_all('#^={2,}[ ]?(.*?)[ ]?={2,}\s*$#m', $wikitext, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $out = [];
        foreach ($matches[1] as $i => $capture) {
            $out[] = [self::stripCode($capture[0]), (int) $matches[0][$i][1]];
        }

        return $out;
    }

    /**
     * Destinos de todos los `[[enlaces]]` del texto, sin el texto alternativo.
     *
     * @return list<string>
     */
    public static function links(string $wikitext): array
    {
        if (preg_match_all('#\[\[([^\[\]|]+)(?:\|[^\[\]]*)?\]\]#', $wikitext, $matches) === false) {
            return [];
        }

        return array_map(trim(...), $matches[1]);
    }

    /**
     * Posiciones `[inicio, fin)` de cada plantilla, anidadas incluidas.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function templateSpans(string $text): array
    {
        $spans = [];
        $stack = [];
        $length = strlen($text);

        for ($i = 0; $i < $length - 1; $i++) {
            $pair = $text[$i] . $text[$i + 1];
            if ($pair === '{{') {
                $stack[] = $i;
                $i++;
            } elseif ($pair === '}}') {
                if ($stack !== []) {
                    $spans[] = [array_pop($stack), $i + 2];
                }
                $i++;
            }
        }

        // Por posición de inicio, para que el orden sea el de lectura y no el
        // de cierre (que es el que produce la pila).
        usort($spans, static fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $spans;
    }

    private static function parseTemplate(string $inner): WikitextTemplate
    {
        $parts = self::splitOnPipes($inner);
        $name = self::normalizeName(array_shift($parts) ?? '');

        $params = [];
        foreach ($parts as $part) {
            $equals = self::topLevelEqualsPosition($part);
            if ($equals === null) {
                // Parámetro posicional: en `{{Numbered list|a|b}}` cada uno es
                // un ítem de la lista, y hay que contarlos.
                $params[] = new WikitextParam(null, trim($part));
                continue;
            }
            $params[] = new WikitextParam(
                strtolower(trim(substr($part, 0, $equals))),
                trim(substr($part, $equals + 1)),
            );
        }

        return new WikitextTemplate($name, $params);
    }

    private static function normalizeName(string $raw): string
    {
        return strtolower(str_replace('_', ' ', trim(self::stripComments($raw))));
    }

    /**
     * Separa por los `|` de nivel 0: los de dentro de plantillas anidadas y
     * enlaces pertenecen a esos, no a esta plantilla.
     *
     * @return list<string>
     */
    private static function splitOnPipes(string $inner): array
    {
        $parts = [];
        $buffer = '';
        $braces = 0;
        $brackets = 0;
        $length = strlen($inner);

        for ($i = 0; $i < $length; $i++) {
            $pair = $i + 1 < $length ? $inner[$i] . $inner[$i + 1] : '';

            if ($pair === '{{' || $pair === '[[') {
                $pair === '{{' ? $braces++ : $brackets++;
                $buffer .= $pair;
                $i++;
                continue;
            }
            if ($pair === '}}' || $pair === ']]') {
                $pair === '}}' ? $braces-- : $brackets--;
                $buffer .= $pair;
                $i++;
                continue;
            }
            if ($inner[$i] === '|' && $braces === 0 && $brackets === 0) {
                $parts[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $inner[$i];
        }
        $parts[] = $buffer;

        return $parts;
    }

    /**
     * Posición del `=` que separa nombre de valor, o null si el parámetro es
     * posicional. Solo cuenta a nivel 0 y antes de cualquier salto de línea
     * con contenido, igual que hace MediaWiki.
     */
    private static function topLevelEqualsPosition(string $part): ?int
    {
        $braces = 0;
        $brackets = 0;
        $length = strlen($part);

        for ($i = 0; $i < $length; $i++) {
            $pair = $i + 1 < $length ? $part[$i] . $part[$i + 1] : '';

            if ($pair === '{{' || $pair === '[[') {
                $pair === '{{' ? $braces++ : $brackets++;
                $i++;
                continue;
            }
            if ($pair === '}}' || $pair === ']]') {
                $pair === '}}' ? $braces-- : $brackets--;
                $i++;
                continue;
            }
            if ($part[$i] === '=' && $braces === 0 && $brackets === 0) {
                return $i;
            }
        }

        return null;
    }
}
