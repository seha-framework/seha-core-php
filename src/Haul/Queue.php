<?php

declare(strict_types=1);

namespace Seha\Haul;

use Seha\Data\Db;
use Seha\Data\Time;
use Seha\I18n;

/** Sends jobs and manages failed ones. */
final class Queue
{
    public const STRATUM = <<<'TOML'
description = "Background jobs and scheduled tasks"
reversible  = true

[[op]]
create_table = "seha_haul"
columns = [
  { name = "id",           type = "uuid",      primary = true },
  { name = "queue",        type = "string",    length = 64 },
  { name = "job",          type = "string",    length = 200 },
  { name = "input",        type = "text" },
  { name = "attempts",     type = "integer",   default = 0 },
  { name = "max_attempts", type = "integer" },
  { name = "status",       type = "string",    length = 16 },
  { name = "run_at",       type = "timestamp" },
  { name = "locked_by",    type = "string",    length = 64, nullable = true },
  { name = "locked_until", type = "timestamp", nullable = true },
  { name = "last_error",   type = "text",      nullable = true },
  { name = "created_at",   type = "timestamp" },
  { name = "updated_at",   type = "timestamp" },
]

[[op]]
create_index = "seha_haul_ready_idx"
table = "seha_haul"
keys = ["status", "queue", "run_at"]

[[op]]
create_table = "seha_shift"
columns = [
  { name = "id",     type = "string",    length = 255, primary = true },
  { name = "shift",  type = "string",    length = 200 },
  { name = "slot",   type = "timestamp" },
  { name = "ran_at", type = "timestamp" },
]

TOML;

    /** @var array<string, self> */
    private static array $byRoot = [];

    /** @param (\Closure(): float)|null $clock */
    public function __construct(private readonly ?Db $db, public readonly Set $set, private readonly ?\Closure $clock = null)
    {
    }

    public static function open(string $root, ?Db $db = null): self
    {
        return new self($db, Set::load($root));
    }

    /** Queues a job of the project in the current directory (declarations read once). */
    public static function dispatch(string $name, array $input, float $delay = 0.0, ?Db $db = null): string
    {
        $root = (string) getcwd();
        self::$byRoot[$root] ??= new self(null, Set::load($root));
        return self::$byRoot[$root]->send($name, $input, $delay, $db);
    }

    public function db(): Db
    {
        return $this->db ?? Db::shared();
    }

    public function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }

    public static function newId(float $now): string
    {
        $b = substr(pack('J', (int) floor($now * 1000)), 2) . random_bytes(10);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x70);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /** @return array{0: Job, 1: string} */
    private function encode(string $name, array $input): array
    {
        $j = $this->set->jobs[$name] ?? null;
        if ($j === null) {
            throw new HaulError(I18n::f('unknown job %q', $name));
        }
        [$norm, $errs] = $j->input->validate(Set::json($input));
        if ($errs !== null) {
            throw new InvalidInput(I18n::f('job %s: %s %s', $name, $errs[0]['path'], $errs[0]['rule']));
        }
        return [$j, json_encode(self::sorted($norm), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    private static function sorted(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            $a = get_object_vars($v);
            ksort($a, SORT_STRING);
            $o = new \stdClass();
            foreach ($a as $k => $x) {
                $o->{$k} = self::sorted($x);
            }
            return $o;
        }
        return is_array($v) ? array_map(self::sorted(...), $v) : $v;
    }

    /** Queues a job; with $db inside a transaction the job exists only after the commit. */
    public function send(string $name, array $input, float $delay = 0.0, ?Db $db = null): string
    {
        if ($delay < 0) {
            throw new HaulError('negative delay');
        }
        [$j, $body] = $this->encode($name, $input);
        $x = $db ?? $this->db();
        $now = $this->now();
        $id = self::newId($now);
        $x->exec('INSERT INTO "seha_haul" ("id", "queue", "job", "input", "attempts", "max_attempts", "status", "run_at", "created_at", "updated_at")'
            . ' VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?)',
            [$id, $j->queue, $j->name, $body, $j->attempts, 'ready', Time::db($x, $now + $delay), Time::db($x, $now), Time::db($x, $now)]);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function failed(int $limit = 100): array
    {
        return $this->db()->select('SELECT "id", "job", "queue", "attempts", "last_error", "updated_at" FROM "seha_haul"'
            . ' WHERE "status" = ? ORDER BY "updated_at" DESC LIMIT ?', ['failed', $limit]);
    }

    /** Puts a failed job back in the queue with fresh attempts; '' retries all. */
    public function retry(string $id = ''): int
    {
        $db = $this->db();
        $now = Time::db($db, $this->now());
        $sql = 'UPDATE "seha_haul" SET "status" = ?, "attempts" = 0, "run_at" = ?, "updated_at" = ? WHERE "status" = ?';
        $args = ['ready', $now, $now, 'failed'];
        if ($id !== '') {
            $sql .= ' AND "id" = ?';
            $args[] = $id;
        }
        return $db->exec($sql, $args);
    }
}
