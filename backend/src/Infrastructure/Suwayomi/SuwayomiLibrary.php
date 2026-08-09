<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Suwayomi;

use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Domain\Model\Chapter;
use Tomizer\Domain\Model\Manga;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Infrastructure\Http\HttpClient;

/**
 * Adaptador de la API de Suwayomi (servidor Tachidesk).
 *
 * Todo lo que hace falta se pide a la API en vez de adivinar la estructura de
 * carpetas del volumen de descargas: ese layout varía según la fuente (cbz por
 * capítulo, carpeta de imágenes sueltas, con o sin subcarpeta) y no es un
 * contrato estable. La API sí:
 *
 * - Metadata por GraphQL en `/api/graphql`.
 * - Binario (portada, páginas) por los endpoints REST que Suwayomi usa para su
 *   propio lector web, estables desde hace años y ajenos al formato de disco.
 */
final class SuwayomiLibrary implements MangaLibrary
{
    private const MANGA_LIST_QUERY = <<<'GQL'
        query {
          mangas {
            nodes { id title thumbnailUrl downloadCount inLibrary source { displayName } }
          }
        }
        GQL;

    private const MANGA_DETAIL_QUERY = <<<'GQL'
        query MangaDetail($id: Int!) {
          manga(id: $id) {
            id title author artist description genre status url realUrl
            thumbnailUrl downloadCount
            source { displayName name lang }
          }
        }
        GQL;

    private const CHAPTERS_QUERY = <<<'GQL'
        query DownloadedChapters($mangaId: Int!) {
          chapters(condition: {mangaId: $mangaId, isDownloaded: true}) {
            nodes { id name chapterNumber pageCount sourceOrder scanlator }
          }
        }
        GQL;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl,
    ) {
    }

    public function listDownloaded(): array
    {
        $nodes = $this->graphql(self::MANGA_LIST_QUERY)['mangas']['nodes'] ?? [];

        $downloaded = array_values(array_filter(
            $nodes,
            static fn (array $n) => (int) ($n['downloadCount'] ?? 0) > 0,
        ));
        usort(
            $downloaded,
            static fn (array $a, array $b) => strcasecmp((string) $a['title'], (string) $b['title']),
        );

        return array_map(
            fn (array $n) => new Manga(
                id: (int) $n['id'],
                title: (string) $n['title'],
                sourceName: $n['source']['displayName'] ?? null,
                downloadedChapters: (int) $n['downloadCount'],
            ),
            $downloaded,
        );
    }

    public function find(int $mangaId): Manga
    {
        $manga = $this->graphql(self::MANGA_DETAIL_QUERY, ['id' => $mangaId])['manga'] ?? null;
        if ($manga === null) {
            throw new SourceUnavailable("Suwayomi no conoce el manga con id {$mangaId}");
        }
        $source = $manga['source'] ?? [];

        return new Manga(
            id: (int) $manga['id'],
            title: (string) $manga['title'],
            author: $this->nullIfEmpty($manga['author'] ?? null),
            artist: $this->nullIfEmpty($manga['artist'] ?? null),
            description: $this->nullIfEmpty($manga['description'] ?? null),
            genres: array_values($manga['genre'] ?? []),
            status: $manga['status'] ?? null,
            realUrl: $manga['realUrl'] ?? null,
            sourceName: $source['displayName'] ?? null,
            language: $source['lang'] ?? null,
            mangadexId: $this->mangadexIdFromUrl($source['name'] ?? null, $manga['url'] ?? null),
            downloadedChapters: (int) ($manga['downloadCount'] ?? 0),
        );
    }

    public function downloadedChapters(int $mangaId): array
    {
        $nodes = $this->graphql(self::CHAPTERS_QUERY, ['mangaId' => $mangaId])['chapters']['nodes'] ?? [];
        usort(
            $nodes,
            static fn (array $a, array $b) => ((float) ($a['chapterNumber'] ?? 0)) <=> ((float) ($b['chapterNumber'] ?? 0)),
        );

        return array_map(
            static fn (array $n) => new Chapter(
                id: (int) $n['id'],
                name: (string) $n['name'],
                number: $n['chapterNumber'] === null ? null : (float) $n['chapterNumber'],
                pageCount: (int) $n['pageCount'],
                sourceOrder: (int) $n['sourceOrder'],
                scanlator: $n['scanlator'] ?? null,
            ),
            $nodes,
        );
    }

    public function pageBytes(int $mangaId, int $sourceOrder, int $pageIndex): array
    {
        return $this->binary("/api/v1/manga/{$mangaId}/chapter/{$sourceOrder}/page/{$pageIndex}");
    }

    public function thumbnailBytes(int $mangaId): array
    {
        return $this->binary("/api/v1/manga/{$mangaId}/thumbnail");
    }

    /**
     * Si la fuente es MangaDex, la url del manga trae directamente el UUID
     * (p.ej. "/manga/<uuid>/..."), lo que permite mapear a su API de
     * volúmenes y portadas sin pedirle nada al usuario.
     */
    private function mangadexIdFromUrl(?string $sourceName, ?string $url): ?string
    {
        if ($url === null || $sourceName === null || !str_contains(strtolower($sourceName), 'mangadex')) {
            return null;
        }
        foreach (explode('/', $url) as $part) {
            if (strlen($part) === 36 && substr_count($part, '-') === 4) {
                return $part;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function graphql(string $query, array $variables = []): array
    {
        $url = rtrim($this->baseUrl, '/') . '/api/graphql';
        // `(object)` y no el array a secas: un array PHP vacío se serializa
        // como `[]`, y el servidor GraphQL responde 500 porque `variables`
        // tiene que ser un objeto.
        $response = $this->http->postJson($url, [
            'query' => $query,
            'variables' => (object) $variables,
        ]);

        if ($response['status'] !== 200) {
            throw new SourceUnavailable(
                sprintf('Suwayomi respondió %d: %s', $response['status'], substr($response['body'], 0, 300)),
            );
        }

        $payload = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        if (!empty($payload['errors'])) {
            throw new SourceUnavailable(
                'Suwayomi devolvió errores GraphQL: ' . json_encode($payload['errors'], JSON_UNESCAPED_UNICODE),
            );
        }

        return $payload['data'] ?? [];
    }

    /**
     * El content-type importa: decide la extensión con la que la página entra
     * en el cbz, y las fuentes sirven jpeg, png o webp indistintamente.
     *
     * @return array{0: string, 1: string}
     */
    private function binary(string $path): array
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        $response = $this->http->get($url);
        if ($response['status'] !== 200) {
            throw new SourceUnavailable("Suwayomi respondió {$response['status']} para {$url}");
        }

        return [$response['body'], $response['headers']['content-type'] ?? 'image/jpeg'];
    }

    private function nullIfEmpty(?string $value): ?string
    {
        return ($value === null || $value === '') ? null : $value;
    }
}
