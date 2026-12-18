<?php

declare(strict_types=1);

namespace Seha\Schema;

/**
 * The SEHA JSON Schema dialect: a closed subset of draft 2020-12. Same rules
 * and error codes as the Go core, so a schema behaves identically everywhere.
 */
final class Schema
{
    private const ALLOWED = [
        '$schema', '$id', 'title', 'description', 'type', 'enum', 'format',
        'properties', 'required', 'additionalProperties', 'items', 'minItems', 'maxItems',
        'minLength', 'maxLength', 'pattern', 'minimum', 'maximum', 'x-seha-secret',
    ];
    private const TYPES = ['object', 'array', 'string', 'integer', 'number', 'boolean', 'null'];
    private const BOUNDED_FORMATS = ['uuid' => 36, 'date-time' => 35, 'date' => 10, 'email' => 254];
    private const FORMATS = ['uuid', 'date-time', 'date', 'email', 'uri'];
    private const MAX_SAFE_INT = 9007199254740991;
    private const MAX_ERRORS = 50;

    /** @var list<string> */
    private array $types = [];
    /** @var list<mixed>|null */
    private ?array $enum = null;
    private string $format = '';
    /** @var array<string, Schema> */
    private array $properties = [];
    /** @var list<string> */
    private array $required = [];
    private ?Schema $items = null;
    private ?int $minItems = null;
    private ?int $maxItems = null;
    private ?int $minLength = null;
    private ?int $maxLength = null;
    private ?string $pattern = null;
    private int|float|null $minimum = null;
    private int|float|null $maximum = null;
    private mixed $raw = null;
    /** x-seha-secret: the value is never written back to a page. */
    public bool $secret = false;

    /** @var list<array{path: string, rule: string}> */
    private array $errors = [];

    public static function fromFile(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("cannot read schema $path");
        }
        try {
            $doc = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("invalid schema $path: " . $e->getMessage());
        }
        return self::compile($doc, '');
    }

    public static function compile(mixed $doc, string $at): self
    {
        if (!$doc instanceof \stdClass) {
            throw new \RuntimeException("schema$at: object expected");
        }
        $s = new self();
        $s->raw = $doc;
        $s->secret = ($doc->{'x-seha-secret'} ?? false) === true;
        foreach (get_object_vars($doc) as $k => $v) {
            if (!in_array($k, self::ALLOWED, true)) {
                throw new \RuntimeException("schema$at: unknown keyword $k");
            }
        }
        $type = $doc->type ?? null;
        $s->types = is_string($type) ? [$type] : (is_array($type) ? $type : []);
        if ($s->types === [] || array_diff($s->types, self::TYPES) !== []) {
            throw new \RuntimeException("schema$at: type is required");
        }
        $s->enum = isset($doc->enum) && is_array($doc->enum) ? $doc->enum : null;
        $s->format = isset($doc->format) && is_string($doc->format) ? $doc->format : '';
        if ($s->format !== '' && !in_array($s->format, self::FORMATS, true)) {
            throw new \RuntimeException("schema$at: unknown format {$s->format}");
        }
        foreach (['minItems', 'maxItems', 'minLength', 'maxLength'] as $k) {
            if (isset($doc->$k)) {
                if (!is_int($doc->$k) || $doc->$k < 0) {
                    throw new \RuntimeException("schema$at: $k must be a non-negative integer");
                }
                $s->$k = $doc->$k;
            }
        }
        foreach (['minimum', 'maximum'] as $k) {
            if (isset($doc->$k)) {
                $s->$k = $doc->$k;
            }
        }
        if (isset($doc->pattern)) {
            $s->pattern = '/' . str_replace('/', '\/', $doc->pattern) . '/u';
            if (@preg_match($s->pattern, '') === false) {
                throw new \RuntimeException("schema$at: invalid pattern");
            }
        }
        if (in_array('object', $s->types, true)) {
            if (($doc->additionalProperties ?? null) !== false) {
                throw new \RuntimeException("schema$at: objects require additionalProperties: false");
            }
            foreach (get_object_vars($doc->properties ?? new \stdClass()) as $name => $sub) {
                $s->properties[(string) $name] = self::compile($sub, "$at/properties/$name");
            }
            $s->required = $doc->required ?? [];
        }
        if (in_array('string', $s->types, true) && $s->maxLength === null && $s->enum === null
            && !isset(self::BOUNDED_FORMATS[$s->format])) {
            throw new \RuntimeException("schema$at: strings require maxLength");
        }
        if (in_array('array', $s->types, true)) {
            if (!isset($doc->items) || $s->maxItems === null) {
                throw new \RuntimeException("schema$at: arrays require items and maxItems");
            }
            $s->items = self::compile($doc->items, "$at/items");
        }
        return $s;
    }

    /**
     * Validates a value decoded with objects as \stdClass. Returns the
     * normalized value (strings in NFC) and the errors, null when valid.
     *
     * @return array{0: mixed, 1: list<array{path: string, rule: string}>|null}
     */
    public function validate(mixed $x): array
    {
        $this->errors = [];
        $out = $this->check($this, $x, '');
        $errs = $this->errors;
        $this->errors = [];
        return [$errs === [] ? $out : null, $errs === [] ? null : $errs];
    }

    /**
     * A schema built in code (view checks), not read from a file.
     *
     * @param list<string> $types
     * @param array<string, Schema> $properties
     */
    public static function make(array $types, array $properties = [], ?self $items = null): self
    {
        $s = new self();
        $s->types = $types;
        $s->properties = $properties;
        $s->items = $items;
        return $s;
    }

    /** @return array<string, Schema> */
    public function properties(): array
    {
        return $this->properties;
    }

    public function items(): ?self
    {
        return $this->items;
    }

    /** The source of the schema as JSON with sorted keys, to compare two schemas. */
    public function canonical(): string
    {
        $sort = static function (mixed $v) use (&$sort): mixed {
            if ($v instanceof \stdClass) {
                $a = get_object_vars($v);
                ksort($a, SORT_STRING);
                return (object) array_map($sort, $a);
            }
            return is_array($v) ? array_map($sort, $v) : $v;
        };
        return (string) json_encode($sort($this->raw), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function has(string $type): bool
    {
        return in_array($type, $this->types, true);
    }

    public function only(string $type): bool
    {
        return $this->types === [$type];
    }

    public function isScalar(): bool
    {
        return array_diff($this->types, ['string', 'integer', 'number', 'boolean', 'null']) === [];
    }

    /** Fails unless every property is a scalar or an array of scalars, as query strings require. */
    public function checkQuery(): void
    {
        if (!$this->has('object')) {
            throw new \RuntimeException('query schema: object expected');
        }
        foreach ($this->properties as $name => $p) {
            $ok = $p->has('array') ? ($p->items !== null && $p->items->isScalar()) : $p->isScalar();
            if (!$ok) {
                throw new \RuntimeException("query schema: $name: scalar or array of scalars expected");
            }
        }
    }

    /**
     * Converts query parameters (name => list of raw values, in request order)
     * to typed values and validates them.
     *
     * @param array<string, list<string>> $vals
     * @return array{0: array<string, mixed>|null, 1: list<array{path: string, rule: string}>|null, 2: bool}
     *         value, field errors, true when a scalar parameter is repeated
     */
    public static function coerceQuery(?self $s, array $vals): array
    {
        if ($vals === [] && ($s === null || $s->required === [])) {
            return [[], null, false];
        }
        ksort($vals, SORT_STRING);
        if ($s === null) {
            $errs = [];
            foreach (array_keys($vals) as $k) {
                $errs[] = ['path' => '/' . self::escape((string) $k), 'rule' => 'unknown_field'];
            }
            return [null, $errs, false];
        }
        $raw = new \stdClass();
        foreach ($vals as $k => $vs) {
            $k = (string) $k;
            $p = $s->properties[$k] ?? null;
            if ($p === null) {
                $raw->$k = $vs[0];
                continue;
            }
            if ($p->has('array')) {
                $raw->$k = array_map(static fn(string $x): mixed => self::scalar($p->items, $x), $vs);
                continue;
            }
            if (count($vs) > 1) {
                return [null, null, true];
            }
            $raw->$k = self::scalar($p, $vs[0]);
        }
        [$out, $errs] = $s->validate($raw);
        if ($errs !== null) {
            return [null, $errs, false];
        }
        return [(array) $out, null, false];
    }

    private static function scalar(?self $s, string $x): mixed
    {
        if ($s === null) {
            return $x;
        }
        if (($s->has('integer') || $s->has('number'))
            && preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?$/', $x) === 1) {
            $i = filter_var($x, FILTER_VALIDATE_INT);
            return $i !== false ? $i : (float) $x;
        }
        if ($s->has('boolean') && ($x === 'true' || $x === 'false')) {
            return $x === 'true';
        }
        return $x;
    }

    private function add(string $path, string $rule): void
    {
        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = ['path' => $path, 'rule' => $rule];
        }
    }

    private static function typeOf(mixed $x): string
    {
        return match (true) {
            $x === null => 'null',
            is_bool($x) => 'boolean',
            is_int($x) => 'integer',
            is_float($x) => floor($x) === $x && abs($x) < 1e300 ? 'integer' : 'number',
            is_string($x) => 'string',
            $x instanceof \stdClass => 'object',
            is_array($x) && array_is_list($x) => 'array',
            default => 'unknown',
        };
    }

    private function check(self $s, mixed $x, string $path): mixed
    {
        $t = self::typeOf($x);
        if (!in_array($t, $s->types, true) && !($t === 'integer' && in_array('number', $s->types, true))) {
            $this->add($path, 'type');
            return null;
        }
        if ($s->enum !== null && !in_array($x, $s->enum, false)) {
            $this->add($path, 'enum');
            return null;
        }
        return match ($t) {
            'object' => $this->object($s, $x, $path),
            'array' => $this->array($s, $x, $path),
            'string' => $this->string($s, $x, $path),
            'integer', 'number' => $this->number($s, $x, $t, $path),
            default => $x,
        };
    }

    private static function escape(string $k): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $k);
    }

    private function object(self $s, \stdClass $m, string $path): \stdClass
    {
        $out = new \stdClass();
        $vars = get_object_vars($m);
        ksort($vars, SORT_STRING);
        foreach ($vars as $k => $v) {
            $p = $path . '/' . self::escape((string) $k);
            if (!isset($s->properties[$k])) {
                $this->add($p, 'unknown_field');
                continue;
            }
            $out->$k = $this->check($s->properties[$k], $v, $p);
        }
        foreach ($s->required as $r) {
            if (!array_key_exists($r, $vars)) {
                $this->add($path . '/' . self::escape($r), 'required');
            }
        }
        return $out;
    }

    /** @param list<mixed> $a */
    private function array(self $s, array $a, string $path): ?array
    {
        if ($s->minItems !== null && count($a) < $s->minItems) {
            $this->add($path, 'minItems');
        }
        if ($s->maxItems !== null && count($a) > $s->maxItems) {
            $this->add($path, 'maxItems');
            return null;
        }
        $out = [];
        foreach ($a as $i => $e) {
            $out[] = $this->check($s->items, $e, "$path/$i");
        }
        return $out;
    }

    private function string(self $s, string $str, string $path): ?string
    {
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $str)) {
            $this->add($path, 'control_char');
            return null;
        }
        $nfc = \Normalizer::normalize($str, \Normalizer::FORM_C);
        if ($nfc === false) {
            $this->add($path, 'type');
            return null;
        }
        $n = mb_strlen($nfc, 'UTF-8');
        if ($s->minLength !== null && $n < $s->minLength) {
            $this->add($path, 'minLength');
        }
        $max = $s->maxLength ?? (self::BOUNDED_FORMATS[$s->format] ?? null);
        if ($max !== null && $n > $max) {
            $this->add($path, 'maxLength');
            return null;
        }
        if ($s->pattern !== null && preg_match($s->pattern, $nfc) !== 1) {
            $this->add($path, 'pattern');
        }
        if ($s->format !== '' && !self::validFormat($s->format, $nfc)) {
            $this->add($path, 'format');
        }
        return $nfc;
    }

    private static function validFormat(string $f, string $s): bool
    {
        switch ($f) {
            case 'uuid':
                return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $s) === 1;
            case 'date-time':
                return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $s) === 1
                    && \DateTimeImmutable::createFromFormat('Y-m-d', substr($s, 0, 10)) !== false
                    && checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4))
                    && (int) substr($s, 11, 2) < 24 && (int) substr($s, 14, 2) < 60 && (int) substr($s, 17, 2) < 60;
            case 'date':
                return preg_match('/^\d{4}-\d{2}-\d{2}$/D', $s) === 1
                    && checkdate((int) substr($s, 5, 2), (int) substr($s, 8, 2), (int) substr($s, 0, 4));
            case 'email':
                $at = strrpos($s, '@');
                return $at !== false && $at > 0 && $at <= 64 && str_contains(substr($s, $at + 1), '.')
                    && strpbrk($s, " <>\"") === false && filter_var($s, FILTER_VALIDATE_EMAIL) !== false;
            case 'uri':
                $u = parse_url($s);
                return is_array($u) && in_array($u['scheme'] ?? '', ['http', 'https'], true) && ($u['host'] ?? '') !== '';
        }
        return false;
    }

    private function number(self $s, int|float $x, string $t, string $path): int|float|null
    {
        if (is_float($x) && (is_nan($x) || is_infinite($x))) {
            $this->add($path, 'type');
            return null;
        }
        if ($t === 'integer' && abs($x) > self::MAX_SAFE_INT) {
            $this->add($path, 'range');
            return null;
        }
        if ($s->minimum !== null && $x < $s->minimum) {
            $this->add($path, 'minimum');
        }
        if ($s->maximum !== null && $x > $s->maximum) {
            $this->add($path, 'maximum');
        }
        return $x;
    }
}
