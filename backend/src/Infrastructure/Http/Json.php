<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http;

use Psr\Http\Message\ResponseInterface as Response;

final class Json
{
    /**
     * @param array<string, mixed>|list<mixed> $payload
     */
    public static function write(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    }

    public static function error(Response $response, string $detail, int $status): Response
    {
        // La clave se llama `detail` para que el frontend trate igual los
        // errores propios y los que genera el framework.
        return self::write($response, ['detail' => $detail], $status);
    }
}
