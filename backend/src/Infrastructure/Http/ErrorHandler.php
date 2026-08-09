<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Exception\SourceUnavailable;

/**
 * Traduce las excepciones de dominio a códigos HTTP.
 *
 * La distinción importa para el frontend: un 400 es algo que el usuario puede
 * arreglar (un rango mal escrito, una fuente sin datos para ese título) y un
 * 502 es que una API de terceros está caída, donde lo único que cabe es
 * reintentar.
 */
final class ErrorHandler
{
    public function __construct(private readonly ResponseFactoryInterface $responseFactory)
    {
    }

    public function __invoke(
        Request $request,
        \Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): Response {
        $response = $this->responseFactory->createResponse();

        [$status, $detail] = match (true) {
            $exception instanceof InvalidVolumeMap => [400, $exception->getMessage()],
            $exception instanceof SourceUnavailable => [502, $exception->getMessage()],
            $exception instanceof HttpNotFoundException => [404, 'Ruta no encontrada'],
            default => [500, $displayErrorDetails ? $exception->getMessage() : 'Error interno'],
        };

        if ($status >= 500) {
            error_log(sprintf('[tomizer] %s: %s', $exception::class, $exception->getMessage()));
        }

        return Json::error($response, $detail, $status);
    }
}
