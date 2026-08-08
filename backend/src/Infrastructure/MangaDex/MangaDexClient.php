<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\MangaDex;

use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Infrastructure\Http\HttpClient;

/**
 * API pública de MangaDex. Solo lectura y sin autenticación, igual que haría
 * un navegador en mangadex.org.
 */
final class MangaDexClient
{
    /**
     * `/cover` pagina de 100 en 100 y hay series que se pasan: One Piece
     * devuelve `total: 115`. El tope es un seguro contra un bucle infinito si
     * la API devolviera un `total` incoherente, no un límite esperado.
     */
    private const COVER_PAGE_SIZE = 100;
    private const MAX_COVERS = 600;

    public const CONTENT_RATINGS = ['safe', 'suggestive', 'erotica'];

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $apiUrl,
        private readonly string $uploadsUrl,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function search(string $query, int $limit = 24): array
    {
        $data = $this->get('/manga', [
            'title' => $query,
            'limit' => $limit,
            'includes[]' => ['cover_art'],
            'contentRating[]' => self::CONTENT_RATINGS,
        ])['data'] ?? [];

        return array_map(fn (array $m) => $this->toSearchResult($m), $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function mangaDetail(string $mangaId): array
    {
        return $this->get("/manga/{$mangaId}", ['includes[]' => ['cover_art']])['data'] ?? [];
    }

    public function originalLanguage(string $mangaId): ?string
    {
        return $this->mangaDetail($mangaId)['attributes']['originalLanguage'] ?? null;
    }

    /**
     * Portada primaria de la SERIE en alta resolución.
     *
     * Ojo: normalmente es la del tomo 1, no la de un tomo concreto. Para eso
     * está `volumeCovers`.
     */
    public function seriesCoverUrl(string $mangaId): ?string
    {
        $relationships = $this->mangaDetail($mangaId)['relationships'] ?? [];

        return $this->coverUrlFromRelationships($mangaId, $relationships, 512);
    }

    /**
     * Portadas de cada tomo, agrupadas por idioma: `{locale: {volumen: url}}`.
     *
     * `/manga/{id}?includes[]=cover_art` NO sirve para esto: devuelve solo la
     * portada primaria. Las de cada tankōbon están en `/cover`, cuyo
     * `attributes.volume` es justo lo que hace falta para no repetir la misma
     * imagen en todos los cbz.
     *
     * Se separa por locale porque la cobertura varía mucho entre ediciones
     * (Chainsaw Man: 23 tomos en `ja`, 12 en `en`); quien llama decide el
     * orden de preferencia.
     *
     * @return array<string, array<string, string>>
     */
    public function volumeCovers(string $mangaId, ?int $size = null): array
    {
        $out = [];
        $offset = 0;

        while ($offset < self::MAX_COVERS) {
            $payload = $this->get('/cover', [
                'manga[]' => [$mangaId],
                'limit' => self::COVER_PAGE_SIZE,
                'offset' => $offset,
                // Orden explícito: sin él la paginación no está garantizada y
                // una portada podría salir dos veces o ninguna.
                'order[volume]' => 'asc',
            ]);
            $data = $payload['data'] ?? [];
            if ($data === []) {
                break;
            }

            foreach ($data as $cover) {
                $attributes = $cover['attributes'] ?? [];
                $volume = $attributes['volume'] ?? null;
                $fileName = $attributes['fileName'] ?? null;
                if ($volume === null || $volume === '' || $fileName === null) {
                    continue;
                }
                $key = ChapterNumber::format($volume) ?? (string) $volume;
                $locale = $attributes['locale'] ?? '?';
                // La primera gana: un mismo tomo puede tener varias portadas
                // subidas (reediciones, ediciones especiales).
                $out[$locale][$key] ??= $this->coverFileUrl($mangaId, (string) $fileName, $size);
            }

            $offset += count($data);
            if ($offset >= (int) ($payload['total'] ?? 0)) {
                break;
            }
        }

        return $out;
    }

    /**
     * Mapeo capítulo -> volumen de `/manga/{id}/aggregate`.
     *
     * Se expone también el pseudo-volumen "none" con los capítulos sin volumen
     * asignado, en vez de esconderlos: quien llama compara el total con los
     * capítulos descargados y avisa si faltan muchos.
     *
     * @return array{total_chapters: int, volumes: list<array<string, mixed>>, chapters: list<string>}
     */
    public function chapterInfo(string $mangaId, string $language): array
    {
        $raw = $this->get("/manga/{$mangaId}/aggregate", [
            'translatedLanguage[]' => [$language !== '' ? $language : 'en'],
        ])['volumes'] ?? [];

        $volumes = [];
        $allChapters = [];

        foreach ($raw as $volume) {
            // No usar el "count" de la API tal cual: incluye traducciones
            // duplicadas del mismo número por distintos grupos de scanlation.
            // Lo que el usuario espera es la cantidad de números distintos.
            $chapters = ChapterNumber::sortAll(array_keys($volume['chapters'] ?? []));
            $allChapters = array_merge($allChapters, $chapters);
            $volumes[] = [
                'volume' => (string) ($volume['volume'] ?? 'none'),
                'count' => count($chapters),
                'first_chapter' => $chapters[0] ?? null,
                'last_chapter' => $chapters === [] ? null : $chapters[count($chapters) - 1],
                'chapters' => $chapters,
            ];
        }

        usort($volumes, static function (array $a, array $b) {
            // "none" siempre al final: no es un tomo, es el cajón de sastre.
            $rank = static fn (string $label) => $label === 'none'
                ? [1, 0.0]
                : [0, ChapterNumber::isNumeric($label) ? (float) $label : PHP_FLOAT_MAX];

            return $rank($a['volume']) <=> $rank($b['volume']);
        });

        $flat = ChapterNumber::sortAll(array_values(array_unique($allChapters)));

        return ['total_chapters' => count($flat), 'volumes' => $volumes, 'chapters' => $flat];
    }

    /**
     * `$size = null` devuelve el original. MangaDex solo sirve dos reescalados
     * (.256 y .512); para la portada que se incrusta en el cbz interesa el
     * original, que ronda los 1400x2000.
     */
    private function coverFileUrl(string $mangaId, string $fileName, ?int $size): string
    {
        $suffix = $size !== null ? ".{$size}.jpg" : '';

        return rtrim($this->uploadsUrl, '/') . "/covers/{$mangaId}/{$fileName}{$suffix}";
    }

    /**
     * @param list<array<string, mixed>> $relationships
     */
    private function coverUrlFromRelationships(string $mangaId, array $relationships, ?int $size): ?string
    {
        foreach ($relationships as $relationship) {
            if (($relationship['type'] ?? null) === 'cover_art') {
                $fileName = $relationship['attributes']['fileName'] ?? null;
                if ($fileName !== null) {
                    return $this->coverFileUrl($mangaId, (string) $fileName, $size);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $manga
     * @return array<string, mixed>
     */
    private function toSearchResult(array $manga): array
    {
        $attributes = $manga['attributes'] ?? [];
        $tags = array_map(
            static function (array $tag) {
                $names = $tag['attributes']['name'] ?? [];

                return $names['en'] ?? (reset($names) ?: '');
            },
            $attributes['tags'] ?? [],
        );

        return [
            'id' => $manga['id'],
            'title' => $this->pickTitle($attributes),
            'year' => $attributes['year'] ?? null,
            'status' => $attributes['status'] ?? null,
            'content_rating' => $attributes['contentRating'] ?? null,
            'tags' => array_values(array_filter($tags)),
            // Miniatura .256 en los resultados de búsqueda: cargarlos con las
            // originales de 1,5 MB haría la búsqueda inusable.
            'cover_url' => $this->coverUrlFromRelationships(
                (string) $manga['id'],
                $manga['relationships'] ?? [],
                256,
            ),
            'available_languages' => $attributes['availableTranslatedLanguages'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function pickTitle(array $attributes): string
    {
        $title = $attributes['title'] ?? [];
        if (!empty($title['en'])) {
            return (string) $title['en'];
        }
        if ($title !== []) {
            return (string) reset($title);
        }
        foreach ($attributes['altTitles'] ?? [] as $alt) {
            if ($alt !== []) {
                return (string) reset($alt);
            }
        }

        return '(sin título)';
    }

    /**
     * @param array<string, scalar|list<scalar>> $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query): array
    {
        $response = $this->http->get(rtrim($this->apiUrl, '/') . $path, $query, 15);
        if ($response['status'] !== 200) {
            throw new SourceUnavailable(
                sprintf('La API de MangaDex respondió %d: %s', $response['status'], substr($response['body'], 0, 200)),
            );
        }

        return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
    }
}
