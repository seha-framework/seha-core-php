<?php

declare(strict_types=1);

namespace Seha\Data;

use Seha\Gateway\Toml;

/**
 * Migrations of data/strata, compatible with the Go core: same directory
 * layout, checksum, generated SQL and history table (seha_strata).
 */
final class Strata
{
    public const DIR = 'data/strata';
    private const HISTORY = 'seha_strata';
    private const ID = '/^[0-9]{8}_[0-9]{6}_[a-z0-9_]{1,80}$/D';
    private const FILES = '/^(strata\.toml|(up|down)\.(postgres|sqlite|mysql|sqlserver|oracle)\.sql)$/D';
    private const IDENT = '/^[a-z_][a-z0-9_]{0,62}$/D';
    private const OP_KEYS = ['create_table', 'drop_table', 'add_column', 'drop_column', 'create_index', 'drop_index',
        'create_collection', 'indexes', 'validator', 'columns', 'column', 'table', 'keys', 'unique'];
    private const COL_KEYS = ['name', 'type', 'length', 'primary', 'unique', 'nullable', 'default', 'secret', 'references', 'on_delete'];

    /** @var list<array{id: string, checksum: string, reversible: bool, ops: list<array<string, mixed>>, files: array<string, string>}> */
    public array $strata = [];

    public function __construct(private readonly Db $db)
    {
    }

    public static function load(Db $db, string $root): self
    {
        $e = new self($db);
        $dir = "$root/" . self::DIR;
        if (!is_dir($dir)) {
            return $e;
        }
        $names = array_values(array_filter(scandir($dir) ?: [], static fn($n) => $n[0] !== '.'));
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if (!is_dir("$dir/$name") || is_link("$dir/$name") || preg_match(self::ID, $name) !== 1) {
                throw new \RuntimeException(self::DIR . "/$name: expected a directory named YYYYMMDD_HHMMSS_name");
            }
            try {
                $s = self::loadOne("$dir/$name");
            } catch (\RuntimeException $x) {
                throw new \RuntimeException(self::DIR . "/$name: " . $x->getMessage());
            }
            if ($s['id'] !== $name) {
                throw new \RuntimeException(self::DIR . "/$name: id \"{$s['id']}\" differs from the directory name");
            }
            $e->strata[] = $s;
        }
        return $e;
    }

    /** @return array{id: string, checksum: string, reversible: bool, ops: list<array<string, mixed>>, files: array<string, string>} */
    private static function loadOne(string $dir): array
    {
        $names = array_values(array_filter(scandir($dir) ?: [], static fn($n) => $n[0] !== '.'));
        sort($names, SORT_STRING);
        $h = hash_init('sha256');
        $files = [];
        $meta = null;
        foreach ($names as $name) {
            if (!is_file("$dir/$name") || is_link("$dir/$name") || preg_match(self::FILES, $name) !== 1) {
                throw new \RuntimeException("unexpected file \"$name\"");
            }
            $b = (string) file_get_contents("$dir/$name");
            hash_update($h, "$name\0" . strlen($b) . "\0");
            hash_update($h, $b);
            if ($name === 'strata.toml') {
                $meta = $b;
            } else {
                $files[$name] = $b;
            }
        }
        if ($meta === null) {
            throw new \RuntimeException('strata.toml missing');
        }
        $doc = Toml::parse($meta);
        foreach (array_keys($doc) as $k) {
            if (!in_array($k, ['id', 'description', 'reversible', 'op'], true)) {
                throw new \RuntimeException("unknown key \"$k\"");
            }
        }
        $ops = $doc['op'] ?? [];
        foreach ($ops as $i => $op) {
            foreach (array_keys($op) as $k) {
                if (!in_array($k, self::OP_KEYS, true)) {
                    throw new \RuntimeException("unknown key \"op.$k\"");
                }
            }
            foreach (array_merge($op['columns'] ?? [], isset($op['column']) ? [$op['column']] : []) as $col) {
                foreach (array_keys($col) as $k) {
                    if (!in_array($k, self::COL_KEYS, true)) {
                        throw new \RuntimeException("unknown key \"op.columns.$k\"");
                    }
                }
            }
        }
        if ($ops === [] && $files === []) {
            throw new \RuntimeException('no operation');
        }
        return ['id' => (string) ($doc['id'] ?? ''), 'checksum' => hash_final($h), 'reversible' => (bool) ($doc['reversible'] ?? false),
            'ops' => $ops, 'files' => $files];
    }

    // ── SQL generation ──────────────────────────────────────────────────────

    private function q(string $id): string
    {
        return '"' . $id . '"';
    }

    private static function ident(string $kind, mixed $s): string
    {
        if (!is_string($s) || preg_match(self::IDENT, $s) !== 1) {
            throw new \RuntimeException("invalid $kind name " . json_encode($s));
        }
        return $s;
    }

    /** @return array{up: list<string>, down: ?list<string>} */
    public function compile(array $s): array
    {
        $d = $this->db->driver;
        $up = [];
        $downs = [];
        $reversible = $s['reversible'];
        foreach ($s['ops'] as $i => $op) {
            try {
                [$u, $dn] = $this->compileOp($op);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException('op ' . ($i + 1) . ': ' . $e->getMessage());
            }
            array_push($up, ...$u);
            if ($dn === null) {
                $reversible = false;
            }
            $downs[] = $dn ?? [];
        }
        $down = null;
        if ($reversible) {
            $down = [];
            foreach (array_reverse($downs) as $dn) {
                array_push($down, ...$dn);
            }
        }
        if (isset($s['files']["up.$d.sql"])) {
            $up = self::splitSql($s['files']["up.$d.sql"]);
        }
        if (isset($s['files']["down.$d.sql"])) {
            $down = self::splitSql($s['files']["down.$d.sql"]);
        } elseif (!$s['reversible']) {
            $down = null;
        }
        if ($up === []) {
            throw new \RuntimeException("no SQL for dialect $d");
        }
        return ['up' => $up, 'down' => $down];
    }

    /** @return array{0: list<string>, 1: ?list<string>} */
    private function compileOp(array $op): array
    {
        $verbs = array_filter(['create_table', 'drop_table', 'add_column', 'drop_column', 'create_index', 'drop_index', 'create_collection'],
            static fn($v) => ($op[$v] ?? '') !== '');
        if (count($verbs) !== 1) {
            throw new \RuntimeException('exactly one operation verb is required');
        }
        $verb = array_values($verbs)[0];
        switch ($verb) {
            case 'create_collection':
                throw new \RuntimeException('create_collection requires a document database driver');
            case 'create_table':
                return [[$this->createTable($op['create_table'], $op['columns'] ?? [])], ['DROP TABLE ' . $this->q($op['create_table'])]];
            case 'drop_table':
                $t = self::ident('table', $op['drop_table']);
                $up = ['DROP TABLE ' . $this->q($t)];
                return ($op['columns'] ?? []) !== [] ? [$up, [$this->createTable($t, $op['columns'])]] : [$up, null];
            case 'add_column':
            case 'drop_column':
                $t = self::ident('table', $op[$verb]);
                $col = $op['column'] ?? null;
                if (!is_array($col)) {
                    throw new \RuntimeException('column is required');
                }
                $add = 'ALTER TABLE ' . $this->q($t) . ' ADD COLUMN ' . $this->columnDef($col, false);
                $drop = 'ALTER TABLE ' . $this->q($t) . ' DROP COLUMN ' . $this->q((string) $col['name']);
                if ($verb === 'add_column') {
                    if (!($col['nullable'] ?? false) && !array_key_exists('default', $col)) {
                        throw new \RuntimeException("column {$col['name']}: a new column must be nullable or have a default");
                    }
                    return [[$add], [$drop]];
                }
                return [[$drop], [$add]];
            default:
                $name = self::ident('index', $op[$verb]);
                $dropIdx = 'DROP INDEX ' . $this->q($name);
                $keys = $op['keys'] ?? [];
                if ($verb === 'drop_index' && $keys === []) {
                    return [[$dropIdx], null];
                }
                $table = self::ident('table', $op['table'] ?? '');
                if ($keys === []) {
                    throw new \RuntimeException('keys are required');
                }
                $cols = array_map(fn($k) => $this->q(self::ident('column', $k)), $keys);
                $create = (($op['unique'] ?? false) ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . $this->q($name)
                    . ' ON ' . $this->q($table) . ' (' . implode(', ', $cols) . ')';
                return $verb === 'create_index' ? [[$create], [$dropIdx]] : [[$dropIdx], [$create]];
        }
    }

    /** @param list<array<string, mixed>> $cols */
    private function createTable(mixed $table, array $cols): string
    {
        $table = self::ident('table', $table);
        if ($cols === []) {
            throw new \RuntimeException('columns are required');
        }
        $seen = [];
        $defs = [];
        $pk = [];
        foreach ($cols as $c) {
            $name = (string) ($c['name'] ?? '');
            if (isset($seen[$name])) {
                throw new \RuntimeException("duplicate column \"$name\"");
            }
            $seen[$name] = true;
            $defs[] = $this->columnDef($c, true);
            if ($c['primary'] ?? false) {
                $pk[] = $this->q($name);
            }
        }
        if ($pk === []) {
            throw new \RuntimeException('a primary key is required');
        }
        $defs[] = 'PRIMARY KEY (' . implode(', ', $pk) . ')';
        return 'CREATE TABLE ' . $this->q($table) . " (\n  " . implode(",\n  ", $defs) . "\n)" . $this->tableOptions();
    }

    private function tableOptions(): string
    {
        return $this->db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
    }

    private function columnType(array $c): string
    {
        $name = $c['name'];
        $len = (int) ($c['length'] ?? 0);
        $type = (string) ($c['type'] ?? '');
        if ($this->db->driver === 'postgres') {
            return match ($type) {
                'uuid' => 'uuid', 'text' => 'text', 'integer' => 'integer', 'bigint' => 'bigint', 'boolean' => 'boolean',
                'timestamp' => 'timestamptz', 'json' => 'jsonb',
                'string' => $len >= 1 && $len <= 10485760 ? "varchar($len)" : throw new \RuntimeException("column $name: length is required for string"),
                default => throw new \RuntimeException("column $name: unknown type \"$type\""),
            };
        }
        if ($this->db->driver === 'mysql') {
            return match ($type) {
                'uuid' => 'char(36)', 'text' => 'longtext', 'integer' => 'int', 'bigint' => 'bigint', 'boolean' => 'boolean',
                'timestamp' => 'datetime(6)', 'json' => 'json',
                'string' => $len >= 1 && $len <= 16383 ? "varchar($len)" : throw new \RuntimeException("column $name: length must be between 1 and 16383 for string"),
                default => throw new \RuntimeException("column $name: unknown type \"$type\""),
            };
        }
        return match ($type) {
            'uuid', 'text', 'json' => 'TEXT', 'integer', 'bigint' => 'INTEGER', 'boolean' => 'BOOLEAN', 'timestamp' => 'TIMESTAMP',
            'string' => $len >= 1 ? sprintf('TEXT CHECK (length(%s) <= %d)', $this->q($name), $len) : throw new \RuntimeException("column $name: length is required for string"),
            default => throw new \RuntimeException("column $name: unknown type \"$type\""),
        };
    }

    private function columnDef(array $c, bool $inTable): string
    {
        $name = self::ident('column', $c['name'] ?? null);
        $def = $this->q($name) . ' ' . $this->columnType($c);
        $primary = (bool) ($c['primary'] ?? false);
        if (!($c['nullable'] ?? false) || $primary) {
            $def .= ' NOT NULL';
        }
        if (($c['unique'] ?? false) && !$primary) {
            $def .= ' UNIQUE';
        }
        if (array_key_exists('default', $c)) {
            $def .= ' DEFAULT ' . $this->defaultLiteral($c);
        }
        if (($c['references'] ?? '') !== '') {
            $parts = explode('.', (string) $c['references'], 2);
            if (count($parts) !== 2 || preg_match(self::IDENT, $parts[0]) !== 1 || preg_match(self::IDENT, $parts[1]) !== 1) {
                throw new \RuntimeException("column $name: references must be \"table.column\"");
            }
            $def .= ' REFERENCES ' . $this->q($parts[0]) . ' (' . $this->q($parts[1]) . ')';
            $onDelete = $c['on_delete'] ?? '';
            if ($onDelete === 'cascade') {
                $def .= ' ON DELETE CASCADE';
            } elseif ($onDelete === 'set_null') {
                if (($c['nullable'] ?? false) !== true) {
                    throw new \RuntimeException("column $name: on_delete = \"set_null\" needs nullable = true");
                }
                $def .= ' ON DELETE SET NULL';
            } elseif ($onDelete !== '' && $onDelete !== 'restrict') {
                throw new \RuntimeException("column $name: on_delete must be restrict, cascade or set_null");
            }
        } elseif (($c['on_delete'] ?? '') !== '') {
            throw new \RuntimeException("column $name: on_delete needs references");
        }
        if ($primary && !$inTable) {
            throw new \RuntimeException("column $name: primary keys are declared in create_table");
        }
        return $def;
    }

    private function defaultLiteral(array $c): string
    {
        $v = $c['default'];
        $pg = $this->db->driver === 'postgres';
        if (is_string($v)) {
            if ($v === 'now' && ($c['type'] ?? '') === 'timestamp') {
                return $pg ? 'now()' : ($this->db->driver === 'mysql' ? 'CURRENT_TIMESTAMP(6)' : 'CURRENT_TIMESTAMP');
            }
            if (str_contains($v, "\0") || strlen($v) > 255) {
                throw new \RuntimeException("column {$c['name']}: invalid default");
            }
            return "'" . str_replace("'", "''", $v) . "'";
        }
        if (is_bool($v)) {
            return $pg ? ($v ? 'TRUE' : 'FALSE') : ($v ? '1' : '0');
        }
        if (is_int($v)) {
            return (string) $v;
        }
        throw new \RuntimeException("column {$c['name']}: unsupported default");
    }

    /** @return list<string> */
    public static function splitSql(string $script): array
    {
        $out = [];
        $b = '';
        $quote = '';
        $n = strlen($script);
        for ($i = 0; $i < $n; $i++) {
            $c = $script[$i];
            if ($quote !== '') {
                if ($c === $quote) {
                    $quote = '';
                }
            } elseif ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '-' && ($script[$i + 1] ?? '') === '-') {
                while ($i < $n && $script[$i] !== "\n") {
                    $i++;
                }
                $b .= "\n";
                continue;
            } elseif ($c === ';') {
                if (trim($b) !== '') {
                    $out[] = trim($b);
                }
                $b = '';
                continue;
            }
            $b .= $c;
        }
        if (trim($b) !== '') {
            $out[] = trim($b);
        }
        return $out;
    }

    // ── engine ──────────────────────────────────────────────────────────────

    /** @return array<string, array{checksum: string, applied_at: string, batch: int}> */
    private function history(): array
    {
        $pdo = $this->db->raw();
        $ts = match ($this->db->driver) {
            'postgres' => 'timestamptz', 'mysql' => 'datetime(6)', default => 'TIMESTAMP',
        };
        $pdo->exec('CREATE TABLE IF NOT EXISTS "' . self::HISTORY . '" ("id" varchar(120) PRIMARY KEY, "checksum" char(64) NOT NULL, '
            . "\"applied_at\" $ts NOT NULL, \"applied_by\" varchar(255) NOT NULL, \"duration_ms\" bigint NOT NULL, \"batch\" integer NOT NULL)"
            . $this->tableOptions());
        $out = [];
        foreach ($pdo->query('SELECT "id", "checksum", "applied_at", "batch" FROM "' . self::HISTORY . '"') ?: [] as $r) {
            $out[(string) $r['id']] = ['checksum' => (string) $r['checksum'], 'applied_at' => (string) $r['applied_at'], 'batch' => (int) $r['batch']];
        }
        return $out;
    }

    private function verify(array $applied): void
    {
        $known = [];
        foreach ($this->strata as $s) {
            $known[$s['id']] = true;
            if (isset($applied[$s['id']]) && $applied[$s['id']]['checksum'] !== $s['checksum']) {
                throw new \RuntimeException("checksum mismatch: {$s['id']} was modified after being applied");
            }
        }
        foreach (array_keys($applied) as $id) {
            if (!isset($known[$id])) {
                throw new \RuntimeException("$id is applied but missing from " . self::DIR);
            }
        }
    }

    /** @return list<array{id: string, applied: ?array, missing: bool}> */
    public function status(): array
    {
        return $this->locked(function (): array {
            $applied = $this->history();
            $out = [];
            foreach ($this->strata as $s) {
                $out[] = ['id' => $s['id'], 'applied' => $applied[$s['id']] ?? null, 'missing' => false];
                unset($applied[$s['id']]);
            }
            foreach ($applied as $id => $a) {
                $out[] = ['id' => $id, 'applied' => $a, 'missing' => true];
            }
            return $out;
        });
    }

    /** @return list<array{id: string, sql: list<string>}> */
    public function lay(string $to = '', bool $dryRun = false): array
    {
        return $this->locked(function () use ($to, $dryRun): array {
            $applied = $this->history();
            $this->verify($applied);
            if ($to !== '' && !in_array($to, array_column($this->strata, 'id'), true)) {
                throw new \RuntimeException("unknown stratum \"$to\"");
            }
            $batch = 1 + array_reduce($applied, static fn($m, $a) => max($m, $a['batch']), 0);
            $steps = [];
            foreach ($this->strata as $s) {
                if ($to !== '' && $s['id'] > $to) {
                    break;
                }
                if (isset($applied[$s['id']])) {
                    continue;
                }
                $plan = $this->compile($s);
                $steps[] = ['id' => $s['id'], 'sql' => $plan['up']];
                if (!$dryRun) {
                    $this->apply($plan['up'], function (\PDO $pdo, float $start) use ($s, $batch): void {
                        $st = $pdo->prepare('INSERT INTO "' . self::HISTORY . '" ("id", "checksum", "applied_at", "applied_by", "duration_ms", "batch") VALUES (?, ?, ?, ?, ?, ?)');
                        $st->execute([$s['id'], $s['checksum'], $this->stamp(), self::appliedBy(), (int) round((microtime(true) - $start) * 1000), $batch]);
                    }, $s['id']);
                }
            }
            return $steps;
        });
    }

    /** @return list<array{id: string, sql: list<string>}> */
    public function lift(int $steps = 1, bool $batch = false, bool $dryRun = false): array
    {
        return $this->locked(function () use ($steps, $batch, $dryRun): array {
            $applied = $this->history();
            $this->verify($applied);
            $last = array_reduce($applied, static fn($m, $a) => max($m, $a['batch']), 0);
            $n = max($steps, 1);
            $out = [];
            for ($i = count($this->strata) - 1; $i >= 0 && ($batch || count($out) < $n); $i--) {
                $s = $this->strata[$i];
                $a = $applied[$s['id']] ?? null;
                if ($a === null || ($batch && $a['batch'] !== $last)) {
                    continue;
                }
                $plan = $this->compile($s);
                if ($plan['down'] === null) {
                    throw new \RuntimeException("{$s['id']} is not reversible (add down.{$this->db->driver}.sql or reversible operations)");
                }
                $out[] = ['id' => $s['id'], 'sql' => $plan['down']];
                if (!$dryRun) {
                    $this->apply($plan['down'], static function (\PDO $pdo) use ($s): void {
                        $pdo->prepare('DELETE FROM "' . self::HISTORY . '" WHERE "id" = ?')->execute([$s['id']]);
                    }, $s['id']);
                }
            }
            return $out;
        });
    }

    /** @param list<string> $sql */
    private function apply(array $sql, callable $record, string $id): void
    {
        $pdo = $this->db->raw();
        $start = microtime(true);
        $pdo->beginTransaction();
        try {
            foreach ($sql as $stmt) {
                $pdo->exec($stmt);
            }
            $record($pdo, $start);
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            // DDL on MySQL commits on its own: the statements already run stay.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new \RuntimeException("$id: " . $e->getMessage(), 0, $e);
        }
    }

    private function stamp(): string
    {
        $t = microtime(true);
        if ($this->db->driver === 'postgres') {
            return gmdate('Y-m-d H:i:s', (int) $t) . sprintf('.%06d+00:00', (int) (fmod($t, 1) * 1e6));
        }
        if ($this->db->driver === 'mysql') {
            return gmdate('Y-m-d H:i:s', (int) $t) . sprintf('.%06d', (int) (fmod($t, 1) * 1e6));
        }
        $frac = rtrim(sprintf('%06d', (int) (fmod($t, 1) * 1e6)), '0');
        return gmdate('Y-m-d H:i:s', (int) $t) . ($frac !== '' ? ".$frac" : '') . ' +0000 UTC';
    }

    private static function appliedBy(): string
    {
        $u = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        return $u !== '' ? $u : ((string) getenv('USER') ?: 'unknown');
    }

    /** The name typed to confirm a lift in production. */
    public function databaseName(): string
    {
        if ($this->db->driver === 'postgres') {
            return (string) $this->db->raw()->query('SELECT current_database()')->fetchColumn();
        }
        if ($this->db->driver === 'mysql') {
            return (string) $this->db->raw()->query('SELECT DATABASE()')->fetchColumn();
        }
        return $this->db->path;
    }

    private function locked(callable $fn): mixed
    {
        $pdo = $this->db->raw();
        if ($this->db->driver === 'mysql') {
            if ((int) $pdo->query("SELECT GET_LOCK('seha_strata', 60)")->fetchColumn() !== 1) {
                throw new \RuntimeException('another process holds the migration lock');
            }
            try {
                return $fn();
            } finally {
                $pdo->query("SELECT RELEASE_LOCK('seha_strata')");
            }
        }
        if ($this->db->driver !== 'postgres') {
            return $fn();
        }
        $pdo->exec('SELECT pg_advisory_lock(' . 0x5E4A57A7A0000001 . ')');
        try {
            return $fn();
        } finally {
            $pdo->exec('SELECT pg_advisory_unlock(' . 0x5E4A57A7A0000001 . ')');
        }
    }
}
