<?php

declare(strict_types=1);

namespace Seha\Gateway;

/**
 * Strict TOML reader for SEHA files: tables, arrays of tables, dotted keys,
 * basic and literal strings (single and multi-line), integers, floats,
 * booleans, arrays and inline tables. Dates are not accepted. Any other
 * construct, or a key defined twice, is an error.
 */
final class Toml
{
    private string $s;
    private int $i = 0;
    private int $n;
    /** @var array<string, mixed> */
    private array $root = [];
    /** @var array<string, true> */
    private array $defined = [];

    private function __construct(string $src)
    {
        if (!mb_check_encoding($src, 'UTF-8')) {
            throw new \RuntimeException('TOML: invalid UTF-8');
        }
        $this->s = str_replace("\r\n", "\n", $src);
        $this->n = strlen($this->s);
    }

    /** @return array<string, mixed> */
    public static function parse(string $src): array
    {
        $p = new self($src);
        $p->document();
        return $p->root;
    }

    /** @return array<string, mixed> */
    public static function file(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("cannot read $path");
        }
        try {
            return self::parse($raw);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException("$path: " . $e->getMessage());
        }
    }

    private function fail(string $msg): never
    {
        $line = substr_count(substr($this->s, 0, $this->i), "\n") + 1;
        throw new \RuntimeException("TOML line $line: $msg");
    }

    private function ws(): void
    {
        while ($this->i < $this->n && ($this->s[$this->i] === ' ' || $this->s[$this->i] === "\t")) {
            $this->i++;
        }
    }

    private function endOfLine(): void
    {
        $this->ws();
        if ($this->i < $this->n && $this->s[$this->i] === '#') {
            $this->comment();
        }
        if ($this->i < $this->n) {
            if ($this->s[$this->i] !== "\n") {
                $this->fail('unexpected character ' . json_encode($this->s[$this->i]));
            }
            $this->i++;
        }
    }

    private function comment(): void
    {
        $end = strpos($this->s, "\n", $this->i);
        $end = $end === false ? $this->n : $end;
        $text = substr($this->s, $this->i, $end - $this->i);
        if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) === 1) {
            $this->fail('control character in comment');
        }
        $this->i = $end;
    }

    /** Skips blank lines, comments and new lines (inside arrays). */
    private function blank(): void
    {
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            if ($c === ' ' || $c === "\t" || $c === "\n") {
                $this->i++;
            } elseif ($c === '#') {
                $this->comment();
            } else {
                return;
            }
        }
    }

    private function document(): void
    {
        $table = &$this->root;
        $prefix = '';
        while (true) {
            $this->blank();
            if ($this->i >= $this->n) {
                return;
            }
            if ($this->s[$this->i] === '[') {
                $array = substr($this->s, $this->i, 2) === '[[';
                $this->i += $array ? 2 : 1;
                $this->ws();
                $path = $this->keyPath();
                $this->ws();
                if (substr($this->s, $this->i, $array ? 2 : 1) !== ($array ? ']]' : ']')) {
                    $this->fail('unterminated table header');
                }
                $this->i += $array ? 2 : 1;
                $this->endOfLine();
                unset($table);
                $table = &$this->openTable($path, $array);
                $prefix = implode("\x00", $path) . ($array ? "\x00#" . count($this->lookup($path)) : '');
                continue;
            }
            $path = $this->keyPath();
            $this->ws();
            if (($this->s[$this->i] ?? '') !== '=') {
                $this->fail('"=" expected');
            }
            $this->i++;
            $this->ws();
            $value = $this->value();
            $this->assign($table, $path, $value, $prefix);
            $this->endOfLine();
        }
    }

    /** @param list<string> $path */
    private function lookup(array $path): array
    {
        $t = $this->root;
        foreach ($path as $k) {
            $t = $t[$k] ?? [];
        }
        return is_array($t) ? $t : [];
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    private function &openTable(array $path, bool $array): array
    {
        $t = &$this->root;
        $last = count($path) - 1;
        foreach ($path as $n => $k) {
            if ($n < $last) {
                if (!isset($t[$k])) {
                    $t[$k] = [];
                }
                if (!is_array($t[$k])) {
                    $this->fail("key $k is not a table");
                }
                if (array_is_list($t[$k]) && $t[$k] !== []) {
                    $t = &$t[$k][count($t[$k]) - 1];
                } else {
                    $t = &$t[$k];
                }
                continue;
            }
            $id = implode("\x00", $path);
            if ($array) {
                if (isset($t[$k]) && (!is_array($t[$k]) || !array_is_list($t[$k]) || isset($this->defined["T$id"]))) {
                    $this->fail("$k is not an array of tables");
                }
                $this->defined["A$id"] = true;
                $t[$k][] = [];
                $t = &$t[$k][count($t[$k]) - 1];
            } else {
                if (isset($this->defined["T$id"]) || isset($this->defined["A$id"]) || isset($this->defined["K$id"])) {
                    $this->fail("table $k defined twice");
                }
                $this->defined["T$id"] = true;
                if (!isset($t[$k])) {
                    $t[$k] = [];
                }
                if (!is_array($t[$k])) {
                    $this->fail("key $k is not a table");
                }
                $t = &$t[$k];
            }
        }
        return $t;
    }

    /**
     * @param array<string, mixed> $table
     * @param list<string> $path
     */
    private function assign(array &$table, array $path, mixed $value, string $prefix): void
    {
        $t = &$table;
        $last = count($path) - 1;
        foreach ($path as $n => $k) {
            $id = 'K' . $prefix . "\x00" . implode("\x00", array_slice($path, 0, $n + 1));
            if ($n < $last) {
                if (isset($t[$k]) && (!is_array($t[$k]) || !isset($this->defined[$id . '.']))) {
                    $this->fail("key $k defined twice");
                }
                $this->defined[$id . '.'] = true;
                $t[$k] ??= [];
                $t = &$t[$k];
                continue;
            }
            if (array_key_exists($k, $t)) {
                $this->fail("key $k defined twice");
            }
            $t[$k] = $value;
        }
    }

    /** @return list<string> */
    private function keyPath(): array
    {
        $path = [$this->key()];
        while (true) {
            $this->ws();
            if (($this->s[$this->i] ?? '') !== '.') {
                return $path;
            }
            $this->i++;
            $this->ws();
            $path[] = $this->key();
        }
    }

    private function key(): string
    {
        $c = $this->s[$this->i] ?? '';
        if ($c === '"') {
            return $this->basicString();
        }
        if ($c === "'") {
            return $this->literalString();
        }
        if (preg_match('/\G[A-Za-z0-9_-]+/', $this->s, $m, 0, $this->i) !== 1) {
            $this->fail('key expected');
        }
        $this->i += strlen($m[0]);
        return $m[0];
    }

    private function value(): mixed
    {
        $c = $this->s[$this->i] ?? '';
        if (substr($this->s, $this->i, 3) === '"""') {
            return $this->multiBasic();
        }
        if (substr($this->s, $this->i, 3) === "'''") {
            return $this->multiLiteral();
        }
        switch ($c) {
            case '"':
                return $this->basicString();
            case "'":
                return $this->literalString();
            case '[':
                return $this->arrayValue();
            case '{':
                return $this->inlineTable();
        }
        foreach (['true' => true, 'false' => false] as $word => $v) {
            if (substr($this->s, $this->i, strlen($word)) === $word && preg_match('/\G[A-Za-z0-9_]/', $this->s, $m, 0, $this->i + strlen($word)) !== 1) {
                $this->i += strlen($word);
                return $v;
            }
        }
        if (preg_match('/\G[+-]?(?:0|[1-9](?:_?[0-9])*)(?:\.[0-9](?:_?[0-9])*)?(?:[eE][+-]?[0-9](?:_?[0-9])*)?(?![0-9A-Za-z:_.-])/', $this->s, $m, 0, $this->i) === 1) {
            $this->i += strlen($m[0]);
            $num = str_replace('_', '', $m[0]);
            if (preg_match('/[.eE]/', $num) === 1) {
                return (float) $num;
            }
            $int = filter_var($num, FILTER_VALIDATE_INT);
            if ($int === false) {
                $this->fail('integer out of range');
            }
            return $int;
        }
        $this->fail('value expected (dates and special numbers are not accepted)');
    }

    private function basicString(): string
    {
        $this->i++;
        $out = '';
        while (true) {
            if ($this->i >= $this->n || $this->s[$this->i] === "\n") {
                $this->fail('unterminated string');
            }
            $c = $this->s[$this->i];
            if ($c === '"') {
                $this->i++;
                return $out;
            }
            if ($c === '\\') {
                $out .= $this->escape();
                continue;
            }
            if (ord($c) < 0x20 && $c !== "\t" || $c === "\x7F") {
                $this->fail('control character in string');
            }
            $out .= $c;
            $this->i++;
        }
    }

    private function escape(): string
    {
        $c = $this->s[$this->i + 1] ?? '';
        $this->i += 2;
        $simple = ['b' => "\x08", 't' => "\t", 'n' => "\n", 'f' => "\f", 'r' => "\r", '"' => '"', '\\' => '\\'];
        if (isset($simple[$c])) {
            return $simple[$c];
        }
        $len = $c === 'u' ? 4 : ($c === 'U' ? 8 : 0);
        if ($len === 0) {
            $this->fail('invalid escape');
        }
        $hex = substr($this->s, $this->i, $len);
        if (strlen($hex) !== $len || !ctype_xdigit($hex)) {
            $this->fail('invalid unicode escape');
        }
        $this->i += $len;
        $cp = hexdec($hex);
        if ($cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
            $this->fail('invalid code point');
        }
        return mb_chr((int) $cp, 'UTF-8');
    }

    private function literalString(): string
    {
        $end = strpos($this->s, "'", $this->i + 1);
        $nl = strpos($this->s, "\n", $this->i + 1);
        if ($end === false || ($nl !== false && $nl < $end)) {
            $this->fail('unterminated string');
        }
        $out = substr($this->s, $this->i + 1, $end - $this->i - 1);
        $this->i = $end + 1;
        return $out;
    }

    private function multiBasic(): string
    {
        $this->i += 3;
        if (($this->s[$this->i] ?? '') === "\n") {
            $this->i++;
        }
        $out = '';
        while (true) {
            if ($this->i >= $this->n) {
                $this->fail('unterminated string');
            }
            if (substr($this->s, $this->i, 3) === '"""') {
                $this->i += 3;
                while (($this->s[$this->i] ?? '') === '"' && strlen($out) >= 0) {
                    $out .= '"';
                    $this->i++;
                }
                return $out;
            }
            $c = $this->s[$this->i];
            if ($c === '\\') {
                if (preg_match('/\G\\\\[ \t]*\n[ \t\n]*/', $this->s, $m, 0, $this->i) === 1) {
                    $this->i += strlen($m[0]);
                    continue;
                }
                $out .= $this->escape();
                continue;
            }
            $out .= $c;
            $this->i++;
        }
    }

    private function multiLiteral(): string
    {
        $start = $this->i + 3;
        if (($this->s[$start] ?? '') === "\n") {
            $start++;
        }
        $end = strpos($this->s, "'''", $start);
        if ($end === false) {
            $this->fail('unterminated string');
        }
        $this->i = $end + 3;
        return substr($this->s, $start, $end - $start);
    }

    /** @return list<mixed> */
    private function arrayValue(): array
    {
        $this->i++;
        $out = [];
        while (true) {
            $this->blank();
            if (($this->s[$this->i] ?? '') === ']') {
                $this->i++;
                return $out;
            }
            $out[] = $this->value();
            $this->blank();
            $c = $this->s[$this->i] ?? '';
            if ($c === ',') {
                $this->i++;
                continue;
            }
            if ($c !== ']') {
                $this->fail('"," or "]" expected');
            }
        }
    }

    /** @return array<string, mixed> */
    private function inlineTable(): array
    {
        $this->i++;
        $out = [];
        $this->ws();
        if (($this->s[$this->i] ?? '') === '}') {
            $this->i++;
            return $out;
        }
        while (true) {
            $this->ws();
            $path = $this->keyPath();
            $this->ws();
            if (($this->s[$this->i] ?? '') !== '=') {
                $this->fail('"=" expected');
            }
            $this->i++;
            $this->ws();
            $t = &$out;
            foreach (array_slice($path, 0, -1) as $k) {
                $t[$k] ??= [];
                if (!is_array($t[$k])) {
                    $this->fail("key $k defined twice");
                }
                $t = &$t[$k];
            }
            $k = $path[count($path) - 1];
            if (array_key_exists($k, $t)) {
                $this->fail("key $k defined twice");
            }
            $t[$k] = $this->value();
            unset($t);
            $this->ws();
            $c = $this->s[$this->i] ?? '';
            $this->i++;
            if ($c === '}') {
                return $out;
            }
            if ($c !== ',') {
                $this->fail('"," or "}" expected');
            }
        }
    }
}
