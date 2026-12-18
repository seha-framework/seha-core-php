<?php

declare(strict_types=1);

namespace Seha\Model;

/** Typed code generated from contract/models/: app/models/<model>.php. */
final class Typed
{
    private const KINDS = ['string' => 'string', 'text' => 'string', 'enum' => 'string', 'int' => 'int', 'bool' => 'bool', 'timestamp' => 'time'];
    private const PHP = ['string' => 'string', 'int' => 'int', 'bool' => 'bool', 'time' => '\DateTimeImmutable'];

    /** snake_case to the exported name: author_id -> AuthorID. */
    public static function typeName(string $s): string
    {
        $out = '';
        foreach (explode('_', $s) as $p) {
            $out .= in_array($p, ['id', 'url', 'uuid', 'ip'], true) ? strtoupper($p) : ucfirst($p);
        }
        return $out;
    }

    /** SHA-256 of the model file. */
    public static function digest(string $root, string $name): string
    {
        $raw = @file_get_contents("$root/contract/models/$name.toml");
        if ($raw === false) {
            throw new \RuntimeException("contract/models/$name.toml: cannot read");
        }
        return hash('sha256', $raw);
    }

    /**
     * What the typed code of a model holds, the same in every core: the key,
     * the declared fields, then the timestamps.
     *
     * @return array{type: string, table: string, fields: list<array{name: string, kind: string, optional: bool, hidden: bool}>}
     */
    public static function shape(Models $set, string $name): array
    {
        $m = $set->models[$name];
        $fields = [['name' => 'id', 'kind' => $m['key'] === 'serial' ? 'int' : 'string', 'optional' => false, 'hidden' => false]];
        foreach ($m['fields'] as $f) {
            $fields[] = ['name' => $f['name'], 'kind' => self::kind($set, $f),
                'optional' => !$f['required'] && $f['default'] === null, 'hidden' => (bool) $f['secret']];
        }
        if ($m['timestamps']) {
            $fields[] = ['name' => 'created_at', 'kind' => 'time', 'optional' => false, 'hidden' => false];
            $fields[] = ['name' => 'updated_at', 'kind' => 'time', 'optional' => false, 'hidden' => false];
        }
        $type = self::typeName($name);
        $rels = [];
        $bel = Models::belongs($m);
        $names = array_merge(array_keys($bel), array_map(static fn(array $h): string => $h['name'], $m['has']));
        sort($names, SORT_STRING);
        foreach ($names as $n) {
            $f = $bel[$n] ?? null;
            if ($f === null) {
                $h = Models::hasNamed($m, $n);
                $rels[] = ['name' => $n, 'type' => self::typeName($h['model']), 'many' => true, 'fields' => []];
            } elseif ($f['model'] === 'account') {
                $v = $set->accountView();
                if ($v === null) {
                    continue;
                }
                $rf = [['name' => 'id', 'kind' => 'string', 'optional' => false, 'hidden' => false]];
                foreach ($v['fields'] as $a) {
                    $rf[] = ['name' => $a['name'], 'kind' => self::kind($set, $a),
                        'optional' => !$a['required'] && $a['default'] === null, 'hidden' => false];
                }
                $rels[] = ['name' => $n, 'type' => $type . self::typeName($n), 'many' => false, 'fields' => $rf];
            } elseif (isset($set->models[$f['model']]) && $set->models[$f['model']]['unit'] === $m['unit']) {
                $rels[] = ['name' => $n, 'type' => self::typeName($f['model']), 'many' => false, 'fields' => []];
            }
        }
        $seams = [];
        $sn = array_map(static fn(array $s): string => $s['name'], $m['seams']);
        sort($sn, SORT_STRING);
        foreach ($sn as $s) {
            try {
                $params = $set->seamParams($m, [$s]);
            } catch (ModelError) {
                continue;
            }
            $ps = [];
            foreach ($params as $p => $c) {
                [$f] = Models::column($m, $c['field']);
                $kind = match (true) {
                    $c['op'] === 'null' => 'bool',
                    $f !== null => self::kind($set, $f),
                    $c['field'] === 'id' => $m['key'] === 'serial' ? 'int' : 'string',
                    default => 'time',
                };
                $ps[] = ['name' => (string) $p, 'kind' => $kind, 'list' => $c['op'] === 'in'];
            }
            $seams[] = ['name' => $s, 'params' => $ps];
        }
        return ['type' => $type, 'table' => $m['table'], 'fields' => $fields, 'relations' => $rels, 'seams' => $seams];
    }

    /** @param array<string, mixed> $f */
    private static function kind(Models $set, array $f): string
    {
        if ($f['type'] === 'ref') {
            return ($set->models[$f['model']]['key'] ?? '') === 'serial' ? 'int' : 'string';
        }
        return self::KINDS[$f['type']] ?? 'string';
    }

    /** The PHP code of a model; parameters that may be absent come last. */
    public static function source(Models $set, string $name, string $digest): string
    {
        $sh = self::shape($set, $name);
        $hidden = array_values(array_map(static fn(array $f): string => "'{$f['name']}'",
            array_filter($sh['fields'], static fn(array $f): bool => $f['hidden'])));
        $b = "<?php\n\n// Code generated by lode from contract/models/$name.toml. DO NOT EDIT.\n// digest: $digest\n\n"
            . "declare(strict_types=1);\n\nnamespace App\\Models;\n\n/** Row of table {$sh['table']}. */\nfinal class {$sh['type']}\n{\n"
            . "    public const TABLE = '{$sh['table']}';\n    public const HIDDEN = [" . implode(', ', $hidden) . "];\n\n"
            . "    public function __construct(\n";
        $fields = $sh['fields'];
        usort($fields, static fn(array $a, array $b): int => (int) $a['optional'] <=> (int) $b['optional']);
        foreach ($fields as $f) {
            $t = ($f['optional'] ? '?' : '') . self::PHP[$f['kind']];
            $attr = $f['hidden'] ? '#[\SensitiveParameter] ' : '';
            $b .= "        {$attr}public readonly $t \${$f['name']}" . ($f['optional'] ? ' = null' : '') . ",\n";
        }
        foreach ($sh['relations'] as $r) {
            if ($r['many']) {
                $b .= "        /** @var list<{$r['type']}>|null */\n        public readonly ?array \${$r['name']} = null,\n";
            } else {
                $b .= "        public readonly ?{$r['type']} \${$r['name']} = null,\n";
            }
        }
        $b .= "    ) {\n    }\n";
        foreach ($sh['seams'] as $s) {
            $args = [];
            $vals = [];
            foreach ($s['params'] as $p) {
                $args[] = ($p['list'] ? 'array' : self::PHP[$p['kind']]) . " \${$p['name']}";
                $vals[] = "'{$p['name']}' => \${$p['name']}";
            }
            $b .= "\n    /** The arguments of seam {$s['name']}. @return array<string, mixed> */\n"
                . '    public static function seam' . self::typeName($s['name']) . '(' . implode(', ', $args) . "): array\n"
                . "    {\n        return [" . implode(', ', $vals) . "];\n    }\n";
        }
        $b .= "}\n";
        foreach ($sh['relations'] as $r) {
            if ($r['fields'] === []) {
                continue;
            }
            $b .= "\n/** The account as relation {$r['name']} shows it. */\nfinal class {$r['type']}\n{\n    public function __construct(\n";
            $fields = $r['fields'];
            usort($fields, static fn(array $a, array $b): int => (int) $a['optional'] <=> (int) $b['optional']);
            foreach ($fields as $f) {
                $t = ($f['optional'] ? '?' : '') . self::PHP[$f['kind']];
                $b .= "        public readonly $t \${$f['name']}" . ($f['optional'] ? ' = null' : '') . ",\n";
            }
            $b .= "    ) {\n    }\n}\n";
        }
        return $b;
    }

    /** The digest line of a generated file, or "". */
    public static function sourceDigest(string $src): string
    {
        foreach (array_slice(explode("\n", $src), 0, 5) as $line) {
            if (str_starts_with($line, '// digest: ')) {
                return substr($line, strlen('// digest: '));
            }
        }
        return '';
    }

    public static function isPhpProject(string $root): bool
    {
        try {
            $m = is_file("$root/seha.toml") ? \Seha\Gateway\Toml::file("$root/seha.toml") : [];
        } catch (\Throwable) {
            return false;
        }
        return ($m['project']['lang'] ?? '') === 'php';
    }

    /** @return list<string> the generated files missing or older than their model file */
    public static function stale(string $root, Models $set): array
    {
        $out = [];
        $names = array_keys($set->models);
        sort($names);
        foreach ($names as $name) {
            $rel = "app/models/$name.php";
            $src = @file_get_contents("$root/$rel");
            if ($src === false || self::sourceDigest($src) !== self::digest($root, $name)) {
                $out[] = $rel;
            }
        }
        return $out;
    }

    /** Rewrites app/models/<name>.php from the current model file. */
    public static function write(string $root, Models $set, string $name): string
    {
        $rel = "app/models/$name.php";
        if (!is_dir("$root/app/models") && !mkdir("$root/app/models", 0o755, true) && !is_dir("$root/app/models")) {
            throw new \RuntimeException('cannot create app/models');
        }
        if (file_put_contents("$root/$rel", self::source($set, $name, self::digest($root, $name))) === false) {
            throw new \RuntimeException("cannot write $rel");
        }
        return $rel;
    }
}
