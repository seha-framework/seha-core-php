<?php

declare(strict_types=1);

namespace Seha\Haul;

/** One scheduled task of contract/shift.toml. */
final class Shift
{
    public function __construct(
        public readonly string $name,
        public readonly string $every,
        public readonly \DateTimeZone $zone,
        public readonly string $job,
        public readonly array $input,
        private readonly Cron $cron,
    ) {
    }

    /** The first minute strictly after the UTC instant $after, in the shift's zone. */
    public function next(float $after): ?\DateTimeImmutable
    {
        return $this->cron->next($this->zone, $after);
    }
}
