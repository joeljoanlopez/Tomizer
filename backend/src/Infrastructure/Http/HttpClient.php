<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http;

use Tomizer\Domain\Exception\SourceUnavailable;

/**
 * Cliente HTTP mínimo sobre cURL.
 *
 * Sin Guzzle a propósito: el backend tiene un límite de memoria ajustado y
 * aquí solo hacen falta GET y POST con timeout. Todo lo que sale de aquí se
 * traduce a `SourceUnavailable`, así que los adaptadores de arriba no tratan
 * con errores de cURL.
 */
final class HttpClient
{
    public function __construct(
        private readonly string $userAgent,
        private readonly int $timeoutSeconds = 20,
    ) {
    }

    /**
     * @param array<string, scalar|list<scalar>> $query
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function get(string $url, array $query = [], int $timeout = 0): array
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . $this->buildQuery($query);
        }

        return $this->request('GET', $url, null, [], $timeout);
    }

    /**
     * @param array<string, mixed> $json puede contener objetos, que se serializan tal cual
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function postJson(string $url, array $json, int $timeout = 0): array
    {
        return $this->request(
            'POST',
            $url,
            json_encode($json, JSON_THROW_ON_ERROR),
            ['Content-Type: application/json'],
            $timeout,
        );
    }

    /**
     * Construye la query preservando los `[]` repetidos que usan las APIs de
     * MangaDex y MediaWiki (`manga[]=x&includes[]=y`). `http_build_query`
     * los numeraría (`manga[0]=`), que MangaDex rechaza.
     *
     * @param array<string, scalar|list<scalar>> $query
     */
    private function buildQuery(array $query): string
    {
        $parts = [];
        foreach ($query as $key => $value) {
            foreach ((array) $value as $item) {
                $parts[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $item);
            }
        }

        return implode('&', $parts);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function request(string $method, string $url, ?string $body, array $headers, int $timeout): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new SourceUnavailable("No se pudo iniciar la petición a {$url}");
        }

        $responseHeaders = [];
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => $timeout > 0 ? $timeout : $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($_, string $header) use (&$responseHeaders): int {
                $length = strlen($header);
                $pair = explode(':', $header, 2);
                if (count($pair) === 2) {
                    $responseHeaders[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return $length;
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($response === false) {
            throw new SourceUnavailable("No se pudo contactar con {$url}: {$error}");
        }

        return ['status' => $status, 'body' => (string) $response, 'headers' => $responseHeaders];
    }
}
