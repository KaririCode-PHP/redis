<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Contract\Resilience\RetryPolicy;
use Throwable;

/**
 * A retry policy that answers the same for every failure and records the
 * attempt of each question, so a test sees what the client asked.
 */
final class RecordingRetryPolicy implements RetryPolicy
{
    /** @var list<int> the attempt of each question, in order */
    public array $attempts = [];

    public function __construct(
        private readonly bool $retry = true,
        private readonly int $delayMs = 0,
    ) {}

    #[\Override]
    public function shouldRetry(Throwable $error, int $attempt): bool
    {
        $this->attempts[] = $attempt;

        return $this->retry;
    }

    #[\Override]
    public function delayMilliseconds(Throwable $error, int $attempt): int
    {
        return $this->delayMs;
    }
}
