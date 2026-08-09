<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Tomizer\Domain\Port\JobRepository;
use Tomizer\Infrastructure\Http\Json;
use Tomizer\Infrastructure\Logging\FileJobLog;
use Tomizer\Infrastructure\Settings;

final class JobController
{
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly Settings $settings,
    ) {
    }

    public function list(Request $request, Response $response): Response
    {
        return Json::write($response, array_map(
            static fn ($job) => $job->toArray(),
            $this->jobs->recent(),
        ));
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        $job = $this->jobs->find((string) $args['id']);

        return $job === null
            ? Json::error($response, 'job no encontrado', 404)
            : Json::write($response, $job->toArray());
    }

    public function log(Request $request, Response $response, array $args): Response
    {
        $path = FileJobLog::pathFor($this->settings->jobLogsDir(), (string) $args['id']);
        $text = is_file($path) ? (string) file_get_contents($path) : '';

        $tail = (int) ($request->getQueryParams()['tail'] ?? 1000);
        if ($tail > 0) {
            $lines = explode("\n", rtrim($text, "\n"));
            $text = implode("\n", array_slice($lines, -$tail));
        }

        $response->getBody()->write($text);

        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Log en vivo por Server-Sent Events.
     *
     * SSE y no WebSocket porque el flujo es de una sola dirección y PHP-FPM lo
     * sirve sin necesidad de un proceso servidor aparte. El cliente reconecta
     * solo, y como el fichero de log es la fuente de verdad, al reconectar
     * recibe todo lo anterior sin buffers compartidos entre procesos.
     */
    public function stream(Request $request, Response $response, array $args): Response
    {
        $jobId = (string) $args['id'];
        $job = $this->jobs->find($jobId);
        if ($job === null) {
            return Json::error($response, 'job no encontrado', 404);
        }

        $path = FileJobLog::pathFor($this->settings->jobLogsDir(), $jobId);

        // Sin buffers por medio: cualquier capa que acumule salida convierte
        // el "log en vivo" en un volcado al final.
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        set_time_limit(0);
        ignore_user_abort(false);

        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');

        $handle = is_file($path) ? fopen($path, 'r') : null;
        $offset = 0;
        $idleTicks = 0;

        while (true) {
            if ($handle === null && is_file($path)) {
                $handle = fopen($path, 'r');
            }

            $emitted = false;
            if ($handle !== null) {
                fseek($handle, $offset);
                while (($line = fgets($handle)) !== false) {
                    $offset = ftell($handle) ?: $offset;
                    $this->emit('log', ['line' => rtrim($line, "\n")]);
                    $emitted = true;
                }
            }

            $current = $this->jobs->find($jobId);
            if ($current !== null && $current->status->isTerminal()) {
                $this->emit('status', ['status' => $current->status->value]);
                break;
            }

            if (connection_aborted() === 1) {
                break;
            }

            // Ping periódico: detecta clientes y proxies muertos, y evita que
            // nginx corte la conexión por inactividad.
            $idleTicks = $emitted ? 0 : $idleTicks + 1;
            if ($idleTicks >= 30) {
                $this->emit('ping', []);
                $idleTicks = 0;
            }

            usleep(500_000);
        }

        if ($handle !== null) {
            fclose($handle);
        }

        // La respuesta ya se ha escrito a mano; Slim no debe añadir nada.
        return $response->withStatus(200);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function emit(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
    }
}
