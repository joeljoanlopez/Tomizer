<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

final class Job
{
    /**
     * @param array<string, mixed> $options
     * @param list<string> $outputPaths
     */
    public function __construct(
        public readonly string $id,
        public readonly JobKind $kind,
        public readonly JobStatus $status,
        public readonly string $title,
        public readonly array $options,
        public readonly string $createdAt,
        public readonly ?string $startedAt = null,
        public readonly ?string $finishedAt = null,
        public readonly ?string $errorMessage = null,
        public readonly array $outputPaths = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'title' => $this->title,
            'options' => $this->options,
            'created_at' => $this->createdAt,
            'started_at' => $this->startedAt,
            'finished_at' => $this->finishedAt,
            'error_message' => $this->errorMessage,
            'output_paths' => $this->outputPaths,
        ];
    }
}
