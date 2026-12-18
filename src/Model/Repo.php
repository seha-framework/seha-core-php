<?php

declare(strict_types=1);

namespace Seha\Model;

use Seha\Unit\UnitError;

/**
 * Reads and writes the rows of a declared model: bound parameters only,
 * columns and sorts from the model. The SQL is the same text as in the Go core.
 */
final class Repo
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 100;

    /** @var array<string, mixed> */
    private array $m;
    private bool $serial;
    /** @var list<string> */
    private array $cols = ['id'];
    /** @var array<string, string> */
    private array $types = ['id' => 'key'];
    private string $select;
    /** @var \Closure(): \DateTimeImmutable */
    public \Closure $now;
    /** @var \Closure(\DateTimeImmutable): string */
    public \Closure $newId;

    /** @param object $db a Seha\Data\Db, or any object with select, exec and insertId */
    public function __construct(private readonly Models $models, private readonly string $name, private readonly object $db, private readonly string $key)
    {
        $m = $models->models[$name] ?? null;
        if ($m === null) {
            throw new \InvalidArgumentException("unknown model $name");
        }
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('cursor key: 32 bytes at least');
        }
        $this->m = $m;
        $this->serial = $m['key'] === 'serial';
        $this->now = static fn(): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->newId = self::newId(...);
        foreach ($m['fields'] as $f) {
            $this->types[$f['name']] = $f['type'];
            if (!$f['secret']) {
                $this->cols[] = $f['name'];
            }
        }
        if ($m['timestamps']) {
            array_push($this->cols, 'created_at', 'updated_at');
            $this->types['created_at'] = $this->types['updated_at'] = 'timestamp';
        }
        $this->select = 'SELECT ' . implode(', ', array_map(self::q(...), $this->cols)) . ' FROM ' . self::q($m['table']);
    }

    private static function q(string $name): string
    {
        return '"' . $name . '"';
    }

    private static function invalid(string $path, string $rule): UnitError
    {
        return new UnitError('input.invalid', '', [['path' => $path, 'rule' => $rule]]);
    }

    /** An RFC 9562 version 7 UUID. */
    public static function newId(\DateTimeImmutable $now): string
    {
        $ms = intdiv((int) $now->format('Uu'), 1000);
        $b = substr(pack('J', $ms << 16), 0, 6) . random_bytes(10);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x70);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /** Parses the timestamp forms a database or a client may send; null if not one. */
    public static function parseTime(mixed $s): ?\DateTimeImmutable
    {
        if (!is_string($s) || preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})?$/D', $s, $m) !== 1) {
            return null;
        }
        $micro = str_pad(substr($m[3] ?? '', 0, 6), 6, '0');
        $zone = ($m[4] ?? '') === '' || $m[4] === 'Z' ? '+00:00' : $m[4];
        $t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.uP', "$m[1] $m[2].$micro$zone");
        return $t === false ? null : $t->setTimezone(new \DateTimeZone('UTC'));
    }

    /** How timestamps are bound: fixed width, so that stored text sorts in time order. */
    public static function stamp(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** The output form: seconds, then the fraction without trailing zeros. */
    public static function rfc3339(\DateTimeImmutable $t): string
    {
        $t = $t->setTimezone(new \DateTimeZone('UTC'));
        $frac = rtrim($t->format('u'), '0');
        return $t->format('Y-m-d\TH:i:s') . ($frac === '' ? '' : ".$frac") . 'Z';
    }

    private static function b64(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $s) !== 1) {
            return null;
        }
        $d = base64_decode(strtr($s, '-_', '+/'), true);
        return $d === false ? null : $d;
    }

    /** Compact JSON written the way Go's encoder writes it. */
    private static function goJson(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return str_replace(['<', '>', '&'], ['<', '>', '&'], $s);
    }

    /** @param array<string, mixed> $raw @return array<string, mixed> */
    private function row(array $raw): array
    {
        $out = [];
        foreach ($this->cols as $c) {
            $v = $raw[$c] ?? null;
            if ($v === null) {
                continue;
            }
            $t = $this->types[$c];
            if ($t === 'bool' && is_int($v)) {
                $v = $v !== 0;
            } elseif ($t === 'bool' && is_string($v) && ($v === '0' || $v === '1')) {
                $v = $v === '1';
            } elseif ($t === 'int' && is_string($v) && preg_match('/^-?\d+$/D', $v) === 1) {
                $v = (int) $v;
            } elseif ($t === 'timestamp') {
                $p = self::parseTime($v);
                $v = $p === null ? $v : self::rfc3339($p);
            } elseif ($t === 'key' && $this->serial && is_string($v)) {
                $v = (int) $v;
            } elseif ($t === 'key' && is_string($v)) {
                $v = strtolower($v);
            }
            $out[$c] = $v;
        }
        return $out;
    }

    private function fail(\Throwable $e): never
    {
        $msg = strtolower($e->getMessage());
        $code = $e instanceof \PDOException ? (string) ($e->errorInfo[0] ?? '') : '';
        if (str_contains($msg, 'unique') || $code === '23505') {
            throw new UnitError('resource.conflict', '', []);
        }
        if (str_contains($msg, 'foreign key') || $code === '23503') {
            throw new UnitError('input.invalid', '', []);
        }
        throw new UnitError('system.unavailable', '', []);
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    private function rows(string $sql, array $params): array
    {
        try {
            return $this->db->select($sql, $params);
        } catch (UnitError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->fail($e);
        }
    }

    /** @param list<mixed> $params */
    private function write(string $sql, array $params, bool $insert = false): int
    {
        try {
            return $insert ? $this->db->insertId($sql, $params) : $this->db->exec($sql, $params);
        } catch (UnitError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->fail($e);
        }
    }

    /** @return array<string, mixed> the row with this id, or resource.not_found */
    public function find(string|int $id): array
    {
        $rows = $this->rows($this->select . ' WHERE "id" = ? LIMIT 1', [$id]);
        if ($rows === []) {
            throw new UnitError('resource.not_found');
        }
        return $this->row($rows[0]);
    }

    /** @param array{m: string, o: string, d: bool, v: mixed, k: mixed} $c */
    public function sign(array $c): string
    {
        $payload = self::goJson(['m' => $c['m'], 'o' => $c['o'], 'd' => $c['d'], 'v' => $c['v'] ?? null, 'k' => $c['k'] ?? null]);
        return self::b64($payload) . '.' . self::b64(hash_hmac('sha256', $payload, $this->key, true));
    }

    /** @return array<string, mixed> */
    private function open(string $s, string $order, bool $desc): array
    {
        $parts = explode('.', $s, 2);
        $payload = self::unb64($parts[0]);
        $mac = self::unb64($parts[1] ?? '');
        if (count($parts) !== 2 || strlen($s) > 2048 || $payload === null || $mac === null
            || !hash_equals(hash_hmac('sha256', $payload, $this->key, true), $mac)) {
            throw self::invalid('/cursor', 'cursor');
        }
        $c = json_decode($payload, true);
        if (!is_array($c) || ($c['m'] ?? null) !== $this->name || ($c['o'] ?? null) !== $order || ($c['d'] ?? null) !== $desc) {
            throw self::invalid('/cursor', 'cursor');
        }
        return $c;
    }

    /**
     * A page of rows and the cursor of the next one ('' on the last page).
     *
     * @param array<string, mixed> $filter
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    public function list(array $filter = [], string $order = '', bool $desc = false, string $cursor = '', int $limit = 0,
        array $with = [], array $seams = [], array $args = []): array
    {
        $order = $order === '' ? 'id' : $order;
        if ($order !== 'id' && !in_array($order, $this->m['order'], true)) {
            throw self::invalid('/order', 'enum');
        }
        $limit = $limit === 0 ? self::DEFAULT_LIMIT : $limit;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw self::invalid('/limit', 'range');
        }
        $conds = [];
        $params = [];
        $keys = array_map('strval', array_keys($filter));
        sort($keys, SORT_STRING);
        foreach ($keys as $k) {
            if (!in_array($k, $this->m['filter'], true)) {
                throw self::invalid("/$k", 'unknown_field');
            }
            $conds[] = self::q($k) . ' = ?';
            $params[] = $filter[$k];
        }
        $this->checkWith($with);
        foreach ($this->applySeams($seams, $args) as [$col, $op, $v]) {
            if ($op === 'null') {
                $conds[] = self::q($col) . ($v === true ? ' IS NULL' : ' IS NOT NULL');
            } elseif ($op === 'in') {
                $conds[] = self::q($col) . ' IN (' . implode(', ', array_fill(0, count($v), '?')) . ')';
                array_push($params, ...$v);
            } else {
                $conds[] = self::q($col) . ' ' . self::SEAM_SQL[$op] . ' ?';
                $params[] = $v;
            }
        }
        [$op, $dir] = $desc ? ['<', 'DESC'] : ['>', 'ASC'];
        if ($cursor !== '') {
            $c = $this->open($cursor, $order, $desc);
            $v = $c['v'] ?? null;
            if (($this->types[$order] ?? '') === 'timestamp' && is_string($v)) {
                $t = self::parseTime($v);
                $v = $t === null ? $v : self::stamp($t);
            }
            if ($order === 'id') {
                $conds[] = "\"id\" $op ?";
                $params[] = $c['k'] ?? null;
            } else {
                $col = self::q($order);
                $conds[] = "($col $op ? OR ($col = ? AND \"id\" $op ?))";
                array_push($params, $v, $v, $c['k'] ?? null);
            }
        }
        $sql = $this->select;
        if ($conds !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conds);
        }
        $sql .= ' ORDER BY ' . self::q($order) . " $dir";
        if ($order !== 'id') {
            $sql .= ", \"id\" $dir";
        }
        $sql .= ' LIMIT ' . ($limit + 1);
        $rows = array_map($this->row(...), $this->rows($sql, $params));
        $next = '';
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = $this->sign(['m' => $this->name, 'o' => $order, 'd' => $desc, 'v' => $last[$order] ?? null, 'k' => $last['id'] ?? null]);
        }
        $this->load($rows, $with);
        return [$rows, $next];
    }

    private const SEAM_SQL = ['eq' => '=', 'ne' => '!=', 'lt' => '<', 'le' => '<=', 'gt' => '>', 'ge' => '>='];

    /** find followed by load. @param list<string> $with @return array<string, mixed> */
    public function findWith(string|int $id, array $with): array
    {
        $row = $this->find($id);
        if ($with !== []) {
            $rows = [$row];
            $this->load($rows, $with);
            $row = $rows[0];
        }
        return $row;
    }

    /**
     * Adds the named relations to rows: one query per relation, whatever the
     * number of rows, relations in name order.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $with
     */
    public function load(array &$rows, array $with): void
    {
        $belongs = Models::belongs($this->m);
        foreach ($this->checkWith($with) as $name) {
            if (isset($belongs[$name])) {
                $this->loadBelongs($rows, $name, $belongs[$name]);
            } else {
                $this->loadHas($rows, Models::hasNamed($this->m, $name));
            }
        }
    }

    /** @param list<string> $with @return list<string> */
    private function checkWith(array $with): array
    {
        $names = array_values($with);
        sort($names, SORT_STRING);
        $belongs = Models::belongs($this->m);
        foreach ($names as $i => $name) {
            if ($i > 0 && $names[$i - 1] === $name) {
                throw self::invalid('/with', 'unique');
            }
            $f = $belongs[$name] ?? null;
            if ($f !== null && $f['model'] === 'account' && $this->models->accountView() !== null) {
                continue;
            }
            if ($f !== null && ($f['model'] === 'account' || !isset($this->models->models[$f['model']])
                || $this->models->models[$f['model']]['unit'] !== $this->m['unit'])) {
                $f = null;
            }
            if ($f === null && Models::hasNamed($this->m, $name) === null) {
                throw self::invalid('/with', 'enum');
            }
        }
        return $names;
    }

    private static function matchKey(mixed $v): string
    {
        return is_string($v) ? 's' . strtolower($v) : 'n' . json_encode($v);
    }

    /** Distinct non-null values of col, sorted. @param list<array<string, mixed>> $rows @return list<mixed> */
    private static function keys(array $rows, string $col): array
    {
        $out = [];
        foreach ($rows as $row) {
            $v = $row[$col] ?? null;
            if ($v === null) {
                continue;
            }
            if (is_string($v)) {
                $v = strtolower($v);
            }
            $out[self::matchKey($v)] = $v;
        }
        $out = array_values($out);
        usort($out, static fn($a, $b) => is_int($a) && is_int($b) ? $a <=> $b : strcmp((string) $a, (string) $b));
        return $out;
    }

    private function child(string $name): self
    {
        $c = new self($this->models, $name, $this->db, $this->key);
        $c->now = $this->now;
        $c->newId = $this->newId;
        return $c;
    }

    /** @param list<array<string, mixed>> $rows @param array<string, mixed> $f */
    private function loadBelongs(array &$rows, string $name, array $f): void
    {
        $ids = self::keys($rows, $f['name']);
        if ($ids === []) {
            return;
        }
        if ($f['model'] === 'account') {
            $set = new Models();
            $set->models['account'] = $this->models->accountView();
            $c = new self($set, 'account', $this->db, $this->key);
        } else {
            $c = $this->child($f['model']);
        }
        $sql = $c->select . ' WHERE "id" IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY "id" ASC';
        $found = [];
        foreach ($c->rows($sql, $ids) as $raw) {
            $r = $c->row($raw);
            $found[self::matchKey($r['id'] ?? null)] = $r;
        }
        foreach ($rows as &$row) {
            $v = $row[$f['name']] ?? null;
            if ($v !== null && isset($found[self::matchKey($v)])) {
                $row[$name] = $found[self::matchKey($v)];
            }
        }
        unset($row);
    }

    /** @param list<array<string, mixed>> $rows @param array<string, mixed> $h */
    private function loadHas(array &$rows, array $h): void
    {
        foreach ($rows as &$row) {
            $row[$h['name']] = [];
        }
        unset($row);
        $ids = self::keys($rows, 'id');
        if ($ids === []) {
            return;
        }
        $c = $this->child($h['model']);
        $cols = implode(', ', array_map(self::q(...), $c->cols));
        $order = self::q($h['order']) . ' ASC' . ($h['order'] !== 'id' ? ', "id" ASC' : '');
        $by = self::q($h['by']);
        $sql = "SELECT $cols FROM (SELECT $cols, ROW_NUMBER() OVER (PARTITION BY $by ORDER BY $order) AS \"seha_rank\" FROM "
            . self::q($c->m['table']) . " WHERE $by IN (" . implode(', ', array_fill(0, count($ids), '?')) . ')) AS "seha_part" WHERE "seha_rank" <= '
            . $h['limit'] . " ORDER BY $by ASC, \"seha_rank\" ASC";
        $byParent = [];
        foreach ($c->rows($sql, $ids) as $raw) {
            $r = $c->row($raw);
            $byParent[self::matchKey($r[$h['by']] ?? null)][] = $r;
        }
        foreach ($rows as &$row) {
            $k = self::matchKey($row['id'] ?? null);
            if (isset($byParent[$k])) {
                $row[$h['name']] = $byParent[$k];
            }
        }
        unset($row);
    }

    /** The bound form of a checked JSON value for the column type. */
    private static function bind(string $type, mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map(static fn($x) => self::bind($type, $x), $v);
        }
        if ($type === 'timestamp' && is_string($v)) {
            $t = self::parseTime($v);
            return $t === null ? $v : self::stamp($t);
        }
        return $v;
    }

    /**
     * Checks the seams and their arguments; the conditions to add: column, op, bound value.
     *
     * @param list<string> $names
     * @param array<string, mixed> $args
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    private function applySeams(array $names, array $args): array
    {
        if ($names === [] && $args === []) {
            return [];
        }
        $names = array_values($names);
        sort($names, SORT_STRING);
        foreach ($names as $i => $n) {
            if (($i > 0 && $names[$i - 1] === $n) || Models::seamNamed($this->m, $n) === null) {
                throw self::invalid('/seam', 'enum');
            }
        }
        try {
            $params = $this->models->seamParams($this->m, $names);
        } catch (ModelError) {
            throw self::invalid('/seam', 'enum');
        }
        $extra = array_values(array_diff(array_map('strval', array_keys($args)), array_keys($params)));
        if ($extra !== []) {
            sort($extra, SORT_STRING);
            throw self::invalid('/' . $extra[0], 'unknown_field');
        }
        $values = [];
        foreach ($params as $k => $c) {
            if (!array_key_exists($k, $args)) {
                throw self::invalid("/$k", 'required');
            }
            [$f] = Models::column($this->m, $c['field']);
            try {
                $values[$k] = $this->models->condValue($this->m, $f, $c['field'], $c['op'], $args[$k]);
            } catch (ModelError) {
                throw self::invalid("/$k", 'type');
            }
        }
        $out = [];
        foreach ($names as $n) {
            foreach ($this->models->seamConds($this->m, Models::seamNamed($this->m, $n)) as $c) {
                $v = $c['param'] !== '' ? $values[$c['param']] : $c['value'];
                $out[] = [$c['field'], $c['op'], self::bind($this->types[$c['field']] ?? '', $v)];
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function field(string $name): ?array
    {
        foreach ($this->m['fields'] as $f) {
            if ($f['name'] === $name) {
                return $f;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $fixed
     * @return array<string, mixed>
     */
    private function values(array $input, array $fixed, bool $create): array
    {
        $vals = [];
        foreach ($input as $k => $v) {
            $f = $this->field((string) $k);
            if ($f === null || $f['readonly']) {
                throw self::invalid("/$k", 'unknown_field');
            }
            $vals[$k] = $v;
        }
        foreach ($fixed as $k => $v) {
            $f = $this->field((string) $k);
            if ($f === null || !$f['readonly']) {
                throw new \LogicException("fixed value for $k: only readonly fields are set apart from the input");
            }
            $vals[$k] = $v;
        }
        if ($create) {
            foreach ($this->m['fields'] as $f) {
                if (!array_key_exists($f['name'], $vals) && $f['default'] !== null && $f['default'] !== 'now') {
                    $vals[$f['name']] = $f['default'];
                }
            }
        }
        return $vals;
    }

    /**
     * Inserts a row from the validated model:<m>.create input; $fixed holds the
     * readonly fields, named one by one by the controller.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $fixed
     * @return array<string, mixed>
     */
    public function create(array $input, array $fixed = []): array
    {
        $vals = $this->values($input, $fixed, true);
        $now = ($this->now)();
        $id = null;
        if (!$this->serial) {
            $id = $vals['id'] = ($this->newId)($now);
        }
        if ($this->m['timestamps']) {
            $vals['created_at'] = $vals['updated_at'] = self::stamp($now);
        }
        $keys = array_map('strval', array_keys($vals));
        sort($keys, SORT_STRING);
        $sql = 'INSERT INTO ' . self::q($this->m['table']) . ' (' . implode(', ', array_map(self::q(...), $keys)) . ') VALUES ('
            . implode(', ', array_fill(0, count($keys), '?')) . ')';
        $params = array_map(static fn($k) => $vals[$k], $keys);
        if ($this->serial) {
            $id = $this->write($sql, $params, true);
        } else {
            $this->write($sql, $params);
        }
        return $this->find($id);
    }

    /**
     * Changes the fields of the validated model:<m>.update input.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string|int $id, array $input): array
    {
        $vals = $this->values($input, [], false);
        if ($this->m['timestamps']) {
            $vals['updated_at'] = self::stamp(($this->now)());
        }
        if ($vals === []) {
            return $this->find($id);
        }
        $keys = array_map('strval', array_keys($vals));
        sort($keys, SORT_STRING);
        $sql = 'UPDATE ' . self::q($this->m['table']) . ' SET ' . implode(', ', array_map(static fn($k) => self::q($k) . ' = ?', $keys)) . ' WHERE "id" = ?';
        $params = array_map(static fn($k) => $vals[$k], $keys);
        $params[] = $id;
        if ($this->write($sql, $params) === 0) {
            throw new UnitError('resource.not_found');
        }
        return $this->find($id);
    }

    /** @return array{id: string|int} */
    public function delete(string|int $id): array
    {
        if ($this->write('DELETE FROM ' . self::q($this->m['table']) . ' WHERE "id" = ?', [$id]) === 0) {
            throw new UnitError('resource.not_found');
        }
        return ['id' => $id];
    }
}
