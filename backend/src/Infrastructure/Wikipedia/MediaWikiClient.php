<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Wikipedia;

use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Infrastructure\Http\HttpClient;

/**
 * Cliente de la API de MediaWiki.
 *
 * Wikipedia responde 429 en cuanto se le encadenan varias peticiones seguidas
 * (comprobado: a la sexta consecutiva). Un artículo de serie larga necesita
 * 1 + N llamadas, así que hace falta espaciarlas y reintentar. La caché en
 * disco evita además repetir la descarga entre la vista previa y el
 * empaquetado, que son procesos distintos (HTTP y worker) y no comparten
 * memoria.
 */
final class MediaWikiClient
{
    private const MIN_INTERVAL_MICROSECONDS = 600_000;
    private const MAX_RETRIES = 3;
    private const CACHE_TTL_SECONDS = 900;

    private float $lastRequestAt = 0.0;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $apiUrl,
        private readonly string $cacheDir,
    ) {
    }

    public function wikitext(string $page): string
    {
        $payload = $this->call([
            'action' => 'parse',
            'page' => $page,
            'prop' => 'wikitext',
            'redirects' => 1,
        ]);

        $wikitext = $payload['parse']['wikitext'] ?? null;
        if (!is_string($wikitext)) {
            throw new SourceUnavailable(sprintf('El artículo %s no existe en Wikipedia', var_export($page, true)));
        }

        return $wikitext;
    }

    /**
     * @return list<array{page: string, url: string, snippet: string}>
     */
    public function search(string $query, int $limit = 10): array
    {
        // `insource:/ChapterList/` filtra los artículos que traen índice de
        // capítulos por tomo. Sin él salen también las listas que solo tienen
        // fechas e ISBN de cada tomo, que no sirven para mapear.
        $payload = $this->call([
            'action' => 'query',
            'list' => 'search',
            'srsearch' => "insource:/ChapterList/ {$query}",
            'srnamespace' => 0,
            'srlimit' => $limit,
            'srprop' => 'snippet',
        ]);

        return array_map(
            fn (array $hit) => [
                'page' => (string) $hit['title'],
                'url' => $this->pageUrl((string) $hit['title']),
                // El snippet viene con <span class="searchmatch"> alrededor de
                // los términos; el frontend lo pinta como texto plano.
                'snippet' => trim((string) preg_replace('#<[^>]+>#', '', $hit['snippet'] ?? '')),
            ],
            $payload['query']['search'] ?? [],
        );
    }

    public function pageUrl(string $title): string
    {
        return 'https://en.wikipedia.org/wiki/' . str_replace('%2F', '/', rawurlencode(str_replace(' ', '_', $title)));
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function call(array $params): array
    {
        $params = [...$params, 'format' => 'json', 'formatversion' => '2'];
        $cacheKey = 'mw_' . sha1(json_encode($params, JSON_THROW_ON_ERROR));

        $cached = $this->readCache($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $lastError = '';
        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            $this->throttle();
            $response = $this->http->get($this->apiUrl, $params, 15);

            if ($response['status'] === 429) {
                // Respetar Retry-After si viene; si no, retroceso exponencial.
                $retryAfter = (float) ($response['headers']['retry-after'] ?? 0);
                usleep((int) (max($retryAfter, 1.5 * ($attempt + 1)) * 1_000_000));
                $lastError = '429 (demasiadas peticiones)';
                continue;
            }
            if ($response['status'] !== 200) {
                throw new SourceUnavailable(sprintf(
                    'La API de Wikipedia respondió %d: %s',
                    $response['status'],
                    substr($response['body'], 0, 200),
                ));
            }

            $payload = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
            if (isset($payload['error'])) {
                throw new SourceUnavailable(
                    'La API de Wikipedia devolvió error: ' . ($payload['error']['info'] ?? 'desconocido'),
                );
            }

            $this->writeCache($cacheKey, $payload);

            return $payload;
        }

        throw new SourceUnavailable(
            "La API de Wikipedia sigue rechazando la petición tras " . self::MAX_RETRIES . " intentos: {$lastError}",
        );
    }

    private function throttle(): void
    {
        $elapsed = (microtime(true) - $this->lastRequestAt) * 1_000_000;
        if ($elapsed < self::MIN_INTERVAL_MICROSECONDS) {
            usleep((int) (self::MIN_INTERVAL_MICROSECONDS - $elapsed));
        }
        $this->lastRequestAt = microtime(true);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCache(string $key): ?array
    {
        $path = $this->cachePath($key);
        if (!is_file($path) || (time() - (int) filemtime($path)) > self::CACHE_TTL_SECONDS) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeCache(string $key, array $payload): void
    {
        $path = $this->cachePath($key);
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0o775, true);
        }
        // Escritura atómica: dos procesos (HTTP y worker) pueden cachear a la
        // vez y un lector no debe ver medio fichero.
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($payload, JSON_THROW_ON_ERROR)) !== false) {
            @rename($tmp, $path);
        }
    }

    private function cachePath(string $key): string
    {
        return rtrim($this->cacheDir, '/') . '/wikipedia/' . $key . '.json';
    }
}
