<?php

declare(strict_types=1);

namespace Seha\Haul;

use Seha\Schema\Schema;

/** One job of contract/jobs.toml; durations in seconds. */
final class Job
{
    public function __construct(
        public readonly string $name,
        public readonly string $queue,
        public readonly Schema $input,
        public readonly string $inputFile,
        public readonly float $timeout,
        public readonly int $attempts,
        public readonly float $backoff,
    ) {
    }
}
