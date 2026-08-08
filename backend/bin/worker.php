<?php

declare(strict_types=1);

use Tomizer\Domain\Model\JobStatus;
use Tomizer\Infrastructure\Container;
use Tomizer\Infrastructure\Logging\FileJobLog;
use Tomizer\Infrastructure\Settings;

require __DIR__ . '/../vendor/autoload.php';

/**
 * Worker de jobs: un proceso aparte del servidor HTTP.
 *
 * Un solo job a la vez, a propósito: empaquetar satura la red contra el
 * servidor de descargas y no gana nada por paralelizar, mientras que dos jobs
 * escribiendo en el mismo directorio de salida sí pueden pisarse.
 *
 * Va en su propio contenedor porque un empaquetado dura horas y no puede
 * depender del ciclo de vida de una petición PHP-FPM.
 */

const POLL_INTERVAL_SECONDS = 2;

$settings = Settings::fromEnvironment();
$container = new Container($settings);
$jobs = $container->jobs();
$runJob = $container->runJob();

$running = true;
// SIGTERM es lo que manda `docker stop`: se termina el job en curso antes de
// salir, en vez de dejar un cbz a medias.
foreach ([SIGTERM, SIGINT] as $signal) {
    pcntl_signal($signal, static function () use (&$running): void {
        fwrite(STDERR, "[worker] señal recibida, saliendo tras el job actual\n");
        $running = false;
    });
}

$reconciled = $jobs->reconcileInterrupted();
if ($reconciled > 0) {
    fwrite(STDERR, "[worker] {$reconciled} job(s) interrumpidos marcados como fallidos\n");
}

fwrite(STDERR, "[worker] en marcha\n");

while ($running) {
    pcntl_signal_dispatch();

    $job = $jobs->nextQueued();
    if ($job === null) {
        sleep(POLL_INTERVAL_SECONDS);
        continue;
    }

    fwrite(STDERR, "[worker] ejecutando job {$job->id} ({$job->kind->value})\n");
    $log = new FileJobLog(FileJobLog::pathFor($settings->jobLogsDir(), $job->id));

    try {
        $runJob($job, $log);
    } catch (\Throwable $e) {
        // Red de seguridad: `RunJob` ya captura lo suyo, pero si fallara algo
        // fuera de su try el job se quedaría en `running` para siempre.
        fwrite(STDERR, "[worker] job {$job->id} falló de forma inesperada: {$e->getMessage()}\n");
        $log->write('ERROR: ' . $e->getMessage());
        $jobs->markFinished($job->id, JobStatus::Failed, $e->getMessage());
    }
}

fwrite(STDERR, "[worker] parado\n");
