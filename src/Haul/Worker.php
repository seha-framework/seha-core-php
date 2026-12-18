<?php

declare(strict_types=1);

namespace Seha\Haul;

use Seha\Data\Time;
use Seha\I18n;

/** Claims and runs jobs, one at a time. */
final class Worker
{
    public const STOPPED = 'worker stopped while running the job';

    /** @var array<string, callable(array): mixed> */
    private array $handlers = [];
    private string $id;
    /** @var resource */
    private $log;

    /** @param list<string> $queues */
    public function __construct(private readonly Queue $q, private readonly array $queues = [], mixed $log = null)
    {
        $this->log = $log ?? STDERR;
        $this->id = substr((string) gethostname(), 0, 40) . ':' . getmypid();
    }

    public function handle(string $name, callable $fn): void
    {
        if (!isset($this->q->set->jobs[$name])) {
            throw new HaulError(I18n::f('unknown job %q (declare it in contract/jobs.toml)', $name));
        }
        if (isset($this->handlers[$name])) {
            throw new HaulError(I18n::f('job %q has two handlers', $name));
        }
        $this->handlers[$name] = $fn;
    }

    /** Registers every file of $dir returning ['job' => name, 'handle' => callable]. */
    public function load(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = glob("$dir/*.php") ?: [];
        sort($files);
        foreach ($files as $f) {
            $def = (static fn(string $p): mixed => require $p)($f);
            if (!is_array($def) || !is_string($def['job'] ?? null) || !is_callable($def['handle'] ?? null)) {
                throw new HaulError(basename($f) . ": must return ['job' => name, 'handle' => callable]");
            }
            $this->handle($def['job'], $def['handle']);
        }
    }

    /** @return list<string> */
    public function queues(): array
    {
        if ($this->queues !== []) {
            return $this->queues;
        }
        $q = array_values(array_unique(array_map(static fn(Job $j) => $j->queue, $this->q->set->jobs)));
        sort($q);
        return $q;
    }

    public function check(): void
    {
        $serve = array_flip($this->queues());
        $errs = [];
        foreach ($this->q->set->names() as $n) {
            if (isset($serve[$this->q->set->jobs[$n]->queue]) && !isset($this->handlers[$n])) {
                $errs[] = I18n::f('job %s has no handler', $n);
            }
        }
        if ($errs !== []) {
            throw new HaulError(implode("\n", $errs));
        }
    }

    private function say(string $msg): void
    {
        fwrite($this->log, $msg);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: int}> */
    public function claim(int $n): array
    {
        $db = $this->q->db();
        $now = $this->q->now();
        $out = [];
        foreach ($this->queues() as $queue) {
            $rows = $db->select('SELECT "id", "job", "input", "attempts" FROM "seha_haul" WHERE "status" = ? AND "queue" = ?'
                . ' AND "run_at" <= ? ORDER BY "run_at", "id" LIMIT ?', ['ready', $queue, Time::db($db, $now), $n - count($out)]);
            foreach ($rows as $r) {
                $j = $this->q->set->jobs[$r['job']] ?? null;
                if ($j === null) {
                    continue;
                }
                $k = $db->exec('UPDATE "seha_haul" SET "status" = ?, "attempts" = "attempts" + 1, "locked_by" = ?, "locked_until" = ?,'
                    . ' "updated_at" = ? WHERE "id" = ? AND "status" = ?',
                    ['running', $this->id, Time::db($db, $now + $j->timeout + 30), Time::db($db, $now), $r['id'], 'ready']);
                if ($k === 1) {
                    $out[] = [(string) $r['id'], (string) $r['job'], (string) $r['input'], (int) $r['attempts'] + 1];
                }
            }
            if (count($out) >= $n) {
                break;
            }
        }
        return $out;
    }

    /** @param array{0: string, 1: string, 2: string, 3: int} $c */
    public function run(array $c): void
    {
        [$id, $name, $body, $attempt] = $c;
        $j = $this->q->set->jobs[$name];
        $start = microtime(true);
        $err = null;
        try {
            ($this->handlers[$name])(json_decode($body, true, 64, JSON_THROW_ON_ERROR));
            if (microtime(true) - $start > $j->timeout) {
                $err = 'context deadline exceeded';
            }
        } catch (\Throwable $e) {
            $err = $e->getMessage() !== '' ? $e->getMessage() : $e::class;
        }
        $db = $this->q->db();
        $now = $this->q->now();
        try {
            if ($err === null) {
                $db->exec('DELETE FROM "seha_haul" WHERE "id" = ? AND "locked_by" = ?', [$id, $this->id]);
                $this->say(I18n::f("haul: %s %s done in %s\n", $name, $id, Set::goDuration(round((microtime(true) - $start) * 1000) / 1000)));
                return;
            }
            $msg = mb_substr($err, 0, 1000);
            if ($attempt >= $j->attempts) {
                $db->exec('UPDATE "seha_haul" SET "status" = ?, "last_error" = ?, "locked_by" = NULL, "locked_until" = NULL,'
                    . ' "updated_at" = ? WHERE "id" = ? AND "locked_by" = ?', ['failed', $msg, Time::db($db, $now), $id, $this->id]);
                $this->say(I18n::f("haul: %s %s failed after %d attempts: %s\n", $name, $id, $attempt, $msg));
            } else {
                $wait = min($j->backoff * (2 ** min($attempt - 1, 20)), 3600.0);
                $db->exec('UPDATE "seha_haul" SET "status" = ?, "last_error" = ?, "locked_by" = NULL, "locked_until" = NULL,'
                    . ' "run_at" = ?, "updated_at" = ? WHERE "id" = ? AND "locked_by" = ?',
                    ['ready', $msg, Time::db($db, $now + $wait), Time::db($db, $now), $id, $this->id]);
                $this->say(I18n::f("haul: %s %s attempt %d failed, retry in %s: %s\n", $name, $id, $attempt, Set::goDuration($wait), $msg));
            }
        } catch (\Throwable $e) {
            $this->say(I18n::f("haul: %v\n", $e->getMessage()));
        }
    }

    public function reap(): void
    {
        $db = $this->q->db();
        $now = Time::db($db, $this->q->now());
        $db->exec('UPDATE "seha_haul" SET "status" = ?, "last_error" = ?, "locked_by" = NULL, "locked_until" = NULL, "updated_at" = ?'
            . ' WHERE "status" = ? AND "locked_until" < ? AND "attempts" >= "max_attempts"', ['failed', self::STOPPED, $now, 'running', $now]);
        $db->exec('UPDATE "seha_haul" SET "status" = ?, "last_error" = ?, "locked_by" = NULL, "locked_until" = NULL, "updated_at" = ?'
            . ' WHERE "status" = ? AND "locked_until" < ?', ['ready', self::STOPPED, $now, 'running', $now]);
    }

    public function runOnce(): int
    {
        $this->check();
        $n = 0;
        while (($jobs = $this->claim(16)) !== []) {
            foreach ($jobs as $c) {
                $this->run($c);
                $n++;
            }
        }
        return $n;
    }

    /** @param (\Closure(): bool)|null $stop */
    public function runForever(float $poll = 1.0, ?\Closure $stop = null): void
    {
        $this->check();
        while ($stop === null || !$stop()) {
            try {
                $this->reap();
                while (($jobs = $this->claim(1)) !== []) {
                    $this->run($jobs[0]);
                }
            } catch (\Throwable $e) {
                $this->say(I18n::f("haul: %v\n", $e->getMessage()));
            }
            usleep((int) ($poll * 1e6));
        }
    }
}
