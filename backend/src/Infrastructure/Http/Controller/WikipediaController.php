<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Tomizer\Infrastructure\Http\Json;
use Tomizer\Infrastructure\Wikipedia\MediaWikiClient;

final class WikipediaController
{
    public function __construct(private readonly MediaWikiClient $client)
    {
    }

    /**
     * Artículos de Wikipedia que traen índice de capítulos por tomo.
     */
    public function search(Request $request, Response $response): Response
    {
        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        if (mb_strlen($query) < 2) {
            return Json::write($response, ['results' => []]);
        }

        return Json::write($response, ['results' => $this->client->search($query)]);
    }
}
