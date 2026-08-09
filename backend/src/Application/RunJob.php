<?php

declare(strict_types=1);

namespace Tomizer\Application;

use Tomizer\Domain\Model\Job;
use Tomizer\Domain\Model\JobKind;
use Tomizer\Domain\Model\JobStatus;
use Tomizer\Domain\Port\JobLog;
use Tomizer\Domain\Port\JobRepository;

/**
 * Ejecuta un job encolado y deja su estado consistente pase lo que pase.
 *
 * Es el único sitio que decide qué caso de uso corresponde a cada tipo de job,
 * de modo que añadir un tipo nuevo no obliga a tocar el bucle del worker.
 */
final class RunJob
{
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly BundleVolumes $bundleVolumes,
        private readonly RefreshCovers $refreshCovers,
    ) {
    }

    public function __invoke(Job $job, JobLog $log): void
    {
        $this->jobs->markStarted($job->id);
        $request = BundleRequest::fromOptions($job->options);

        try {
            $result = match ($job->kind) {
                JobKind::Bundle => ($this->bundleVolumes)($request, $log),
                JobKind::Covers => ($this->refreshCovers)($request, $log),
            };
        } catch (\Throwable $e) {
            $log->write('ERROR: ' . $e->getMessage());
            $this->jobs->markFinished($job->id, JobStatus::Failed, $e->getMessage());

            return;
        }

        $outputs = array_values(array_filter(array_column($result['volumes'], 'output')));

        if ($job->kind === JobKind::Covers) {
            $updated = count(array_filter(
                $result['volumes'],
                static fn (array $v) => ($v['status'] ?? null) === 'ok',
            ));
            $log->write(sprintf(
                'Listo: %d de %d volumen(es) con portada nueva.',
                $updated,
                count($result['volumes']),
            ));
        } else {
            $log->write(sprintf('Listo: %d volumen(es) generado(s).', count($outputs)));
        }

        $this->jobs->markFinished($job->id, JobStatus::Success, null, $outputs);
    }
}
