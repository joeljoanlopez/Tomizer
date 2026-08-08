<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Logging;

use Tomizer\Domain\Port\JobLog;

/**
 * Log de job en un fichero por job.
 *
 * El fichero es también el canal de streaming: el endpoint SSE hace tail sobre
 * él. Así el log en vivo y el histórico son literalmente el mismo dato, y un
 * cliente que se conecta a mitad ve todo lo anterior sin ningún buffer en
 * memoria compartida entre procesos.
 */
final class FileJobLog implements JobLog
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $path)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0o775, true);
        }
    }

    public static function pathFor(string $logsDir, string $jobId): string
    {
        return rtrim($logsDir, '/') . '/' . $jobId . '.log';
    }

    public function write(string $line): void
    {
        if ($this->handle === null) {
            $handle = @fopen($this->path, 'a');
            if ($handle === false) {
                return;
            }
            $this->handle = $handle;
        }

        fwrite($this->handle, $line . "\n");
        // Sin flush explícito el SSE no vería nada hasta que se llenara el
        // buffer, y un empaquetado largo parecería colgado.
        fflush($this->handle);
    }

    public function __destruct()
    {
        if ($this->handle !== null) {
            fclose($this->handle);
        }
    }
}
