<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Infrastructure\Http\Json;
use Tomizer\Infrastructure\MangaDex\MangaDexClient;

final class LibraryController
{
    public function __construct(
        private readonly MangaLibrary $library,
        private readonly MangaDexClient $mangadex,
    ) {
    }

    public function list(Request $request, Response $response): Response
    {
        $manga = array_map(
            static fn ($m) => [
                'id' => $m->id,
                'title' => $m->title,
                // Ruta propia de tomizer: el navegador del usuario no puede
                // resolver el hostname interno de la red de Docker, así que
                // nunca se le da la URL del servidor de descargas tal cual.
                'thumbnail_url' => "/api/library/manga/{$m->id}/thumbnail",
                'downloaded_chapters' => $m->downloadedChapters,
                'source' => $m->sourceName,
            ],
            $this->library->listDownloaded(),
        );

        return Json::write($response, ['manga' => $manga]);
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        $manga = $this->library->find((int) $args['id']);

        return Json::write($response, [
            'id' => $manga->id,
            'title' => $manga->title,
            'author' => $manga->author,
            'artist' => $manga->artist,
            'description' => $manga->description,
            'genres' => $manga->genres,
            'status' => $manga->status,
            'real_url' => $manga->realUrl,
            'source' => $manga->sourceName,
            'language' => $manga->language,
            'mangadex_id' => $manga->mangadexId,
            'downloaded_chapters' => $manga->downloadedChapters,
            'thumbnail_url' => "/api/library/manga/{$manga->id}/thumbnail",
        ]);
    }

    public function chapters(Request $request, Response $response, array $args): Response
    {
        $chapters = array_map(
            static fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'chapter_number' => $c->number,
                'page_count' => $c->pageCount,
                'source_order' => $c->sourceOrder,
                'scanlator' => $c->scanlator,
            ],
            $this->library->downloadedChapters((int) $args['id']),
        );

        return Json::write($response, ['chapters' => $chapters]);
    }

    /**
     * Proxy de la portada, por la misma razón que `thumbnail_url` es una ruta
     * propia: el navegador está fuera de la red de Docker.
     */
    public function thumbnail(Request $request, Response $response, array $args): Response
    {
        [$data, $contentType] = $this->library->thumbnailBytes((int) $args['id']);
        $response->getBody()->write($data);

        return $response
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }

    public function searchMangaDex(Request $request, Response $response): Response
    {
        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        if (mb_strlen($query) < 2) {
            return Json::write($response, ['results' => []]);
        }

        return Json::write($response, ['results' => $this->mangadex->search($query)]);
    }
}
