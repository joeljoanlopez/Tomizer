<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMap;
use Tomizer\Domain\Model\VolumeMapping;
use Tomizer\Domain\Port\VolumeMapProvider;

final class WikipediaVolumeMapProvider implements VolumeMapProvider
{
    public function __construct(
        private readonly MediaWikiClient $client,
        private readonly VolumeListParser $parser,
    ) {
    }

    public function supports(MapSource $source): bool
    {
        return $source === MapSource::Wikipedia;
    }

    public function resolve(?string $ref, string $language = 'en', ?int $listIndex = null): VolumeMapping
    {
        if ($ref === null || trim($ref) === '') {
            throw new InvalidVolumeMap('Falta el artículo de Wikipedia');
        }

        $wikitext = $this->client->wikitext($ref);
        $lists = $this->parser->parseLists($wikitext);
        $warnings = [];

        if ($lists === []) {
            [$lists, $warnings] = $this->fromSubarticles($ref, $wikitext);
        }

        if ($lists === []) {
            throw new SourceUnavailable(sprintf(
                'El artículo %s no tiene índice de capítulos por tomo '
                . '(puede que solo liste fechas e ISBN de cada tomo)',
                var_export($ref, true),
            ));
        }

        $listIndex ??= $this->pickList($lists);
        if ($listIndex < 0 || $listIndex >= count($lists)) {
            throw new InvalidVolumeMap(sprintf(
                'El artículo %s solo tiene %d tabla(s) de tomos',
                var_export($ref, true),
                count($lists),
            ));
        }

        $chosen = $lists[$listIndex];
        $map = new VolumeMap($chosen->volumes);

        if ($chosen->unnumbered !== []) {
            $warnings[] = 'Wikipedia no numera los capítulos de estos tomos, así que quedan vacíos: '
                . implode(', ', $chosen->unnumbered)
                . '. Añádelos a mano si los tienes descargados.';
        }
        if ($chosen->extras > 0) {
            $warnings[] = sprintf(
                'El índice incluye %d entrada(s) sin número (omakes, capítulos «Bonus»). '
                . 'No se pueden mapear por número, pero si los tienes descargados como x.5 la '
                . 'asignación por rango los mete en su tomo.',
                $chosen->extras,
            );
        }
        if (!$map->hasCoherentNumbering()) {
            $warnings[] = sprintf(
                'La tabla %s repite números de capítulo entre tomos: puede ser una lista de novela '
                . 'ligera, donde cada volumen numera desde 1. Revisa el mapeo.',
                var_export($chosen->title !== '' ? $chosen->title : '(sin título)', true),
            );
        }

        return new VolumeMapping(
            map: $map,
            source: MapSource::Wikipedia,
            ref: $ref,
            url: $this->client->pageUrl($ref),
            warnings: $warnings,
            isbns: $chosen->isbns,
            listIndex: $listIndex,
            listTitle: $chosen->title,
            availableLists: array_map(
                static fn (ParsedVolumeList $list, int $i) => [
                    'index' => $i,
                    'title' => $list->title,
                    'volumes' => count($list->volumes),
                    'chapters' => $list->chapterCount(),
                    'coherent' => $list->isCoherent(),
                ],
                $lists,
                array_keys($lists),
            ),
        );
    }

    /**
     * Serie partida en subartículos: cada uno aporta un tramo de tomos de la
     * MISMA serie, así que aquí sí se fusionan.
     *
     * @return array{0: list<ParsedVolumeList>, 1: list<string>}
     */
    private function fromSubarticles(string $page, string $wikitext): array
    {
        $merged = [];
        $isbns = [];
        $unnumbered = [];
        $extras = 0;
        $warnings = [];

        foreach ($this->parser->subarticleTitles($page, $wikitext) as $sub) {
            try {
                $parts = $this->parser->parseLists($this->client->wikitext($sub));
            } catch (SourceUnavailable $e) {
                // No se silencia: un subartículo perdido son tomos perdidos.
                $warnings[] = sprintf('No se pudo leer el subartículo %s: %s', var_export($sub, true), $e->getMessage());
                continue;
            }

            foreach ($parts as $part) {
                foreach ($part->volumes as $volume => $chapters) {
                    $merged[$volume] = array_values(array_unique(array_merge($merged[$volume] ?? [], $chapters)));
                }
                $isbns += $part->isbns;
                array_push($unnumbered, ...$part->unnumbered);
                $extras += $part->extras;
            }
        }

        $lists = $merged === []
            ? []
            : [new ParsedVolumeList($page, $merged, $isbns, $unnumbered, $extras)];

        return [$lists, $warnings];
    }

    /**
     * Índice de la tabla que se usa por defecto: primero las coherentes y,
     * entre ellas, la más larga. En los artículos con spin-off la serie
     * principal siempre tiene más capítulos que el spin-off.
     *
     * @param list<ParsedVolumeList> $lists
     */
    private function pickList(array $lists): int
    {
        $best = 0;
        $bestKey = [-1, -1];
        foreach ($lists as $i => $list) {
            $key = [$list->isCoherent() ? 1 : 0, $list->chapterCount()];
            if ($key > $bestKey) {
                $bestKey = $key;
                $best = $i;
            }
        }

        return $best;
    }
}
