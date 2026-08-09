<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

use Tomizer\Domain\Model\Job;
use Tomizer\Domain\Model\JobKind;
use Tomizer\Domain\Model\JobStatus;

interface JobRepository
{
    /**
     * @param array<string, mixed> $options
     */
    public function create(JobKind $kind, string $title, array $options): Job;

    public function find(string $jobId): ?Job;

    /**
     * @return list<Job>
     */
    public function recent(int $limit = 100): array;

    public function nextQueued(): ?Job;

    public function markStarted(string $jobId): void;

    /**
     * @param list<string> $outputPaths
     */
    public function markFinished(
        string $jobId,
        JobStatus $status,
        ?string $errorMessage = null,
        array $outputPaths = [],
    ): void;

    /**
     * Marca como fallidos los jobs que quedaran en marcha tras un reinicio.
     * Sin esto se quedarían colgados en `running` para siempre.
     */
    public function reconcileInterrupted(): int;
}
