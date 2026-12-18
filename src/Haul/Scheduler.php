<?php

declare(strict_types=1);

namespace Seha\Haul;

use Seha\Data\Db;
use Seha\Data\Time;
use Seha\I18n;

/** Sends the jobs of contract/shift.toml when their slot comes; missed slots are not caught up. */
final class Scheduler
{
    /** @var array<string, ?\DateTimeImmutable>|null */
    private ?array $next = null;
    /** @var resource */
    private $log;

    public function __construct(private readonly Queue $q, mixed $log = null)
    {
        $this->log = $log ?? STDERR;
    }

    private static function duplicate(\Throwable $e): bool
    {
        $m = strtolower($e->getMessage());
        return str_contains($m, 'unique') || str_contains($m, 'duplicate') || str_contains($m, '23505');
    }

    public function tick(): int
    {
        $now = $this->q->now();
        if ($this->next === null) {
            $this->next = [];
            foreach ($this->q->set->shifts as $sh) {
                $this->next[$sh->name] = $sh->next($now);
            }
            return 0;
        }
        $sent = 0;
        foreach ($this->q->set->shifts as $sh) {
            $slot = $this->next[$sh->name];
            if ($slot === null || $now < $slot->getTimestamp()) {
                continue;
            }
            while (($n = $sh->next($slot->getTimestamp())) !== null && $n->getTimestamp() <= $now) {
                $slot = $n;
            }
            $this->next[$sh->name] = $sh->next($slot->getTimestamp());
            $id = $sh->name . '@' . gmdate('Y-m-d\TH:i:s\Z', $slot->getTimestamp());
            $claimed = true;
            $this->q->db()->transaction(function (Db $tx) use ($sh, $id, $slot, $now, &$claimed): void {
                try {
                    $tx->exec('INSERT INTO "seha_shift" ("id", "shift", "slot", "ran_at") VALUES (?, ?, ?, ?)',
                        [$id, $sh->name, Time::db($tx, (float) $slot->getTimestamp()), Time::db($tx, $now)]);
                } catch (\Throwable $e) {
                    if (self::duplicate($e)) {
                        $claimed = false;
                        return;
                    }
                    throw $e;
                }
                $this->q->send($sh->job, $sh->input, 0.0, $tx);
            });
            if ($claimed) {
                $sent++;
                fwrite($this->log, I18n::f("shift: %s sent %s for %s\n", $sh->name, $sh->job, Cron::label($slot)));
            }
        }
        return $sent;
    }

    /** @param (\Closure(): bool)|null $stop */
    public function runForever(float $poll = 5.0, ?\Closure $stop = null): void
    {
        while ($stop === null || !$stop()) {
            try {
                $this->tick();
            } catch (\Throwable $e) {
                fwrite($this->log, I18n::f("shift: %v\n", $e->getMessage()));
            }
            usleep((int) ($poll * 1e6));
        }
    }
}
