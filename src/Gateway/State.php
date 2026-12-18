<?php

declare(strict_types=1);

namespace Seha\Gateway;

/**
 * Rate counters and login lockouts, shared by every PHP worker of the gateway
 * through a SQLite file under var/run (or memory in tests). Fixed windows.
 */
final class State
{
    private const LOCK_FREE = 5;
    private const LOCK_MAX = 900;
    private const LOCK_FORGET = 3600;

    private \PDO $pdo;

    public function __construct(string $path)
    {
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0o700, true) && !is_dir($dir)) {
                throw new \RuntimeException("cannot create $dir");
            }
        }
        $this->pdo = new \PDO('sqlite:' . $path);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA busy_timeout = 2000');
        if ($path !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            @chmod($path, 0o600);
        }
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS hits (k TEXT PRIMARY KEY, win INTEGER NOT NULL, n INTEGER NOT NULL)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS locks (k TEXT PRIMARY KEY, fails INTEGER NOT NULL, seen REAL NOT NULL, until REAL NOT NULL)');
    }

    /** @return array{allowed: bool, remaining: int, reset: int, retry: int} */
    public function hit(string $key, Rate $rate, float $now): array
    {
        $win = intdiv((int) $now, $rate->period) * $rate->period;
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $st = $this->pdo->prepare('SELECT win, n FROM hits WHERE k = ?');
            $st->execute([$key]);
            $row = $st->fetch(\PDO::FETCH_NUM);
            $n = ($row !== false && (int) $row[0] === $win) ? (int) $row[1] : 0;
            $allowed = $n < $rate->count;
            if ($allowed) {
                $n++;
                $this->pdo->prepare('INSERT INTO hits (k, win, n) VALUES (?, ?, ?) ON CONFLICT (k) DO UPDATE SET win = excluded.win, n = excluded.n')
                    ->execute([$key, $win, $n]);
            }
            if (random_int(0, 999) === 0) {
                $this->pdo->prepare('DELETE FROM hits WHERE win < ?')->execute([(int) $now - 86400]);
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
        $reset = max(1, (int) ceil($win + $rate->period - $now));
        return ['allowed' => $allowed, 'remaining' => max(0, $rate->count - $n), 'reset' => $reset, 'retry' => $allowed ? 0 : $reset];
    }

    public function lockWait(string $key, float $now): int
    {
        $st = $this->pdo->prepare('SELECT until FROM locks WHERE k = ?');
        $st->execute([$key]);
        $until = $st->fetchColumn();
        return $until !== false && (float) $until > $now ? (int) ceil((float) $until - $now) : 0;
    }

    public function lockFail(string $key, float $now): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            $st = $this->pdo->prepare('SELECT fails, seen FROM locks WHERE k = ?');
            $st->execute([$key]);
            $row = $st->fetch(\PDO::FETCH_NUM);
            $fails = $row === false || $now - (float) $row[1] > self::LOCK_FORGET ? 0 : (int) $row[0];
            $fails++;
            $until = 0.0;
            if ($fails >= self::LOCK_FREE) {
                $until = $now + min(1 << min($fails - self::LOCK_FREE, 10), self::LOCK_MAX);
            }
            $this->pdo->prepare('INSERT INTO locks (k, fails, seen, until) VALUES (?, ?, ?, ?) ON CONFLICT (k) DO UPDATE SET fails = excluded.fails, seen = excluded.seen, until = excluded.until')
                ->execute([$key, $fails, $now, $until]);
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public function lockReset(string $key): void
    {
        $this->pdo->prepare('DELETE FROM locks WHERE k = ?')->execute([$key]);
    }
}
