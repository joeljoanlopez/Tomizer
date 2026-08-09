<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

use Tomizer\Domain\Model\ChapterNumber;

/**
 * Lee el índice de tomos de un artículo «List of <serie> chapters».
 *
 * Por qué Wikipedia y no MangaDex: allí el campo `volume` de cada capítulo lo
 * rellena el grupo de scanlation que lo sube, así que el mapeo está incompleto
 * (muchísimos capítulos caen en el pseudo-volumen "none"), es incoherente entre
 * grupos y depende del idioma. No sirve para decidir qué va en cada tomo.
 *
 * Estos artículos transcluyen `{{Graphic novel list}}`, cuyo parámetro
 * `ChapterListColN` es el **índice de contenidos del tankōbon publicado**, con
 * referencia a la web de la editorial. Ese es el dato que se quiere.
 *
 * Se parsea el wikitext y no el HTML renderizado porque en el wikitext los
 * números de capítulo son explícitos (`start=N` de `{{Numbered list}}`, o el
 * número de cada viñeta), mientras que el HTML los pinta con `<ol>` y habría
 * que reconstruirlos contando.
 */
final class VolumeListParser
{
    private const TEMPLATE_NAME = 'graphic novel list';
    private const LIST_TEMPLATES = ['numbered list', 'ordered list'];

    /**
     * "* 12. Título", "* 12–14. Título", "* Chapter 12: Título".
     * El guion puede ser ASCII, en dash o em dash según el artículo.
     */
    private const BULLET_NUMBER = '#^(?:chapter|ch\.?|episode)?\s*(\d+(?:\.\d+)?)\s*(?:[-–—]\s*(\d+(?:\.\d+)?)\s*)?[.:)]#iu';

    /**
     * Una entrada por cada tabla de tomos del artículo.
     *
     * Hace falta separarlas: un mismo artículo puede documentar la serie
     * principal y un spin-off, cada uno con su propia numeración que empieza
     * en 1. `List of Blue Lock chapters` incluye «Blue Lock: Episode Nagi», y
     * fusionarlos daba tomos con capítulos de las dos series.
     *
     * Cada tabla arranca con `{{Graphic novel list/header}}`, así que se corta
     * por ahí y se etiqueta con el último encabezado de sección anterior.
     *
     * @return list<ParsedVolumeList>
     */
    public function parseLists(string $wikitext): array
    {
        if (preg_match_all('#\{\{\s*Graphic novel list/header#i', $wikitext, $m, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $starts = array_map(static fn (array $hit) => (int) $hit[1], $m[0]);
        if ($starts === []) {
            return [];
        }

        $headings = Wikitext::headings($wikitext);
        $bounds = array_merge(array_slice($starts, 1), [strlen($wikitext)]);

        $lists = [];
        foreach ($starts as $i => $start) {
            $title = '';
            foreach ($headings as [$text, $offset]) {
                if ($offset < $start) {
                    $title = $text;
                }
            }
            $parsed = $this->parseChunk(substr($wikitext, $start, $bounds[$i] - $start), $title);
            if ($parsed->volumes !== []) {
                $lists[] = $parsed;
            }
        }

        return $lists;
    }

    /**
     * Subartículos de una serie partida por rangos de capítulo.
     *
     * `List of One Piece chapters` no lleva ninguna tabla: es un índice que
     * enlaza a `List of One Piece chapters (1–186)`, `(187–388)`... Se detectan
     * por prefijo del propio título más un paréntesis.
     *
     * @return list<string>
     */
    public function subarticleTitles(string $page, string $wikitext, int $max = 12): array
    {
        $prefix = rtrim($page) . ' (';
        $seen = [];
        foreach (Wikitext::links($wikitext) as $link) {
            if (str_starts_with($link, $prefix) && !in_array($link, $seen, true)) {
                $seen[] = $link;
            }
        }

        return array_slice($seen, 0, $max);
    }

    private function parseChunk(string $wikitext, string $title): ParsedVolumeList
    {
        /** @var list<array{vol: string, explicit: list<string>, items: int, isbns: array{original: ?string, licensed: ?string}}> $entries */
        $entries = [];

        foreach (Wikitext::templates($wikitext) as $template) {
            if ($template->name !== self::TEMPLATE_NAME || !$template->has('volumenumber')) {
                continue;
            }
            $volume = Wikitext::firstNumber((string) $template->get('volumenumber'));
            if ($volume === null) {
                continue;
            }

            $explicit = [];
            $items = 0;
            foreach ($template->namedStartingWith('chapterlist') as $param) {
                [$numbers, $count] = $this->chaptersFromListField($param->value);
                array_push($explicit, ...$numbers);
                $items += $count;
            }

            if ($items > 0) {
                $entries[] = [
                    'vol' => (string) ChapterNumber::format($volume),
                    'explicit' => $explicit,
                    'items' => $items,
                    // Los ISBN salen de la misma plantilla porque son la mejor
                    // pista para encontrar la portada del tankōbon cuando
                    // MangaDex no la tiene. `ISBN` es la edición original
                    // japonesa y `LicensedISBN` la traducida.
                    // `ISBN` y `OriginalISBN` son el mismo campo con dos
                    // nombres: Chainsaw Man usa el primero y Blue Lock el
                    // segundo. Sin los dos, media biblioteca se queda sin
                    // respaldo de portada.
                    'isbns' => [
                        'original' => $this->isbn($template->get('isbn'))
                            ?? $this->isbn($template->get('originalisbn')),
                        'licensed' => $this->isbn($template->get('licensedisbn')),
                    ],
                ];
            }
        }

        if ($entries === []) {
            return new ParsedVolumeList($title, [], [], [], 0);
        }

        // Si NINGÚN tomo trae números, se reconstruyen contando entradas de
        // forma acumulada: es la única manera de mapear series como Sakamoto
        // Days, cuyo índice solo lista títulos.
        //
        // Si algunos tomos SÍ los traen (Berserk numera desde el tomo 5,
        // porque en la edición japonesa los episodios anteriores no llevan
        // número), no se inventa nada: inferir chocaría con la numeración
        // real. Esos tomos se reportan para que el usuario los complete.
        $inferAll = true;
        foreach ($entries as $entry) {
            if ($entry['explicit'] !== []) {
                $inferAll = false;
                break;
            }
        }

        $volumes = [];
        $isbns = [];
        $unnumbered = [];
        $extras = 0;
        $cursor = 0;

        foreach ($entries as $entry) {
            $vol = $entry['vol'];
            if ($entry['isbns']['original'] !== null || $entry['isbns']['licensed'] !== null) {
                $isbns[$vol] = $entry['isbns'];
            }

            if ($entry['explicit'] !== []) {
                $volumes[$vol] = $this->merge($volumes[$vol] ?? [], $entry['explicit']);
                foreach ($entry['explicit'] as $chapter) {
                    if (ChapterNumber::isNumeric($chapter)) {
                        $cursor = max($cursor, (int) (float) $chapter);
                    }
                }
                // Entradas del tomo sin número: casi siempre omakes o
                // capítulos "Bonus". No se pueden mapear, pero conviene decir
                // cuántos hay porque suelen ser los `x.5` descargados.
                $extras += max(0, $entry['items'] - count($entry['explicit']));
            } elseif ($inferAll) {
                $inferred = [];
                for ($i = 0; $i < $entry['items']; $i++) {
                    $inferred[] = (string) ChapterNumber::format($cursor + $i + 1);
                }
                $volumes[$vol] = $this->merge($volumes[$vol] ?? [], $inferred);
                $cursor += $entry['items'];
            } else {
                $unnumbered[] = $vol;
            }
        }

        return new ParsedVolumeList($title, $volumes, $isbns, $unnumbered, $extras);
    }

    /**
     * `[números explícitos, nº de entradas]` de un `ChapterListColN`.
     *
     * Cuatro formatos conviven en los artículos reales y hay que soportar los
     * cuatro (verificado con Chainsaw Man, Blue Lock, The Apothecary Diaries y
     * Berserk):
     *
     *   {{Numbered list|start=5|item|item}}   -> 5, 6
     *   * 5. "Título"                          -> 5
     *   * Chapter 5: "Título"                  -> 5
     *   * 2–5. "Título (1–4)"                  -> 2, 3, 4, 5
     *   * "Título"                             -> sin número
     *
     * El recuento de entradas se devuelve aparte porque hay series cuyo índice
     * no numera nada y es lo único con lo que reconstruir la numeración.
     *
     * @return array{0: list<string>, 1: int}
     */
    private function chaptersFromListField(string $value): array
    {
        $numbers = [];
        $items = 0;

        foreach (Wikitext::templatesNamed($value, self::LIST_TEMPLATES) as $template) {
            $entries = $template->positional();
            $items += count($entries);

            $start = $template->has('start') ? Wikitext::firstNumber((string) $template->get('start')) : null;
            if ($start !== null) {
                foreach (array_keys($entries) as $i) {
                    $numbers[] = (string) ChapterNumber::format((float) $start + $i);
                }
            }
        }
        if ($items > 0) {
            return [$numbers, $items];
        }

        // Saltos de línea enumerados a mano en vez de `\R`: fuera de modo UTF-8
        // PCRE hace que `\R` case también con el byte 0x85, que aparece dentro
        // de caracteres multibyte perfectamente normales (`入` es E5 85 A5).
        // Eso partía la línea por la mitad de un carácter y dejaba el resto
        // como UTF-8 inválido, con lo que la extracción del número fallaba en
        // silencio y el capítulo se perdía.
        foreach (preg_split('#\r\n|\r|\n#', $value) ?: [] as $line) {
            $line = trim($line);
            // Solo viñetas de primer nivel: las anidadas ("**") son notas.
            if (!str_starts_with($line, '*') || str_starts_with($line, '**')) {
                continue;
            }
            $raw = trim(ltrim($line, '*'));
            if ($raw === '') {
                continue;
            }
            $items++;

            // Se prueba primero el texto limpio y se cae al crudo si queda
            // vacío: una viñeta que solo contiene `{{Nihongo|...}}` -- el caso
            // de Berserk -- perdería todo su contenido al limpiarla y no se
            // contaría como capítulo.
            $candidate = Wikitext::stripCode($raw);
            if ($candidate === '') {
                $candidate = $raw;
            }

            if (preg_match(self::BULLET_NUMBER, $candidate, $m) === 1) {
                $expanded = $this->expand($m[1], $m[2] ?? null);
                array_push($numbers, ...$expanded);
                // "002–005." es una entrada pero cuatro capítulos.
                $items += count($expanded) - 1;
            }
        }

        return [$numbers, $items];
    }

    /**
     * @return list<string>
     */
    private function expand(string $start, ?string $end): array
    {
        $from = (float) $start;
        $to = ($end === null || $end === '') ? $from : (float) $end;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $out = [];
        for ($n = $from; $n <= $to + 1e-9; $n++) {
            $out[] = (string) ChapterNumber::format($n);
        }

        return $out;
    }

    /**
     * @param list<string> $existing
     * @param list<string> $incoming
     * @return list<string>
     */
    private function merge(array $existing, array $incoming): array
    {
        return ChapterNumber::sortAll(array_values(array_unique(array_merge($existing, $incoming))));
    }

    /**
     * ISBN sin guiones ni espacios, tal y como lo quieren las APIs de
     * portadas. En los artículos viene como `978-4-08-881780-4`, a veces con
     * `<ref>` detrás.
     */
    private function isbn(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = strtoupper((string) preg_replace('#[^0-9Xx]#', '', Wikitext::stripCode($value)));

        return in_array(strlen($clean), [10, 13], true) ? $clean : null;
    }
}
