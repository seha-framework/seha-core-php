<?php

declare(strict_types=1);

namespace Seha\Model;

use Seha\Gateway\Toml;
use Seha\I18n;

/** Models of contract/models/*.toml: strict reading, derived JSON Schemas and first stratum. */
final class Models
{
    use Vein;

    public const KINDS = ['', 'create', 'update', 'list', 'deleted', 'query', 'delete'];
    private const QUERY_NAMES = ['cursor', 'limit', 'order', 'desc'];
    public const TEXT_MAX = 65535;
    private const NAME = '/^[a-z][a-z0-9_]{0,62}$/D';
    private const RESERVED = ['id', 'created_at', 'updated_at'];
    private const TYPES = ['string', 'text', 'int', 'bool', 'timestamp', 'enum', 'ref'];
    private const ON_DELETE = ['restrict', 'cascade', 'set_null'];
    private const MODEL_KEYS = ['model', 'table', 'key', 'timestamps', 'order', 'filter', 'unit', 'verified_by', 'field', 'has', 'seam'];
    private const FIELD_KEYS = ['name', 'type', 'length', 'min_length', 'max_length', 'pattern', 'min', 'max',
        'values', 'model', 'on_delete', 'required', 'unique', 'default', 'secret', 'readonly', 'index', 'public'];

    /** @var array<string, array<string, mixed>> models by name */
    public array $models = [];

    /** @var array<string, mixed> the account as contract/account.toml extends it */
    public array $account = ['fields' => []];

    public static function load(string $root): self
    {
        $set = new self();
        $dir = "$root/contract/models";
        if (!is_dir($dir)) {
            $set->account = self::loadAccount($root);
            return $set;
        }
        $names = array_values(array_filter(scandir($dir) ?: [], static fn($n) => $n[0] !== '.'));
        sort($names, SORT_STRING);
        $errs = [];
        foreach ($names as $name) {
            $p = "$dir/$name";
            if (!str_ends_with($name, '.toml') || is_link($p) || !is_file($p)) {
                $errs[] = I18n::f('model %s: only <model>.toml files are accepted', $name);
                continue;
            }
            try {
                $m = self::parse((string) file_get_contents($p));
                if ($m['model'] . '.toml' !== $name) {
                    throw new ModelError(I18n::f('the file must be named %s.toml', $m['model']));
                }
            } catch (ModelError $e) {
                $errs[] = I18n::f('model %s: %w', substr($name, 0, -5), $e->getMessage());
                continue;
            }
            $set->models[$m['model']] = $m;
        }
        if ($errs !== []) {
            throw new ModelError(implode("\n", $errs));
        }
        $set->account = self::loadAccount($root);
        $set->check();
        return $set;
    }

    /** @return array<string, mixed> */
    public static function parse(string $src): array
    {
        try {
            $d = Toml::parse($src);
        } catch (\RuntimeException $e) {
            throw new ModelError($e->getMessage());
        }
        $unknown = array_values(array_diff(array_keys($d), self::MODEL_KEYS));
        sort($unknown, SORT_STRING);
        $fields = $d['field'] ?? [];
        if (!is_array($fields) || !array_is_list($fields)) {
            throw new ModelError(I18n::t('at least one [[field]] is required'));
        }
        foreach ($fields as $f) {
            if (!is_array($f)) {
                throw new ModelError(I18n::t('at least one [[field]] is required'));
            }
            $extra = array_values(array_diff(array_keys($f), self::FIELD_KEYS));
            sort($extra, SORT_STRING);
            foreach ($extra as $k) {
                $unknown[] = "field.$k";
            }
        }
        foreach (['has' => ['name', 'model', 'by', 'order', 'limit'], 'seam' => ['name', 'where']] as $table => $allowed) {
            $list = $d[$table] ?? [];
            if (!is_array($list) || !array_is_list($list)) {
                $unknown[] = $table;
                continue;
            }
            foreach ($list as $x) {
                $extra = is_array($x) ? array_values(array_diff(array_keys($x), $allowed)) : [''];
                sort($extra, SORT_STRING);
                foreach ($extra as $k) {
                    $unknown[] = "$table.$k";
                }
            }
        }
        if ($unknown !== []) {
            throw new ModelError(I18n::f('unknown keys: %s', implode(', ', $unknown)));
        }
        $m = [
            'model' => $d['model'] ?? '',
            'table' => ($d['table'] ?? '') !== '' ? $d['table'] : ($d['model'] ?? '') . 's',
            'key' => ($d['key'] ?? '') !== '' ? $d['key'] : 'uuid',
            'timestamps' => ($d['timestamps'] ?? false) === true,
            'order' => $d['order'] ?? [],
            'filter' => $d['filter'] ?? [],
            'unit' => $d['unit'] ?? '',
            'verified_by' => $d['verified_by'] ?? '',
            'fields' => [],
            'has' => array_map(static fn(array $h) => [
                'name' => (string) ($h['name'] ?? ''), 'model' => (string) ($h['model'] ?? ''), 'by' => (string) ($h['by'] ?? ''),
                'order' => ($h['order'] ?? '') === '' ? 'id' : (string) $h['order'],
                'limit' => ($h['limit'] ?? 0) === 0 ? self::HAS_LIMIT : (int) $h['limit'],
            ], $d['has'] ?? []),
            'seams' => array_map(static fn(array $x) => [
                'name' => (string) ($x['name'] ?? ''), 'where' => is_array($x['where'] ?? null) ? $x['where'] : [],
            ], $d['seam'] ?? []),
        ];
        $errs = [];
        if (!is_string($m['model']) || preg_match(self::NAME, $m['model']) !== 1 || str_starts_with($m['model'], 'seha_')) {
            $errs[] = I18n::f('invalid model name %q', is_string($m['model']) ? $m['model'] : '');
        }
        if (!is_string($m['table']) || preg_match(self::NAME, $m['table']) !== 1 || str_starts_with($m['table'], 'seha_')) {
            $errs[] = I18n::f('invalid table name %q', (string) $m['table']);
        }
        if ($m['key'] !== 'uuid' && $m['key'] !== 'serial') {
            $errs[] = I18n::f('key %q: uuid or serial expected', (string) $m['key']);
        }
        if ($m['verified_by'] !== '' && $m['verified_by'] !== 'sql') {
            $errs[] = I18n::f('verified_by %q: only "sql" is accepted', is_string($m['verified_by']) ? $m['verified_by'] : '');
        }
        if ($m['unit'] !== '' && (!is_string($m['unit']) || preg_match(self::NAME, $m['unit']) !== 1)) {
            $errs[] = I18n::f('invalid unit %q', (string) $m['unit']);
        }
        if ($fields === []) {
            $errs[] = I18n::t('at least one [[field]] is required');
        }
        $seen = [];
        foreach ($fields as $raw) {
            $f = self::field($raw);
            try {
                self::validateField($f);
            } catch (ModelError $e) {
                $errs[] = I18n::f('field %s: %w', (string) $f['name'], $e->getMessage());
            }
            if ($f['public']) {
                $errs[] = I18n::f('field %s: public is accepted only in contract/account.toml', (string) $f['name']);
            }
            if (isset($seen[$f['name']])) {
                $errs[] = I18n::f('field %s: declared twice', (string) $f['name']);
            }
            $seen[$f['name']] = true;
            $m['fields'][] = $f;
        }
        foreach (['order', 'filter'] as $kind) {
            foreach ($m[$kind] as $n) {
                $f = self::find($m, $n);
                $ok = ($f !== null && !$f['secret']) || $n === 'id'
                    || ($m['timestamps'] && ($n === 'created_at' || $n === 'updated_at'));
                if (!$ok) {
                    $errs[] = I18n::f('%s: %q is not a declared, non-secret field', $kind, (string) $n);
                }
            }
        }
        foreach ($m['filter'] as $n) {
            if (in_array($n, self::QUERY_NAMES, true)) {
                $errs[] = I18n::f('filter: %q is a reserved query parameter', (string) $n);
            }
        }
        foreach ($m['order'] as $n) {
            $f = self::find($m, $n);
            if ($f !== null && !$f['required'] && $f['default'] === null) {
                $errs[] = I18n::f('order: %q can be null', (string) $n);
            }
        }
        if ($errs !== []) {
            throw new ModelError(implode("\n", $errs));
        }
        return $m;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private static function field(array $d): array
    {
        return [
            'name' => $d['name'] ?? '', 'type' => $d['type'] ?? '',
            'length' => $d['length'] ?? 0, 'min_length' => $d['min_length'] ?? 0,
            'max_length' => $d['max_length'] ?? 0, 'pattern' => $d['pattern'] ?? '',
            'min' => $d['min'] ?? null, 'max' => $d['max'] ?? null, 'values' => $d['values'] ?? [],
            'model' => $d['model'] ?? '', 'on_delete' => $d['on_delete'] ?? '',
            'required' => ($d['required'] ?? false) === true, 'unique' => ($d['unique'] ?? false) === true,
            'default' => $d['default'] ?? null, 'secret' => ($d['secret'] ?? false) === true,
            'readonly' => ($d['readonly'] ?? false) === true, 'index' => ($d['index'] ?? false) === true,
            'public' => ($d['public'] ?? false) === true,
        ];
    }

    /** @param array<string, mixed> $f */
    private static function validateField(array &$f): void
    {
        $name = $f['name'];
        if (!is_string($name) || preg_match(self::NAME, $name) !== 1 || in_array($name, self::RESERVED, true)
            || str_starts_with($name, 'seha_')) {
            throw new ModelError(I18n::t('invalid or reserved name'));
        }
        $t = $f['type'];
        if (!in_array($t, self::TYPES, true)) {
            throw new ModelError(I18n::f('unknown type %q', (string) $t));
        }
        $errs = [];
        foreach ([
            [$f['length'] === 0 || $t === 'string', 'length'],
            [$f['min_length'] === 0 || $t === 'string', 'min_length'],
            [$f['pattern'] === '' || $t === 'string', 'pattern'],
            [$f['max_length'] === 0 || $t === 'text', 'max_length'],
            [($f['min'] === null && $f['max'] === null) || $t === 'int', 'min/max'],
            [$f['values'] === [] || $t === 'enum', 'values'],
            [($f['model'] === '' && $f['on_delete'] === '') || $t === 'ref', 'model/on_delete'],
        ] as [$ok, $key]) {
            if (!$ok) {
                $errs[] = I18n::f('%s is not accepted for type %s', $key, $t);
            }
        }
        if ($errs !== []) {
            throw new ModelError(implode("\n", $errs));
        }
        switch ($t) {
            case 'string':
                if (!is_int($f['length']) || $f['length'] < 1 || $f['length'] > 10485760) {
                    throw new ModelError(I18n::t('length is required (1 to 10485760)'));
                }
                if (!is_int($f['min_length']) || $f['min_length'] < 0 || $f['min_length'] > $f['length']) {
                    throw new ModelError(I18n::t('min_length must lie between 0 and length'));
                }
                if ($f['pattern'] !== '' && @preg_match('/' . str_replace('/', '\/', (string) $f['pattern']) . '/u', '') === false) {
                    throw new ModelError(I18n::f('invalid pattern: %v', (string) $f['pattern']));
                }
                break;
            case 'text':
                if ($f['max_length'] === 0) {
                    $f['max_length'] = self::TEXT_MAX;
                }
                if (!is_int($f['max_length']) || $f['max_length'] < 1 || $f['max_length'] > 10485760) {
                    throw new ModelError(I18n::t('max_length must lie between 1 and 10485760'));
                }
                break;
            case 'int':
                if (!is_int($f['min']) || !is_int($f['max']) || $f['min'] > $f['max']) {
                    throw new ModelError(I18n::t('min and max are required, min <= max'));
                }
                break;
            case 'enum':
                if ($f['values'] === []) {
                    throw new ModelError(I18n::t('values must not be empty'));
                }
                $seen = [];
                foreach ($f['values'] as $v) {
                    if (!is_string($v) || strlen($v) < 1 || strlen($v) > 64 || isset($seen[$v])) {
                        throw new ModelError(I18n::f('invalid or repeated value %q', is_string($v) ? $v : ''));
                    }
                    $seen[$v] = true;
                }
                break;
            case 'ref':
                if (!is_string($f['model']) || preg_match(self::NAME, $f['model']) !== 1) {
                    throw new ModelError(I18n::t('ref needs a model'));
                }
                if ($f['on_delete'] === '') {
                    $f['on_delete'] = 'restrict';
                }
                if (!in_array($f['on_delete'], self::ON_DELETE, true)) {
                    throw new ModelError(I18n::f('on_delete %q: restrict, cascade or set_null expected', (string) $f['on_delete']));
                }
                if ($f['on_delete'] === 'set_null' && $f['required']) {
                    throw new ModelError(I18n::t('on_delete = "set_null" needs a field that is not required'));
                }
                break;
        }
        if ($f['default'] !== null && !self::defaultOk($f)) {
            throw new ModelError(I18n::t('default does not match the type'));
        }
        if ($f['secret'] && $f['unique']) {
            throw new ModelError(I18n::t('a secret field cannot be unique'));
        }
    }

    /** @param array<string, mixed> $f */
    private static function defaultOk(array $f): bool
    {
        $v = $f['default'];
        if (is_bool($v)) {
            return $f['type'] === 'bool';
        }
        if (is_int($v)) {
            return $f['type'] === 'int' && $v >= $f['min'] && $v <= $f['max'];
        }
        if (is_string($v)) {
            return match ($f['type']) {
                'string' => mb_strlen($v) <= $f['length'],
                'text' => mb_strlen($v) <= $f['max_length'],
                'enum' => in_array($v, $f['values'], true),
                'timestamp' => $v === 'now',
                default => false,
            };
        }
        return false;
    }

    /** @param array<string, mixed> $m @return ?array<string, mixed> */
    private static function find(array $m, mixed $name): ?array
    {
        foreach ($m['fields'] as $f) {
            if ($f['name'] === $name) {
                return $f;
            }
        }
        return null;
    }

    private function check(): void
    {
        $names = array_keys($this->models);
        sort($names, SORT_STRING);
        foreach ($names as $n) {
            foreach ($this->models[$n]['fields'] as $f) {
                if ($f['type'] === 'ref' && $f['model'] !== 'account' && !isset($this->models[$f['model']])) {
                    throw new ModelError(I18n::f('model %s: field %s: unknown model %q', $n, $f['name'], $f['model']));
                }
            }
        }
        $state = [];
        $visit = function (string $n) use (&$visit, &$state): bool {
            if (($state[$n] ?? 0) === 1) {
                return true;
            }
            if (($state[$n] ?? 0) === 2 || !isset($this->models[$n])) {
                return false;
            }
            $state[$n] = 1;
            foreach ($this->models[$n]['fields'] as $f) {
                if ($f['type'] === 'ref' && $f['on_delete'] === 'cascade' && $visit($f['model'])) {
                    return true;
                }
            }
            $state[$n] = 2;
            return false;
        };
        foreach ($names as $n) {
            if ($visit($n)) {
                throw new ModelError(I18n::f('model %s: cycle of on_delete = "cascade" references', $n));
            }
        }
        $errs = [];
        foreach ($names as $n) {
            array_push($errs, ...$this->checkVein($this->models[$n]));
        }
        if ($errs !== []) {
            throw new ModelError(implode("\n", $errs));
        }
    }

    /** contract/account.toml: the columns a project adds to accounts. @return array<string, mixed> */
    public static function loadAccount(string $root): array
    {
        $p = "$root/contract/account.toml";
        if (!is_file($p)) {
            return ['fields' => []];
        }
        try {
            return self::parseAccount((string) file_get_contents($p));
        } catch (ModelError $e) {
            throw new ModelError(I18n::f('contract/account.toml: %w', $e->getMessage()));
        }
    }

    /** @return array<string, mixed> */
    public static function parseAccount(string $src): array
    {
        try {
            $d = Toml::parse($src);
        } catch (\RuntimeException $e) {
            throw new ModelError($e->getMessage());
        }
        $unknown = array_values(array_diff(array_keys($d), ['field']));
        foreach (is_array($d['field'] ?? null) ? $d['field'] : [] as $f) {
            foreach (is_array($f) ? array_diff(array_keys($f), self::FIELD_KEYS) : [] as $k) {
                $unknown[] = "field.$k";
            }
        }
        if ($unknown !== []) {
            sort($unknown, SORT_STRING);
            throw new ModelError(I18n::f('unknown keys: %s', implode(', ', $unknown)));
        }
        $errs = [];
        $seen = [];
        $fields = [];
        foreach ($d['field'] ?? [] as $raw) {
            $f = self::field($raw);
            $n = (string) $f['name'];
            $fields[] = $f;
            if (in_array($n, ['id', 'email', 'password_hash', 'scopes', 'disabled'], true)) {
                $errs[] = I18n::f('field %s: reserved by the account', $n);
                continue;
            }
            if ($f['type'] === 'ref') {
                $errs[] = I18n::f('field %s: an account field cannot be a ref', $n);
                continue;
            }
            if ($f['public'] && ($f['secret'] || $f['unique'])) {
                $errs[] = I18n::f('field %s: a public field cannot be secret or unique', $n);
                continue;
            }
            if ($f['required'] && $f['default'] === null) {
                $errs[] = I18n::f('field %s: a required account field needs a default', $n);
                continue;
            }
            if (isset($seen[$n])) {
                $errs[] = I18n::f('field %s: declared twice', $n);
                continue;
            }
            $seen[$n] = true;
            try {
                self::validateField($f);
            } catch (ModelError $e) {
                $errs[] = I18n::f('field %s: %w', $n, $e->getMessage());
            }
        }
        if ($errs !== []) {
            throw new ModelError(implode("\n", $errs));
        }
        return ['model' => 'account', 'table' => 'accounts', 'key' => 'uuid', 'timestamps' => false,
            'order' => [], 'filter' => [], 'unit' => '', 'verified_by' => '', 'fields' => $fields, 'has' => [], 'seams' => []];
    }

    public static function ref(string $model, string $kind): string
    {
        return $kind === '' ? "model:$model" : "model:$model.$kind";
    }

    /** @return ?array{0: string, 1: string} */
    public static function parseRef(string $ref): ?array
    {
        if (!str_starts_with($ref, 'model:')) {
            return null;
        }
        $rest = substr($ref, 6);
        $plus = strpos($rest, '+');
        $extra = $plus === false ? null : substr($rest, $plus + 1);
        $parts = explode('.', $plus === false ? $rest : substr($rest, 0, $plus), 2);
        $kind = $parts[1] ?? '';
        if ($extra !== null) {
            if ($kind !== '' && $kind !== 'list' && $kind !== 'query') {
                return null;
            }
            $prev = '';
            foreach (explode('+', $extra) as $x) {
                if (preg_match(self::NAME, $x) !== 1 || strcmp($x, $prev) <= 0) {
                    return null;
                }
                $prev = $x;
            }
        }
        if (in_array($kind, self::KINDS, true) && preg_match(self::NAME, $parts[0]) === 1) {
            return [$parts[0], $extra === null ? $kind : "$kind+$extra"];
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function keySchema(string $target): array
    {
        if (($this->models[$target]['key'] ?? '') === 'serial') {
            return ['type' => 'integer', 'minimum' => 1];
        }
        return ['type' => 'string', 'format' => 'uuid'];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function fieldSchema(array $f, bool $input): array
    {
        $out = match ($f['type']) {
            'string' => ['type' => 'string', 'maxLength' => $f['length']]
                + ($f['min_length'] > 0 ? ['minLength' => $f['min_length']] : [])
                + ($f['pattern'] !== '' ? ['pattern' => $f['pattern']] : []),
            'text' => ['type' => 'string', 'maxLength' => $f['max_length']],
            'int' => ['type' => 'integer', 'minimum' => $f['min'], 'maximum' => $f['max']],
            'bool' => ['type' => 'boolean'],
            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
            'enum' => ['type' => 'string', 'enum' => array_values($f['values'])],
            default => $this->keySchema($f['model']),
        };
        if ($input && $f['secret']) {
            $out['x-seha-secret'] = true;
        }
        return $out;
    }

    /** @param array<string, mixed> $props @param list<string> $required @return array<string, mixed> */
    private static function object(string $id, array $props, array $required): array
    {
        sort($required, SORT_STRING);
        return ['$id' => $id, 'type' => 'object', 'additionalProperties' => false,
            'properties' => (object) $props, 'required' => $required];
    }

    /** @return array<string, mixed> */
    public function schema(string $name, string $kind): array
    {
        $m = $this->models[$name] ?? null;
        if ($m === null) {
            throw new ModelError(I18n::f('unknown model %q', $name));
        }
        if (str_contains($kind, '+')) {
            [$base, $rest] = explode('+', $kind, 2);
            return $this->veinSchema($name, $base, explode('+', $rest));
        }
        $id = self::ref($name, $kind);
        switch ($kind) {
            case '':
                $props = ['id' => $this->keySchema($name)];
                $required = ['id'];
                if ($m['timestamps']) {
                    foreach (['created_at', 'updated_at'] as $t) {
                        $props[$t] = ['type' => 'string', 'format' => 'date-time'];
                        $required[] = $t;
                    }
                }
                foreach ($m['fields'] as $f) {
                    if ($f['secret']) {
                        continue;
                    }
                    $props[$f['name']] = $this->fieldSchema($f, false);
                    if ($f['required'] || $f['default'] !== null) {
                        $required[] = $f['name'];
                    }
                }
                return self::object($id, $props, $required);
            case 'create':
            case 'update':
                $props = [];
                $required = [];
                foreach ($m['fields'] as $f) {
                    if ($f['readonly']) {
                        continue;
                    }
                    $props[$f['name']] = $this->fieldSchema($f, true);
                    if ($kind === 'create' && $f['required'] && $f['default'] === null) {
                        $required[] = $f['name'];
                    }
                }
                return self::object($id, $props, $required);
            case 'list':
                $item = $this->schema($name, '');
                unset($item['$id']);
                return self::object($id, ['items' => ['type' => 'array', 'maxItems' => 100, 'items' => $item]], ['items']);
            case 'deleted':
                return self::object($id, ['id' => $this->keySchema($name)], ['id']);
            case 'delete':
                return self::object($id, [], []);
            case 'query':
                $orders = ['id'];
                foreach ($m['order'] as $o) {
                    if ($o !== 'id') {
                        $orders[] = $o;
                    }
                }
                $props = [
                    'cursor' => ['type' => 'string', 'maxLength' => 2048],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'order' => ['type' => 'string', 'enum' => $orders],
                    'desc' => ['type' => 'boolean'],
                ];
                foreach ($m['filter'] as $n) {
                    if ($n === 'id') {
                        $props[$n] = $this->keySchema($name);
                    } elseif ($n === 'created_at' || $n === 'updated_at') {
                        $props[$n] = ['type' => 'string', 'format' => 'date-time'];
                    } else {
                        $props[$n] = $this->fieldSchema(self::find($m, $n), false);
                    }
                }
                return self::object($id, $props, []);
        }
        throw new ModelError(I18n::f('unknown derived schema %q', $id));
    }

    /** Compact JSON as Go's encoder writes it without HTML escaping: sorted keys, no spaces. */
    public static function canonical(mixed $v): string
    {
        if ($v instanceof \stdClass) {
            $v = (array) $v;
            if ($v === []) {
                return '{}';
            }
        } elseif (is_array($v) && array_is_list($v)) {
            return '[' . implode(',', array_map([self::class, 'canonical'], $v)) . ']';
        }
        if (is_array($v)) {
            ksort($v, SORT_STRING);
            $parts = [];
            foreach ($v as $k => $x) {
                $parts[] = self::canonical((string) $k) . ':' . self::canonical($x);
            }
            return '{' . implode(',', $parts) . '}';
        }
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function table(string $model): string
    {
        return $this->models[$model]['table'] ?? $model . 's';
    }

    /** @param array<string, mixed> $added */
    public static function accountStratumToml(array $added, string $id): string
    {
        $set = (new self())->withModel($added);
        $q = static fn(string $s): string => I18n::quote($s);
        $out = "# Generated by lode cut account from contract/account.toml.\n";
        $out .= 'id          = ' . $q($id) . "\ndescription = " . $q('Account columns') . "\nreversible  = true\n";
        foreach ($set->columns('account') as $c) {
            if ($c['name'] === 'id') {
                continue;
            }
            $parts = ['name = ' . $q($c['name']), 'type = ' . $q($c['type'])];
            if (($c['length'] ?? 0) > 0) {
                $parts[] = 'length = ' . $c['length'];
            }
            foreach (['nullable', 'secret'] as $flag) {
                if (($c[$flag] ?? false) === true) {
                    $parts[] = "$flag = true";
                }
            }
            if (($c['default'] ?? null) !== null) {
                $d = $c['default'];
                $parts[] = 'default = ' . (is_bool($d) ? ($d ? 'true' : 'false') : (is_string($d) ? $q($d) : (string) $d));
            }
            $out .= "\n[[op]]\nadd_column = " . $q('accounts') . "\ncolumn = { " . implode(', ', $parts) . " }\n";
        }
        return $out;
    }

    public function stratumToml(string $name, string $id): string
    {
        $m = $this->models[$name];
        $q = static fn(string $s): string => I18n::quote($s);
        $out = "# Generated by lode cut model from contract/models/$name.toml.\n";
        $out .= 'id          = ' . $q($id) . "\ndescription = " . $q('Table ' . $m['table']) . "\nreversible  = true\n\n";
        $out .= "[[op]]\ncreate_table = " . $q($m['table']) . "\ncolumns = [\n";
        foreach ($this->columns($name) as $c) {
            $parts = ['name = ' . $q($c['name']), 'type = ' . $q($c['type'])];
            if (($c['length'] ?? 0) > 0) {
                $parts[] = 'length = ' . $c['length'];
            }
            foreach (['primary', 'unique', 'nullable', 'secret'] as $flag) {
                if (($c[$flag] ?? false) === true) {
                    $parts[] = "$flag = true";
                }
            }
            if (($c['default'] ?? null) !== null) {
                $d = $c['default'];
                $parts[] = 'default = ' . (is_bool($d) ? ($d ? 'true' : 'false') : (is_string($d) ? $q($d) : (string) $d));
            }
            if (isset($c['ref'])) {
                $parts[] = 'references = ' . $q($c['ref'] . '.id');
                $parts[] = 'on_delete = ' . $q($c['on_delete']);
            }
            $out .= '  { ' . implode(', ', $parts) . " },\n";
        }
        $out .= "]\n";
        foreach ($m['fields'] as $f) {
            if (($f['index'] || $f['type'] === 'ref') && !$f['unique']) {
                $out .= "\n[[op]]\ncreate_index = " . $q($m['table'] . '_' . $f['name'] . '_idx')
                    . "\ntable = " . $q($m['table']) . "\nkeys = [" . $q($f['name']) . "]\n";
            }
        }
        return $out;
    }

    /**
     * The columns of the model's table, in declaration order.
     *
     * @return list<array<string, mixed>>
     */
    public function columns(string $name): array
    {
        $m = $this->models[$name];
        $cols = [['name' => 'id', 'type' => $m['key'] === 'serial' ? 'bigint' : 'uuid', 'primary' => true]];
        foreach ($m['fields'] as $f) {
            $c = ['name' => $f['name'], 'unique' => $f['unique'],
                'nullable' => !$f['required'] && $f['default'] === null, 'default' => $f['default'], 'secret' => $f['secret']];
            switch ($f['type']) {
                case 'string':
                    $c += ['type' => 'string', 'length' => $f['length']];
                    break;
                case 'enum':
                    $c += ['type' => 'string', 'length' => 64];
                    break;
                case 'ref':
                    $c += ['type' => ($this->models[$f['model']]['key'] ?? '') === 'serial' ? 'bigint' : 'uuid',
                        'ref' => $this->table($f['model']), 'on_delete' => $f['on_delete']];
                    break;
                default:
                    $c['type'] = ['text' => 'text', 'int' => 'bigint', 'bool' => 'boolean', 'timestamp' => 'timestamp'][$f['type']];
            }
            $cols[] = $c;
        }
        if ($m['timestamps']) {
            $cols[] = ['name' => 'created_at', 'type' => 'timestamp', 'default' => 'now'];
            $cols[] = ['name' => 'updated_at', 'type' => 'timestamp', 'default' => 'now'];
        }
        return $cols;
    }

    /** A copy of the set with one more model, checked as a whole. */
    public function withModel(array $m): self
    {
        $s = clone $this;
        $s->models[$m['model']] = $m;
        $s->check();
        return $s;
    }

    /**
     * Replays the declarative operations of the strata and compares each table
     * with its model, models in name order: {model, column?, kind, table?}, kind
     * sql, no_table, missing, differs or extra.
     *
     * @param list<array{ops: list<array<string, mixed>>, files: array<string, string>}> $strata
     * @return list<array<string, string>>
     */
    public function disagreements(array $strata): array
    {
        $tables = [];
        $bySql = [];
        $sqlOnly = false;
        foreach ($strata as $st) {
            $override = $st['files'] !== [];
            if ($override && $st['ops'] === []) {
                $sqlOnly = true;
            }
            foreach ($st['ops'] as $op) {
                if (($op['create_table'] ?? '') !== '') {
                    $t = $op['create_table'];
                    $tables[$t] = [];
                    foreach ($op['columns'] ?? [] as $c) {
                        $tables[$t][$c['name']] = $c;
                    }
                    $bySql[$t] = ($bySql[$t] ?? false) || $override;
                } elseif (($op['drop_table'] ?? '') !== '') {
                    unset($tables[$op['drop_table']]);
                } elseif (($op['add_column'] ?? '') !== '' && isset($op['column'])) {
                    $t = $op['add_column'];
                    if (isset($tables[$t])) {
                        $tables[$t][$op['column']['name']] = $op['column'];
                    }
                    $bySql[$t] = ($bySql[$t] ?? false) || $override;
                } elseif (($op['drop_column'] ?? '') !== '' && isset($op['column'])) {
                    $t = $op['drop_column'];
                    unset($tables[$t][$op['column']['name']]);
                    $bySql[$t] = ($bySql[$t] ?? false) || $override;
                }
            }
        }
        $out = [];
        $names = array_keys($this->models);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $m = $this->models[$name];
            if (($m['verified_by'] ?? '') === 'sql') {
                continue;
            }
            if ($sqlOnly || ($bySql[$m['table']] ?? false)) {
                $out[] = ['model' => $name, 'kind' => 'sql', 'table' => $m['table']];
                continue;
            }
            $t = $tables[$m['table']] ?? null;
            if ($t === null) {
                $out[] = ['model' => $name, 'kind' => 'no_table', 'table' => $m['table']];
                continue;
            }
            $seen = [];
            foreach ($this->columns($name) as $want) {
                $seen[$want['name']] = true;
                $d = self::columnDisagrees($name, $want, $t);
                if ($d !== null) {
                    $out[] = $d;
                }
            }
            $extra = array_values(array_diff(array_map('strval', array_keys($t)), array_keys($seen)));
            sort($extra, SORT_STRING);
            foreach ($extra as $c) {
                $out[] = ['model' => $name, 'column' => $c, 'kind' => 'extra'];
            }
        }
        if (($this->account['fields'] ?? []) !== []) {
            $t = $tables['accounts'] ?? null;
            if ($sqlOnly || ($bySql['accounts'] ?? false)) {
                $out[] = ['model' => 'account', 'kind' => 'sql', 'table' => 'accounts'];
            } elseif ($t === null) {
                $out[] = ['model' => 'account', 'kind' => 'no_table', 'table' => 'accounts'];
            } else {
                $view = (new self())->withModel(['model' => 'account', 'table' => 'accounts', 'key' => 'uuid',
                    'timestamps' => false, 'order' => [], 'filter' => [], 'unit' => '', 'verified_by' => '',
                    'fields' => $this->account['fields'], 'has' => [], 'seams' => []]);
                foreach (array_slice($view->columns('account'), 1) as $want) {
                    $d = self::columnDisagrees('account', $want, $t);
                    if ($d !== null) {
                        $out[] = $d;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $want
     * @param array<string, array<string, mixed>> $t
     * @return array<string, string>|null
     */
    private static function columnDisagrees(string $model, array $want, array $t): ?array
    {
        $got = $t[$want['name']] ?? null;
        if ($got === null) {
            return ['model' => $model, 'column' => $want['name'], 'kind' => 'missing'];
        }
        $ref = isset($want['ref']) ? $want['ref'] . '.id' : '';
        $primary = ($got['primary'] ?? false) === true;
        $od = static fn($v) => ($v ?? '') === '' ? 'restrict' : $v;
        if (($got['type'] ?? '') !== $want['type'] || (int) ($got['length'] ?? 0) !== (int) ($want['length'] ?? 0)
            || $primary !== (($want['primary'] ?? false) === true)
            || (($got['unique'] ?? false) === true) !== (($want['unique'] ?? false) === true)
            || ((($got['nullable'] ?? false) === true) && !$primary) !== (($want['nullable'] ?? false) === true)
            || ($got['references'] ?? '') !== $ref
            || ($ref !== '' && $od($got['on_delete'] ?? '') !== $od($want['on_delete'] ?? ''))) {
            return ['model' => $model, 'column' => $want['name'], 'kind' => 'differs'];
        }
        return null;
    }

    /**
     * The disagreements as messages for the person who runs the check.
     *
     * @param list<array{ops: list<array<string, mixed>>, files: array<string, string>}> $strata
     * @return list<string>
     */
    public function checkStrata(array $strata): array
    {
        return array_map(static fn(array $d): string => match ($d['kind']) {
            'sql' => I18n::f('model %s: table %s is changed by SQL strata; declare verified_by = "sql" to skip the check', $d['model'], $d['table']),
            'no_table' => I18n::f('model %s: no stratum creates table %s', $d['model'], $d['table']),
            'missing' => I18n::f('model %s: column %s is missing from the strata', $d['model'], $d['column']),
            'differs' => I18n::f('model %s: column %s differs from the strata', $d['model'], $d['column']),
            default => I18n::f('model %s: column %s of the strata is not in the model', $d['model'], $d['column']),
        }, $this->disagreements($strata));
    }
}
