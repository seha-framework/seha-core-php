<?php

declare(strict_types=1);

namespace Seha\Data;

use Seha\Gateway\Toml;

/** Seeders of data/deposits and factories of data/ore; same files and generators as the Go core. */
final class Deposits
{
    private const NAME = '/^[a-z][a-z0-9_]{0,62}$/D';
    private const IDENT = '/^[a-z_][a-z0-9_]{0,62}$/D';
    private const ARITY = ['uuid7' => [0, 0], 'email' => [0, 0], 'name' => [0, 0], 'now' => [0, 0], 'int' => [2, 2],
        'pick' => [1, 50], 'date_between' => [2, 2], 'random' => [1, 1], 'argon2id' => [1, 1], 'same' => [1, 1],
        'text' => [1, 1], 'bool' => [0, 0]];
    private const FIRST = ['ada', 'alan', 'grace', 'linus', 'margaret', 'ken', 'barbara', 'dennis', 'frances', 'edsger', 'radia', 'niklaus'];
    private const LAST = ['lovelace', 'turing', 'hopper', 'torvalds', 'hamilton', 'thompson', 'liskov', 'ritchie', 'allen', 'dijkstra', 'perlman', 'wirth'];

    /** @var array<string, array{reference: bool, depends: list<string>, records: list<array>, produce: list<array>}> */
    public array $deposits = [];
    /** @var array<string, array{table: string, fields: array<string, array>}> */
    public array $ores = [];

    private \Random\Randomizer $rng;
    private float $now;
    private int $serial = 0;
    /** @var (callable(string): string)|null */
    private $hasher = null;

    public static function load(string $root): self
    {
        $s = new self();
        foreach (self::files("$root/data/ore") as $name => $doc) {
            foreach (array_keys($doc) as $k) {
                if (!in_array($k, ['model', 'table', 'fields'], true)) {
                    throw new \RuntimeException("data/ore/$name.toml: unknown key \"$k\"");
                }
            }
            $table = (string) ($doc['table'] ?? '');
            if (preg_match(self::IDENT, $table) !== 1) {
                throw new \RuntimeException("data/ore/$name.toml: table \"$table\" is invalid or missing");
            }
            $fields = $doc['fields'] ?? [];
            if (!is_array($fields) || $fields === []) {
                throw new \RuntimeException("data/ore/$name.toml: no fields");
            }
            ksort($fields, SORT_STRING);
            $gens = [];
            foreach ($fields as $k => $expr) {
                if (preg_match(self::IDENT, (string) $k) !== 1 || !is_string($expr)) {
                    throw new \RuntimeException("data/ore/$name.toml: invalid column \"$k\"");
                }
                try {
                    $g = self::parse($expr);
                } catch (\RuntimeException $e) {
                    throw new \RuntimeException("data/ore/$name.toml: field $k: " . $e->getMessage());
                }
                if ($g['fn'] === 'same' && !isset($fields[$g['args'][0]])) {
                    throw new \RuntimeException("data/ore/$name.toml: field $k: same({$g['args'][0]}) refers to an unknown field");
                }
                $gens[(string) $k] = $g;
            }
            $s->ores[$name] = ['table' => $table, 'fields' => $gens];
        }
        foreach (self::files("$root/data/deposits") as $name => $doc) {
            foreach (array_keys($doc) as $k) {
                if (!in_array($k, ['reference', 'depends', 'records', 'produce'], true)) {
                    throw new \RuntimeException("data/deposits/$name.toml: unknown key \"$k\"");
                }
            }
            $d = ['reference' => (bool) ($doc['reference'] ?? false), 'depends' => $doc['depends'] ?? [],
                'records' => $doc['records'] ?? [], 'produce' => $doc['produce'] ?? []];
            foreach ($d['records'] as $rec) {
                if (preg_match(self::IDENT, (string) ($rec['table'] ?? '')) !== 1 || !is_array($rec['values'] ?? null) || $rec['values'] === []) {
                    throw new \RuntimeException("data/deposits/$name.toml: record: invalid table or no values");
                }
                foreach (array_keys($rec['values']) as $col) {
                    if (preg_match(self::IDENT, (string) $col) !== 1) {
                        throw new \RuntimeException("data/deposits/$name.toml: record: invalid column \"$col\"");
                    }
                }
            }
            foreach ($d['produce'] as $p) {
                $ore = (string) ($p['ore'] ?? '');
                if (!isset($s->ores[$ore])) {
                    throw new \RuntimeException("data/deposits/$name.toml: unknown ore \"$ore\"");
                }
                $count = $p['count'] ?? 0;
                if (!is_int($count) || $count < 1 || $count > 100000) {
                    throw new \RuntimeException("data/deposits/$name.toml: produce $ore: count must be 1 to 100000");
                }
                if ($d['reference']) {
                    throw new \RuntimeException("data/deposits/$name.toml: a reference deposit cannot produce generated rows");
                }
            }
            $s->deposits[$name] = $d;
        }
        foreach ($s->deposits as $name => $d) {
            foreach ($d['depends'] as $dep) {
                if (!isset($s->deposits[$dep])) {
                    throw new \RuntimeException("deposit $name depends on unknown \"$dep\"");
                }
            }
        }
        return $s;
    }

    /** @return iterable<string, array<string, mixed>> */
    private static function files(string $dir): iterable
    {
        if (!is_dir($dir)) {
            return;
        }
        $names = array_values(array_filter(scandir($dir) ?: [], static fn($n) => $n[0] !== '.'));
        sort($names, SORT_STRING);
        foreach ($names as $n) {
            $base = str_ends_with($n, '.toml') ? substr($n, 0, -5) : '';
            if (!is_file("$dir/$n") || is_link("$dir/$n") || preg_match(self::NAME, $base) !== 1) {
                throw new \RuntimeException(basename(dirname($dir)) . '/' . basename($dir) . "/$n: expected <name>.toml");
            }
            yield $base => Toml::file("$dir/$n");
        }
    }

    /** @return array{fn: string, args: list<string>, sub: ?array} */
    private static function parse(string $expr): array
    {
        $expr = trim($expr);
        if ($expr === 'now') {
            return ['fn' => 'now', 'args' => [], 'sub' => null];
        }
        if (preg_match('/^([a-z_0-9]+)\((.*)\)$/sD', $expr, $m) !== 1) {
            throw new \RuntimeException("invalid generator \"$expr\"");
        }
        $fn = $m[1];
        if (!isset(self::ARITY[$fn])) {
            throw new \RuntimeException("unknown generator \"$fn\"");
        }
        $inner = trim($m[2]);
        if ($fn === 'argon2id') {
            return ['fn' => $fn, 'args' => [], 'sub' => self::parse($inner)];
        }
        $args = $inner === '' ? [] : array_map(static fn($a) => trim(trim($a), "\"'"), explode(',', $inner));
        [$min, $max] = self::ARITY[$fn];
        if (count($args) < $min || count($args) > $max) {
            throw new \RuntimeException("$fn expects $min to $max arguments");
        }
        switch ($fn) {
            case 'int':
                if (filter_var($args[0], FILTER_VALIDATE_INT) === false || filter_var($args[1], FILTER_VALIDATE_INT) === false || (int) $args[0] > (int) $args[1]) {
                    throw new \RuntimeException('int(a, b) expects integers with a <= b');
                }
                break;
            case 'random':
                $n = filter_var($args[0], FILTER_VALIDATE_INT);
                if ($n === false || $n < 8 || $n > 128) {
                    throw new \RuntimeException('random(n) expects 8 to 128');
                }
                break;
            case 'date_between':
                array_map(self::offset(...), $args);
                break;
            case 'same':
                if (preg_match(self::IDENT, $args[0]) !== 1) {
                    throw new \RuntimeException('same(field) expects a field name');
                }
        }
        return ['fn' => $fn, 'args' => $args, 'sub' => null];
    }

    private static function offset(string $s): int
    {
        if ($s === 'now') {
            return 0;
        }
        if (preg_match('/^([+-]?[0-9]+)d$/D', $s, $m) !== 1 || abs((int) $m[1]) > 36500) {
            throw new \RuntimeException("invalid date offset \"$s\" (use now or ±Nd)");
        }
        return (int) $m[1] * 86400;
    }

    /**
     * Deposits to run, dependencies first.
     *
     * @param list<string> $targets
     * @return list<string>
     */
    public function order(array $targets): array
    {
        if ($targets === []) {
            $targets = array_keys($this->deposits);
            sort($targets, SORT_STRING);
        }
        $out = [];
        $state = [];
        $visit = function (string $n) use (&$visit, &$out, &$state): void {
            if (!isset($this->deposits[$n])) {
                throw new \RuntimeException("unknown deposit \"$n\"");
            }
            if (($state[$n] ?? 0) === 1) {
                throw new \RuntimeException("dependency cycle through \"$n\"");
            }
            if (($state[$n] ?? 0) === 2) {
                return;
            }
            $state[$n] = 1;
            $deps = $this->deposits[$n]['depends'];
            sort($deps, SORT_STRING);
            foreach ($deps as $d) {
                $visit($d);
            }
            $state[$n] = 2;
            $out[] = $n;
        };
        foreach ($targets as $t) {
            $visit($t);
        }
        return $out;
    }

    /**
     * Runs the deposits in one transaction.
     *
     * @param list<string> $names from order()
     * @param (callable(string): string)|null $hasher password hasher for argon2id()
     * @return array<string, int> rows per deposit
     */
    public function run(Db $db, array $names, bool $prod, int $seed = 0, ?callable $hasher = null): array
    {
        if ($prod) {
            foreach ($names as $n) {
                if (!$this->deposits[$n]['reference']) {
                    throw new \RuntimeException("deposit $n is not a reference deposit and is refused in prod");
                }
            }
        }
        $this->rng = new \Random\Randomizer(new \Random\Engine\Xoshiro256StarStar($seed !== 0 ? $seed : random_int(1, PHP_INT_MAX)));
        $this->now = microtime(true);
        $this->hasher = $hasher;
        return $db->transaction(function (Db $db) use ($names): array {
            $res = [];
            foreach ($names as $name) {
                $d = $this->deposits[$name];
                $n = 0;
                foreach ($d['records'] as $rec) {
                    self::insert($db, $rec['table'], $rec['values']);
                    $n++;
                }
                foreach ($d['produce'] as $p) {
                    $ore = $this->ores[$p['ore']];
                    for ($i = 0; $i < $p['count']; $i++) {
                        self::insert($db, $ore['table'], $this->row($ore, $db));
                        $n++;
                    }
                }
                $res[$name] = $n;
            }
            return $res;
        });
    }

    private static function insert(Db $db, string $table, array $values): void
    {
        ksort($values, SORT_STRING);
        $cols = array_map(static fn($c) => '"' . $c . '"', array_keys($values));
        $vals = array_map(static fn($v) => is_array($v) ? json_encode($v, JSON_THROW_ON_ERROR) : $v, array_values($values));
        $db->exec('INSERT INTO "' . $table . '" (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', $vals);
    }

    private function row(array $ore, Db $db): array
    {
        $this->serial++;
        $row = [];
        foreach ($ore['fields'] as $name => $g) {
            if ($g['fn'] !== 'same') {
                $row[$name] = $this->eval($g, $db);
            }
        }
        foreach ($ore['fields'] as $name => $g) {
            if ($g['fn'] === 'same') {
                $row[$name] = $row[$g['args'][0]];
            }
        }
        return $row;
    }

    private function time(float $t, Db $db): string
    {
        $frac = rtrim(sprintf('%06d', (int) (fmod($t, 1) * 1e6)), '0');
        if ($db->driver === 'postgres') {
            return gmdate('Y-m-d H:i:s', (int) $t) . ($frac !== '' ? ".$frac" : '') . '+00:00';
        }
        if ($db->driver === 'mysql') {
            return gmdate('Y-m-d H:i:s', (int) $t) . sprintf('.%06d', (int) (fmod($t, 1) * 1e6));
        }
        return gmdate('Y-m-d H:i:s', (int) $t) . ($frac !== '' ? ".$frac" : '') . ' +0000 UTC';
    }

    private function pick(array $a): mixed
    {
        return $a[$this->rng->getInt(0, count($a) - 1)];
    }

    private function eval(array $g, Db $db): mixed
    {
        switch ($g['fn']) {
            case 'now':
                return $this->time($this->now, $db);
            case 'uuid7':
                $ms = (int) floor($this->now * 1000);
                $b = '';
                for ($i = 5; $i >= 0; $i--) {
                    $b .= chr(($ms >> (8 * $i)) & 0xff);
                }
                $b .= $this->rng->getBytes(10);
                $b[6] = chr((ord($b[6]) & 0x0f) | 0x70);
                $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
                $h = bin2hex($b);
                return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
            case 'name':
                return $this->pick(self::FIRST) . ' ' . $this->pick(self::LAST);
            case 'email':
                return $this->pick(self::FIRST) . '.' . $this->pick(self::LAST) . $this->serial . '@example.org';
            case 'int':
                return $this->rng->getInt((int) $g['args'][0], (int) $g['args'][1]);
            case 'bool':
                return $this->rng->getInt(0, 1) === 1;
            case 'pick':
                return $this->pick($g['args']);
            case 'text':
                return $g['args'][0];
            case 'date_between':
                [$a, $b] = [self::offset($g['args'][0]), self::offset($g['args'][1])];
                if ($b < $a) {
                    [$a, $b] = [$b, $a];
                }
                $d = $b > $a ? $this->rng->getInt($a, $b - 1) : $a;
                return $this->time(floor($this->now + $d), $db);
            case 'random':
                $alpha = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
                $out = '';
                for ($i = 0; $i < (int) $g['args'][0]; $i++) {
                    $out .= $alpha[$this->rng->getInt(0, strlen($alpha) - 1)];
                }
                return $out;
            case 'argon2id':
                if ($this->hasher === null) {
                    throw new \RuntimeException('argon2id() needs a password hasher');
                }
                $v = $this->eval($g['sub'], $db);
                if (!is_string($v)) {
                    throw new \RuntimeException('argon2id() expects a string');
                }
                return ($this->hasher)($v);
        }
        throw new \RuntimeException("generator \"{$g['fn']}\" cannot be evaluated here");
    }
}
