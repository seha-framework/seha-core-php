<?php

declare(strict_types=1);

namespace Seha\Data;

use PDO;

/**
 * Database access for PHP units. Values always travel as bound parameters:
 * SQL text containing a quote, a comment or a second statement is refused,
 * so a value can never be pasted into a query.
 */
final class Db
{
    private int $depth = 0;
    private static ?self $shared = null;

    public function __construct(
        private readonly PDO $pdo,
        public readonly string $driver,
        public readonly string $path = '',
    ) {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }

    /**
     * The project database: the connection the PHP gateway opened, or in a unit
     * the one described by SEHA_DB_DRIVER and SEHA_DB_URL. Handlers use this so
     * that the same file runs in both places.
     */
    public static function shared(): self
    {
        return self::$shared ??= self::fromEnv();
    }

    public static function share(self $db): void
    {
        self::$shared = $db;
    }

    /**
     * Connects with SEHA_DB_DRIVER and SEHA_DB_URL, set by `lode run` from the
     * project configuration.
     */
    public static function fromEnv(): self
    {
        $driver = (string) getenv('SEHA_DB_DRIVER');
        $url = (string) getenv('SEHA_DB_URL');
        if ($driver === '' || $url === '') {
            throw new \RuntimeException('SEHA_DB_DRIVER and SEHA_DB_URL must be set (lode run sets them)');
        }
        return self::connect($driver, $url, (int) (getenv('SEHA_DB_TIMEOUT_MS') ?: 5000));
    }

    public static function connect(string $driver, string $url, int $timeoutMs = 5000): self
    {
        switch ($driver) {
            case 'sqlite':
                if (!str_starts_with($url, 'sqlite:')) {
                    throw new \InvalidArgumentException('sqlite driver needs a sqlite: URL');
                }
                $path = substr($url, 7);
                $pdo = new PDO('sqlite:' . $path);
                $pdo->exec('PRAGMA foreign_keys = ON');
                $pdo->exec('PRAGMA busy_timeout = ' . max(1, $timeoutMs));
                return new self($pdo, 'sqlite', $path);
            case 'postgres':
                $p = parse_url($url);
                if ($p === false || !in_array($p['scheme'] ?? '', ['postgres', 'postgresql'], true)) {
                    throw new \InvalidArgumentException('postgres driver needs a postgres:// URL');
                }
                parse_str($p['query'] ?? '', $q);
                $dsn = sprintf(
                    'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
                    $p['host'] ?? 'localhost',
                    $p['port'] ?? 5432,
                    ltrim(rawurldecode($p['path'] ?? ''), '/'),
                    is_string($q['sslmode'] ?? null) ? $q['sslmode'] : 'prefer',
                );
                $pdo = new PDO($dsn, rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? ''));
                $pdo->exec('SET statement_timeout = ' . max(1, $timeoutMs));
                return new self($pdo, 'postgres');
            case 'mysql':
                [$dsn, $user, $pass, $name] = self::mysqlDsn($url);
                return new self(self::mysqlPdo($dsn . ';dbname=' . $name, $user, $pass, $timeoutMs), 'mysql', $name);
        }
        throw new \InvalidArgumentException("unsupported driver $driver");
    }

    /**
     * Splits a mysql:// URL. Only the "socket" parameter is accepted, and the
     * database name must be a plain identifier.
     *
     * @return array{0: string, 1: string, 2: string, 3: string} DSN without dbname, user, password, database
     */
    public static function mysqlDsn(string $url): array
    {
        $p = parse_url($url);
        if ($p === false || ($p['scheme'] ?? '') !== 'mysql') {
            throw new \InvalidArgumentException('mysql driver needs a mysql:// URL');
        }
        $name = ltrim(rawurldecode($p['path'] ?? ''), '/');
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/D', $name) !== 1) {
            throw new \InvalidArgumentException('mysql URL: the database name must match [a-z_][a-z0-9_]*');
        }
        parse_str($p['query'] ?? '', $q);
        foreach (array_keys($q) as $k) {
            if ($k !== 'socket') {
                throw new \InvalidArgumentException("mysql URL: unknown parameter \"$k\"");
            }
        }
        $dsn = is_string($q['socket'] ?? null) && $q['socket'] !== ''
            ? 'mysql:unix_socket=' . $q['socket']
            : sprintf('mysql:host=%s;port=%d', $p['host'] ?? '127.0.0.1', $p['port'] ?? 3306);
        return [$dsn . ';charset=utf8mb4', rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? ''), $name];
    }

    /**
     * Opens a MySQL or MariaDB session with the settings every core uses:
     * ANSI quotes and strict modes, UTC, exact (binary) comparisons.
     */
    public static function mysqlPdo(string $dsn, string $user, string $pass, int $timeoutMs): PDO
    {
        $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_TIMEOUT => 10]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_bin, time_zone = '+00:00', "
            . "sql_mode = 'ANSI_QUOTES,STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        try {
            $pdo->exec('SET SESSION max_execution_time = ' . max(1, $timeoutMs));
        } catch (\PDOException) {
            $pdo->exec('SET SESSION max_statement_time = ' . max(0.001, $timeoutMs / 1000)); // MariaDB
        }
        return $pdo;
    }

    /**
     * Creates the database named in a mysql:// URL when it does not exist.
     * Returns false when it already existed.
     */
    public static function createDatabase(string $driver, string $url): bool
    {
        if ($driver !== 'mysql') {
            throw new \InvalidArgumentException("db:create supports mysql only (driver $driver)");
        }
        [$dsn, $user, $pass, $name] = self::mysqlDsn($url);
        $pdo = self::mysqlPdo($dsn, $user, $pass, 5000);
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $st->execute([$name]);
        if ((int) $st->fetchColumn() > 0) {
            return false;
        }
        $pdo->exec('CREATE DATABASE "' . $name . '" CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
        return true;
    }

    /** Whether SELECT … FOR UPDATE locks rows on this driver. */
    public function lockRows(): bool
    {
        return $this->driver !== 'sqlite';
    }

    /** Whether a failed stratum is rolled back entirely (DDL inside transactions). */
    public function transactionalDdl(): bool
    {
        return $this->driver !== 'mysql';
    }

    /** The PDO handle, for the migration engine: its SQL comes from the project's strata files. */
    public function raw(): PDO
    {
        return $this->pdo;
    }

    public static function checkSql(string $sql): void
    {
        $body = rtrim(trim($sql), ';');
        if ($body === '' || preg_match('/[\'`]|--|\/\*|;|\x00/', $body) === 1) {
            throw new \InvalidArgumentException('SQL text must be a single statement without quotes or comments: pass values as parameters');
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function first(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @param array<int|string, mixed> $params */
    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * Runs an INSERT and returns the key the database gave the row (SQLite).
     *
     * @param array<int|string, mixed> $params
     */
    public function insertId(string $sql, array $params = []): int
    {
        if ($this->driver !== 'sqlite') {
            throw new \RuntimeException('generated serial keys are only read back on sqlite');
        }
        $this->run($sql, $params);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<int|string, mixed> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        self::checkSql($sql);
        $st = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_BOOL,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            if (!is_scalar($v) && $v !== null) {
                throw new \InvalidArgumentException('parameters must be scalar or null');
            }
            $st->bindValue(is_int($k) ? $k + 1 : ':' . ltrim((string) $k, ':'), $v, $type);
        }
        $st->execute();
        return $st;
    }

    /**
     * Runs $fn in a transaction; nested calls use savepoints. Any exception
     * rolls back and is rethrown.
     *
     * @template T
     * @param callable(Db): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $sp = 'seha_sp_' . $this->depth;
        if ($this->depth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $sp);
        }
        $this->depth++;
        try {
            $out = $fn($this);
            $this->depth--;
            if ($this->depth === 0) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $sp);
            }
            return $out;
        } catch (\Throwable $e) {
            $this->depth--;
            if ($this->depth === 0) {
                $this->pdo->rollBack();
            } else {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $sp);
            }
            throw $e;
        }
    }

    /** @param list<string> $columns */
    public function table(string $name, array $columns): Table
    {
        return new Table($this, $name, $columns);
    }
}
