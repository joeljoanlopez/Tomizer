<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

enum JobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Success = 'success';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Success, self::Failed, self::Cancelled], true);
    }
}
