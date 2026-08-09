<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

/**
 * Salida de progreso de un job.
 *
 * Puerto secundario para que los casos de uso puedan narrar lo que hacen sin
 * saber si eso acaba en un fichero, en un stream SSE o en la nada (tests).
 */
interface JobLog
{
    public function write(string $line): void;
}
