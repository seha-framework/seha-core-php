<?php

declare(strict_types=1);

namespace Seha\Matcho;

use Seha\I18n;
use Seha\Model\Models;

/**
 * Replaces the <field> tags of bound forms (<form model="m">) with ordinary
 * matcho before parsing, so that escaping and checking stay those of matcho.
 */
final class Fields
{
    private const MODEL_ATTR = '/ model="([^"]*)"/';
    private const FIELD = '/\G<field name="([a-z][a-z0-9_]*)">/';

    /** @return array{0: string, 1: list<string>} the new source and the bound field names */
    public static function expand(string $name, string $src, ?Models $models): array
    {
        if (!str_contains($src, '<field') && preg_match(self::MODEL_ATTR, $src) !== 1) {
            return [$src, []];
        }
        $line = static fn(int $off): int => substr_count($src, "\n", 0, $off) + 1;
        $out = '';
        $names = [];
        $bound = null;
        $kind = '';
        $i = 0;
        $n = strlen($src);
        while ($i < $n) {
            $next = strpos($src, '<', $i);
            if ($next === false) {
                $out .= substr($src, $i);
                break;
            }
            $out .= substr($src, $i, $next - $i);
            $i = $next;
            if (str_starts_with(substr($src, $i, 5), '<form') && preg_match('/\G<form\b[^>]*>/', $src, $m, 0, $i) === 1) {
                $tag = $m[0];
                $i += strlen($tag);
                if (preg_match(self::MODEL_ATTR, $tag, $a) === 1) {
                    if ($bound !== null) {
                        throw new MatchoError(I18n::f('%s.matcho:%d: bound forms cannot be nested', $name, $line($next)));
                    }
                    $parts = explode('.', $a[1], 2);
                    $k = ($parts[1] ?? '') === '' ? 'create' : $parts[1];
                    $bound = $models?->models[$parts[0]] ?? null;
                    if ($bound === null || ($k !== 'create' && $k !== 'update')) {
                        throw new MatchoError(I18n::f('%s.matcho:%d: unknown model %q', $name, $line($next), $a[1]));
                    }
                    $kind = $k;
                    $tag = implode('', explode($a[0], $tag, 2));
                }
                $out .= $tag;
            } elseif (substr($src, $i, 7) === '</form>') {
                $bound = null;
                $out .= '</form>';
                $i += 7;
            } elseif (substr($src, $i, 6) === '<field') {
                if (preg_match(self::FIELD, $src, $f, 0, $i) !== 1) {
                    throw new MatchoError(I18n::f('%s.matcho:%d: <field name="..."> expected', $name, $line($i)));
                }
                if ($bound === null) {
                    throw new MatchoError(I18n::f('%s.matcho:%d: <field> outside a form with model="..."', $name, $line($i)));
                }
                try {
                    $out .= self::html($bound, $kind, $f[1]);
                } catch (MatchoError $e) {
                    throw new MatchoError("$name.matcho:{$line($i)}: " . $e->getMessage());
                }
                $names[] = $f[1];
                $i += strlen($f[0]);
            } else {
                $out .= '<';
                $i++;
            }
        }
        return [$out, $names];
    }

    private static function attrText(string $s): string
    {
        return strtr($s, ['&' => '&amp;', '"' => '&quot;', '<' => '&lt;', '>' => '&gt;', '{' => '\{']);
    }

    /** @param array<string, mixed> $m */
    private static function html(array $m, string $kind, string $name): string
    {
        $f = null;
        foreach ($m['fields'] as $x) {
            if ($x['name'] === $name) {
                $f = $x;
            }
        }
        if ($f === null || $f['readonly']) {
            throw new MatchoError(I18n::f('field %s is not an input of model %s', $name, $m['model']));
        }
        $id = $m['model'] . '-' . $name;
        $req = $kind === 'create' && $f['required'] && $f['default'] === null ? ' required' : '';
        $b = "<label for=\"$id\">$name</label> ";
        if ($f['type'] === 'text') {
            $b .= "<textarea id=\"$id\" name=\"$name\"";
            if (($f['max_length'] ?? 0) > 0) {
                $b .= " maxlength=\"{$f['max_length']}\"";
            }
            $b .= "$req>{ form.values.$name }</textarea>";
        } elseif ($f['type'] === 'bool') {
            $in = "<input id=\"$id\" type=\"checkbox\" name=\"$name\" value=\"true\"";
            $b .= "<if form.values.$name == \"true\">$in checked><else>$in></if>";
        } elseif ($f['type'] === 'enum') {
            $b .= "<select id=\"$id\" name=\"$name\"$req><option value=\"\">-</option>";
            foreach ($f['values'] as $v) {
                if (preg_match('/^[A-Za-z0-9 _.-]+$/D', $v) !== 1) {
                    throw new MatchoError(I18n::f('field %s: value %q cannot be written by <field>; write the select by hand', $name, $v));
                }
                $b .= "<if form.values.$name == \"$v\"><option value=\"$v\" selected>$v</option><else><option value=\"$v\">$v</option></if>";
            }
            $b .= '</select>';
        } else {
            $type = $f['secret'] ? 'password' : ($f['type'] === 'int' ? 'number' : 'text');
            $b .= "<input id=\"$id\" type=\"$type\" name=\"$name\"";
            if (($f['length'] ?? 0) > 0) {
                $b .= " maxlength=\"{$f['length']}\"";
            }
            if (($f['min_length'] ?? 0) > 0) {
                $b .= " minlength=\"{$f['min_length']}\"";
            }
            if (($f['pattern'] ?? '') !== '') {
                $b .= ' pattern="' . self::attrText($f['pattern']) . '"';
            }
            if (($f['min'] ?? null) !== null) {
                $b .= " min=\"{$f['min']}\"";
            }
            if (($f['max'] ?? null) !== null) {
                $b .= " max=\"{$f['max']}\"";
            }
            $b .= $req;
            if (!$f['secret']) {
                $b .= " value=\"{ form.values.$name }\"";
            }
            $b .= '>';
        }
        return $b . "<if form.errors.$name> <small>{ form.messages.$name }</small></if>";
    }
}
