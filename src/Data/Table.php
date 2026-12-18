<?php

declare(strict_types=1);

namespace Seha\Data;

/**
 * Query builder over a declared table. Identifiers come from the declaration
 * only; values are always bound. UPDATE and DELETE without a condition are
 * refused.
 */
final class Table
{
    public const MAX_IN = 1000;
    public const MAX_LIMIT = 1000;

    /** @var array<string, true> */
    private array $cols;

    /** @var list<array{string, string, mixed}> */
    private array $where = [];

    /** @var list<string> */
    private array $order = [];

    private ?int $limit = null;
    private int $offset = 0;

    /** @param list<string> $columns */
    public function __construct(private readonly Db $db, private readonly string $name, array $columns)
    {
        self::ident($name);
        if ($columns === []) {
            throw new \InvalidArgumentException("table $name: no columns declared");
        }
        foreach ($columns as $c) {
            self::ident($c);
            $this->cols[$c] = true;
        }
    }

    private static function ident(string $s): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $s) !== 1) {
            throw new \InvalidArgumentException("invalid identifier $s");
        }
    }

    private function col(string $c): string
    {
        if (!isset($this->cols[$c])) {
            throw new \InvalidArgumentException("column $c is not declared on {$this->name}");
        }
        return '"' . $c . '"';
    }

    private const OPS = ['=', '!=', '<', '<=', '>', '>=', 'in', 'is null', 'is not null'];

    public function where(string $col, mixed $value, string $op = '='): self
    {
        $op = strtolower($op);
        if (!in_array($op, self::OPS, true)) {
            throw new \InvalidArgumentException("operator $op not allowed");
        }
        $this->col($col);
        if ($op === 'in') {
            if (!is_array($value) || $value === [] || count($value) > self::MAX_IN) {
                throw new \InvalidArgumentException('IN needs 1 to ' . self::MAX_IN . ' values');
            }
        }
        $t = clone $this;
        $t->where[] = [$col, $op, $value];
        return $t;
    }

    public function orderBy(string $col, string $dir = 'asc'): self
    {
        $dir = strtolower($dir);
        if ($dir !== 'asc' && $dir !== 'desc') {
            throw new \InvalidArgumentException('direction must be asc or desc');
        }
        $t = clone $this;
        $t->order[] = $this->col($col) . ' ' . strtoupper($dir);
        return $t;
    }

    public function limit(int $n, int $offset = 0): self
    {
        if ($n < 1 || $n > self::MAX_LIMIT || $offset < 0) {
            throw new \InvalidArgumentException('limit must be 1..' . self::MAX_LIMIT);
        }
        $t = clone $this;
        $t->limit = $n;
        $t->offset = $offset;
        return $t;
    }

    /** @return array{string, list<mixed>} */
    private function conditions(): array
    {
        if ($this->where === []) {
            return ['', []];
        }
        $parts = [];
        $args = [];
        foreach ($this->where as [$c, $op, $v]) {
            $q = $this->col($c);
            if ($op === 'in') {
                $parts[] = $q . ' IN (' . implode(', ', array_fill(0, count($v), '?')) . ')';
                array_push($args, ...array_values($v));
            } elseif ($op === 'is null' || $op === 'is not null') {
                $parts[] = $q . ' ' . strtoupper($op);
            } else {
                $parts[] = "$q $op ?";
                $args[] = $v;
            }
        }
        return [' WHERE ' . implode(' AND ', $parts), $args];
    }

    /**
     * @param list<string> $columns empty = every declared column
     * @return list<array<string, mixed>>
     */
    public function get(array $columns = []): array
    {
        $sel = implode(', ', array_map(fn($c) => $this->col($c), $columns === [] ? array_keys($this->cols) : $columns));
        [$w, $args] = $this->conditions();
        $sql = "SELECT $sel FROM \"{$this->name}\"$w";
        if ($this->order !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->order);
        }
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit . ' OFFSET ' . $this->offset;
        }
        return $this->db->select($sql, $args);
    }

    /** @return array<string, mixed>|null */
    public function first(): ?array
    {
        return $this->limit(1)->get()[0] ?? null;
    }

    public function count(): int
    {
        [$w, $args] = $this->conditions();
        $row = $this->db->first("SELECT COUNT(*) AS n FROM \"{$this->name}\"$w", $args);
        return (int) ($row['n'] ?? 0);
    }

    /** @param array<string, mixed> $row */
    public function insert(array $row): int
    {
        if ($row === []) {
            throw new \InvalidArgumentException('nothing to insert');
        }
        $cols = implode(', ', array_map(fn($c) => $this->col((string) $c), array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        return $this->db->exec("INSERT INTO \"{$this->name}\" ($cols) VALUES ($marks)", array_values($row));
    }

    /** @param array<string, mixed> $set */
    public function update(array $set): int
    {
        if ($this->where === []) {
            throw new \LogicException('UPDATE without WHERE refused');
        }
        if ($set === []) {
            throw new \InvalidArgumentException('nothing to update');
        }
        $parts = array_map(fn($c) => $this->col((string) $c) . ' = ?', array_keys($set));
        [$w, $args] = $this->conditions();
        return $this->db->exec("UPDATE \"{$this->name}\" SET " . implode(', ', $parts) . $w, [...array_values($set), ...$args]);
    }

    public function delete(): int
    {
        if ($this->where === []) {
            throw new \LogicException('DELETE without WHERE refused');
        }
        [$w, $args] = $this->conditions();
        return $this->db->exec("DELETE FROM \"{$this->name}\"$w", $args);
    }
}
