<?php

declare(strict_types=1);

namespace Seha\Model;

use Seha\I18n;
use Seha\Schema\Schema;

/** Relations ([[has]], ref fields) and named filters ([[seam]]) of a model. */
trait Vein
{
    public const HAS_LIMIT = 20;
    public const HAS_MAX_LIMIT = 100;
    private const SEAM_OPS = ['eq', 'ne', 'lt', 'le', 'gt', 'ge', 'in', 'null'];
    private const PARAM = '/^\$([a-z][a-z0-9_]{0,30})$/D';

    /** @param array<string, mixed> $m @return array<string, array<string, mixed>> relation name => ref field */
    public static function belongs(array $m): array
    {
        $out = [];
        foreach ($m['fields'] as $f) {
            if ($f['type'] === 'ref' && !$f['secret'] && str_ends_with($f['name'], '_id') && strlen($f['name']) > 3) {
                $out[substr($f['name'], 0, -3)] = $f;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string, mixed> $m @return array<string, mixed>|null */
    public static function hasNamed(array $m, string $name): ?array
    {
        foreach ($m['has'] as $h) {
            if ($h['name'] === $name) {
                return $h;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $m @return array<string, mixed>|null */
    public static function seamNamed(array $m, string $name): ?array
    {
        foreach ($m['seams'] as $s) {
            if ($s['name'] === $name) {
                return $s;
            }
        }
        return null;
    }

    /**
     * Whether name is an output column of m, and its field (null for id and timestamps).
     *
     * @param array<string, mixed> $m
     * @return array{0: ?array<string, mixed>, 1: bool}
     */
    public static function column(array $m, mixed $name): array
    {
        if ($name === 'id' || ($m['timestamps'] && ($name === 'created_at' || $name === 'updated_at'))) {
            return [null, true];
        }
        $f = self::find($m, $name);
        return [$f, $f !== null && !$f['secret']];
    }

    /** @param array<string, mixed> $m @return list<string> */
    private function checkVein(array $m): array
    {
        $errs = [];
        $bad = static function (string $msg) use (&$errs, $m): void {
            $errs[] = I18n::f('model %s: %w', $m['model'], $msg);
        };
        $names = array_fill_keys(array_map('strval', array_keys(self::belongs($m))), true);
        foreach ($m['has'] as $h) {
            if (preg_match(self::NAME, $h['name']) !== 1 || in_array($h['name'], self::RESERVED, true)
                || self::find($m, $h['name']) !== null || isset($names[$h['name']])) {
                $bad(I18n::f('has %s: invalid name, or already a field or relation', $h['name']));
                continue;
            }
            if (!isset($this->models[$h['model']])) {
                $bad(I18n::f('has %s: unknown model %q', $h['name'], $h['model']));
                continue;
            }
            $names[$h['name']] = true;
            $child = $this->models[$h['model']];
            $f = self::find($child, $h['by']);
            if ($f === null || $f['type'] !== 'ref' || $f['model'] !== $m['model'] || $f['secret']) {
                $bad(I18n::f('has %s: by %q must be a ref field of %s that points to %s', $h['name'], $h['by'], $h['model'], $m['model']));
            }
            if ($h['order'] !== 'id' && !in_array($h['order'], $child['order'], true)) {
                $bad(I18n::f('has %s: order %q is not in the order list of %s', $h['name'], $h['order'], $h['model']));
            }
            if ($h['limit'] < 1 || $h['limit'] > self::HAS_MAX_LIMIT) {
                $bad(I18n::f('has %s: limit must lie between 1 and 100', $h['name']));
            }
            if ($child['unit'] !== $m['unit']) {
                $bad(I18n::f('has %s: %s is served by another unit', $h['name'], $h['model']));
            }
        }
        $seen = [];
        foreach ($m['seams'] as $s) {
            if (preg_match(self::NAME, $s['name']) !== 1 || isset($seen[$s['name']])) {
                $bad(I18n::f('seam %s: invalid or repeated name', $s['name']));
                continue;
            }
            $seen[$s['name']] = true;
            try {
                $this->seamConds($m, $s);
            } catch (ModelError $e) {
                $bad(I18n::f('seam %s: %w', $s['name'], $e->getMessage()));
            }
        }
        return $errs;
    }

    /**
     * Checks a seam; its conditions in declared order: field, op, value, param.
     *
     * @param array<string, mixed> $m
     * @param array<string, mixed> $s
     * @return list<array{field: string, op: string, value: mixed, param: string}>
     */
    public function seamConds(array $m, array $s): array
    {
        if ($s['where'] === []) {
            throw new ModelError(I18n::t('where must not be empty'));
        }
        $params = [];
        $out = [];
        foreach ($s['where'] as $w) {
            $name = is_array($w) && is_string($w['field'] ?? null) ? $w['field'] : '';
            [$f, $ok] = self::column($m, $name);
            if (!$ok) {
                throw new ModelError(I18n::f('%q is not a declared, non-secret field', $name));
            }
            if (count($w) !== 2) {
                throw new ModelError(I18n::f('field %s: exactly one operator expected', $name));
            }
            $c = null;
            foreach ($w as $k => $v) {
                if ($k === 'field') {
                    continue;
                }
                if (!in_array($k, self::SEAM_OPS, true)) {
                    throw new ModelError(I18n::f('field %s: unknown operator %q', $name, (string) $k));
                }
                $c = ['field' => $name, 'op' => $k, 'value' => null, 'param' => ''];
                if (is_string($v) && preg_match(self::PARAM, $v) === 1) {
                    if ($k === 'null') {
                        throw new ModelError(I18n::f('field %s: null takes true or false', $name));
                    }
                    $c['param'] = substr($v, 1);
                    $sig = $k === 'in' ? "$name/$k" : $name;
                    if (isset($params[$c['param']]) && $params[$c['param']] !== $sig) {
                        throw new ModelError(I18n::f('parameter $%s is used with two types', $c['param']));
                    }
                    $params[$c['param']] = $sig;
                    continue;
                }
                $c['value'] = $this->condValue($m, $f, $name, $k, $v);
            }
            $out[] = $c;
        }
        return $out;
    }

    /** @param array<string, mixed> $m @param ?array<string, mixed> $f @return array<string, mixed> */
    public function condSchema(array $m, ?array $f, string $name, string $op): array
    {
        $one = match (true) {
            $f !== null => $this->fieldSchema($f, false),
            $name === 'id' => $this->keySchema($m['model']),
            default => ['type' => 'string', 'format' => 'date-time'],
        };
        return match ($op) {
            'null' => ['type' => 'boolean'],
            'in' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $one],
            default => $one,
        };
    }

    /** A literal or argument checked against the field, in JSON form. @param array<string, mixed> $m @param ?array<string, mixed> $f */
    public function condValue(array $m, ?array $f, string $name, string $op, mixed $v): mixed
    {
        $doc = json_decode((string) json_encode($this->condSchema($m, $f, $name, $op)));
        $s = Schema::compile($doc, '');
        $x = json_decode((string) json_encode($v));
        [$out, $errs] = $s->validate($x);
        if ($errs !== null) {
            throw new ModelError(I18n::f('field %s: value does not match the type', $name));
        }
        return $out;
    }

    /**
     * The parameters of the given seams, sorted, with the condition that types each one.
     *
     * @param array<string, mixed> $m
     * @param list<string> $seams
     * @return array<string, array{field: string, op: string, value: mixed, param: string}>
     */
    public function seamParams(array $m, array $seams): array
    {
        $out = [];
        foreach ($seams as $n) {
            $s = self::seamNamed($m, $n);
            if ($s === null) {
                throw new ModelError(I18n::f('unknown seam %q', $n));
            }
            foreach ($this->seamConds($m, $s) as $c) {
                if ($c['param'] !== '') {
                    $out[$c['param']] = $c;
                }
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** The account as a relation sees it: id and public fields, or null. @param array<string, mixed> $m @return array<string, mixed>|null */
    public function accountView(): ?array
    {
        $public = array_values(array_filter($this->account['fields'] ?? [], static fn($f) => $f['public']));
        if ($public === []) {
            return null;
        }
        return ['model' => 'account', 'table' => 'accounts', 'key' => 'uuid', 'timestamps' => false,
            'order' => [], 'filter' => [], 'unit' => '', 'verified_by' => '', 'fields' => $public, 'has' => [], 'seams' => []];
    }

    /** The output schema of relation rel of m, without $id. @param array<string, mixed> $m @return array<string, mixed> */
    public function relSchema(array $m, string $rel): array
    {
        $f = self::belongs($m)[$rel] ?? null;
        if ($f !== null && $f['model'] === 'account') {
            $view = $this->accountView();
            if ($view === null) {
                throw new ModelError(I18n::f('unknown relation %q', $rel));
            }
            $set = new self();
            $set->models['account'] = $view;
            $t = $set->schema('account', '');
            unset($t['$id']);
            return $t;
        }
        if ($f !== null && isset($this->models[$f['model']]) && $this->models[$f['model']]['unit'] === $m['unit']) {
            $t = $this->schema($f['model'], '');
            unset($t['$id']);
            return $t;
        }
        $h = self::hasNamed($m, $rel);
        if ($h !== null) {
            $item = $this->schema($h['model'], '');
            unset($item['$id']);
            return ['type' => 'array', 'maxItems' => $h['limit'], 'items' => $item];
        }
        throw new ModelError(I18n::f('unknown relation %q', $rel));
    }

    /** model:<m>+<rel>…, model:<m>.list+<rel>… and model:<m>.query+<seam>…. @param list<string> $extra @return array<string, mixed> */
    private function veinSchema(string $name, string $base, array $extra): array
    {
        $m = $this->models[$name];
        $id = self::ref($name, $base) . '+' . implode('+', $extra);
        switch ($base) {
            case '':
                $out = $this->schema($name, '');
                $props = (array) $out['properties'];
                foreach ($extra as $rel) {
                    if (isset($props[$rel])) {
                        throw new ModelError(I18n::f('unknown relation %q', $rel));
                    }
                    $props[$rel] = $this->relSchema($m, $rel);
                }
                $out['properties'] = (object) $props;
                $out['$id'] = $id;
                return $out;
            case 'list':
                $item = $this->veinSchema($name, '', $extra);
                unset($item['$id']);
                return self::object($id, ['items' => ['type' => 'array', 'maxItems' => 100, 'items' => $item]], ['items']);
            case 'query':
                $out = $this->schema($name, 'query');
                $props = (array) $out['properties'];
                $params = $this->seamParams($m, $extra);
                foreach ($params as $p => $c) {
                    if ($c['op'] === 'in') {
                        throw new ModelError(I18n::f('seam parameter $%s: a list cannot come from the query', $p));
                    }
                    if (isset($props[$p])) {
                        throw new ModelError(I18n::f('seam parameter $%s: already a query parameter', $p));
                    }
                    [$f] = self::column($m, $c['field']);
                    $props[$p] = $this->condSchema($m, $f, $c['field'], $c['op']);
                }
                $out['properties'] = (object) $props;
                $out['required'] = [...$out['required'], ...array_map('strval', array_keys($params))];
                $out['$id'] = $id;
                return $out;
        }
        throw new ModelError(I18n::f('unknown derived schema %q', $id));
    }
}
