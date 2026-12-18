<?php

declare(strict_types=1);

namespace Seha\Matcho;

use Seha\I18n;
use Seha\Schema\Schema;

/**
 * The compiled views of a project (.matcho files under app/views), rendered
 * from the data a controller returns, with mandatory escaping.
 */
final class Set
{
    public const MAX_FILE_SIZE = 256 << 10;
    private const RESERVED = ['user', 'form', 'loop'];
    private const ESCAPES = ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;'];

    /** @param array<string, Template> $t */
    private function __construct(private readonly array $t)
    {
    }

    /** Compiles every .matcho file under $dir. */
    public static function load(string $dir, ?\Seha\Model\Models $models = null): self
    {
        $dir = rtrim($dir, '/');
        if (is_link($dir)) {
            throw new MatchoError(I18n::f('%s: symbolic links are not allowed', '.'));
        }
        if (!is_dir($dir)) {
            throw new MatchoError("open $dir: no such file or directory");
        }
        $files = [];
        self::walkDir($dir, '', $files);
        return self::compile($files, $models);
    }

    /** @param array<string, string> $files */
    private static function walkDir(string $dir, string $prefix, array &$files): void
    {
        $names = scandir($dir);
        if ($names === false) {
            throw new MatchoError("cannot read $dir");
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = "$dir/$name";
            $rel = $prefix . $name;
            if (is_link($path)) {
                throw new MatchoError(I18n::f('%s: symbolic links are not allowed', $rel));
            }
            if (is_dir($path)) {
                self::walkDir($path, "$rel/", $files);
                continue;
            }
            if (!str_ends_with($rel, '.matcho')) {
                continue;
            }
            clearstatcache(true, $path);
            if ((int) filesize($path) > self::MAX_FILE_SIZE) {
                throw new MatchoError(I18n::f('%s: file larger than 256 KiB', $rel));
            }
            $raw = file_get_contents($path);
            if ($raw === false) {
                throw new MatchoError("cannot read $rel");
            }
            $files[substr($rel, 0, -7)] = $raw;
        }
    }

    /** @param array<string, string> $files view sources keyed by name (without .matcho) */
    public static function compile(array $files, ?\Seha\Model\Models $models = null): self
    {
        ksort($files, SORT_STRING);
        $t = [];
        foreach ($files as $name => $src) {
            $name = (string) $name;
            if (preg_match(Parser::VIEW_NAME, $name) !== 1) {
                throw new MatchoError(I18n::f('%s: invalid view name', "$name.matcho"));
            }
            if (!mb_check_encoding($src, 'UTF-8') || str_starts_with($src, "\u{FEFF}")) {
                throw new MatchoError(I18n::f('%s: not valid UTF-8 or starts with a BOM', "$name.matcho"));
            }
            $src = str_replace(["\r\n", "\r"], "\n", $src);
            [$src, $fields] = Fields::expand($name, $src, $models);
            $t[$name] = Parser::parse($name, $src);
            $t[$name]->fields = $fields;
        }
        $s = new self($t);
        foreach ($t as $tpl) {
            if ($tpl->layout !== '' && !isset($t['layouts/' . $tpl->layout])) {
                throw new MatchoError(I18n::f('%s:%d: unknown layout %q', $tpl->file(), $tpl->useLine, $tpl->layout));
            }
            $s->partRefs($tpl, $tpl->body);
            $fills = $tpl->fills;
            ksort($fills, SORT_STRING);
            foreach ($fills as $f) {
                $s->partRefs($tpl, $f);
            }
        }
        foreach (array_keys($t) as $name) {
            if (str_starts_with((string) $name, 'parts/') || Template::isFragment((string) $name)) {
                $s->cycle((string) $name, []);
            }
        }
        return $s;
    }

    /** Reports whether a page of that name exists. */
    public function has(string $view): bool
    {
        return isset($this->t[$view]) && $this->t[$view]->kind === Template::PAGE;
    }

    /**
     * @param list<Node> $nodes
     * @param callable(Node): void $fn
     */
    private static function walk(array $nodes, callable $fn): void
    {
        foreach ($nodes as $n) {
            $fn($n);
            switch ($n->kind) {
                case 'if':
                    foreach ($n->branches as $b) {
                        self::walk($b['body'], $fn);
                    }
                    self::walk($n->els, $fn);
                    break;
                case 'each':
                    self::walk($n->body, $fn);
                    self::walk($n->empty, $fn);
                    break;
                case 'zone':
                    self::walk($n->def, $fn);
                    break;
            }
        }
    }

    /** @param list<Node> $nodes */
    private function partRefs(Template $t, array $nodes): void
    {
        self::walk($nodes, function (Node $n) use ($t): void {
            if ($n->kind === 'part' && !isset($this->t[Template::partKey($n->name)])) {
                throw new MatchoError(I18n::f('%s:%d: unknown part %q', $t->file(), $n->line, $n->name));
            }
        });
    }

    /** @param array<string, true> $seen */
    private function cycle(string $name, array $seen): void
    {
        if (isset($seen[$name])) {
            throw new MatchoError(I18n::f('%s: part includes itself', "$name.matcho"));
        }
        $seen[$name] = true;
        self::walk($this->t[$name]->body, function (Node $n) use ($seen): void {
            if ($n->kind === 'part') {
                $this->cycle(Template::partKey($n->name), $seen);
            }
        });
    }

    /** Reports whether a page, its layout or its parts hold a post form, which needs a CSRF token. */
    public function forms(string $view): bool
    {
        $t = $this->t[$view] ?? null;
        if ($t === null) {
            return false;
        }
        $found = false;
        $visit = function (array $nodes) use (&$visit, &$found): void {
            self::walk($nodes, function (Node $n) use (&$visit, &$found): void {
                if ($n->kind === 'tag') {
                    $found = $found || $n->csrf;
                } elseif ($n->kind === 'part') {
                    $visit($this->t[Template::partKey($n->name)]->body);
                }
            });
        };
        $visit($t->body);
        foreach ($t->fills as $f) {
            $visit($f);
        }
        if ($t->layout !== '') {
            $visit($this->t['layouts/' . $t->layout]->body);
        }
        return $found;
    }

    // ── render ──────────────────────────────────────────────────────────────

    /** @var array<string, mixed> */
    private array $root = [];
    /** @var list<array{0: string, 1: mixed}> */
    private array $locals = [];
    private string $csrf = '';
    private string $main = '';
    /** @var array<string, string> */
    private array $filled = [];

    /**
     * Returns the HTML of a page. $data holds the top-level names (an array or
     * an object as decoded from JSON); $csrf is written into each post form.
     */
    public function render(string $view, array|\stdClass $data, string $csrf): string
    {
        $t = $this->t[$view] ?? null;
        if ($t === null || $t->kind !== Template::PAGE) {
            throw new UnknownView('unknown view');
        }
        $this->root = $data instanceof \stdClass ? get_object_vars($data) : $data;
        $this->locals = [];
        $this->csrf = $csrf;
        $this->main = '';
        $this->filled = [];
        try {
            if ($t->layout === '') {
                return $this->nodes($t, $t->body);
            }
            $main = $this->nodes($t, $t->body);
            $fills = [];
            $names = array_keys($t->fills);
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $fills[$name] = $this->nodes($t, $t->fills[$name]);
            }
            $this->main = $main;
            $this->filled = $fills;
            $l = $this->t['layouts/' . $t->layout];
            return $this->nodes($l, $l->body);
        } finally {
            $this->root = [];
            $this->locals = [];
            $this->main = '';
            $this->filled = [];
        }
    }

    /**
     * @param list<string> $path
     * @return array{0: bool, 1: mixed} found, value
     */
    private function lookup(array $path): array
    {
        $found = false;
        $cur = null;
        for ($i = count($this->locals) - 1; $i >= 0; $i--) {
            if ($this->locals[$i][0] === $path[0]) {
                [$found, $cur] = [true, $this->locals[$i][1]];
                break;
            }
        }
        if (!$found) {
            if (!array_key_exists($path[0], $this->root)) {
                return [false, null];
            }
            $cur = $this->root[$path[0]];
        }
        foreach (array_slice($path, 1) as $seg) {
            if ($cur instanceof \stdClass) {
                if (!property_exists($cur, $seg)) {
                    return [false, null];
                }
                $cur = $cur->$seg;
            } elseif (is_array($cur) && array_is_list($cur)) {
                if (!ctype_digit($seg) || strlen($seg) > 18 || (int) $seg >= count($cur)) {
                    return [false, null];
                }
                $cur = $cur[(int) $seg];
            } elseif (is_array($cur)) {
                if (!array_key_exists($seg, $cur)) {
                    return [false, null];
                }
                $cur = $cur[$seg];
            } else {
                return [false, null];
            }
        }
        return [true, $cur];
    }

    /** @param list<string> $path */
    private function scalar(Template $t, array $path, int $line): string
    {
        [$found, $v] = $this->lookup($path);
        if (!$found) {
            return '';
        }
        $s = self::scalarText($v);
        if ($s === null) {
            throw new MatchoError(I18n::f('%s:%d: { %s } is an object or an array', $t->file(), $line, implode('.', $path)));
        }
        return $s;
    }

    private static function scalarText(mixed $v): ?string
    {
        return match (true) {
            $v === null => '',
            is_string($v) => $v,
            is_bool($v) => $v ? 'true' : 'false',
            is_int($v) => (string) $v,
            is_float($v) => self::formatFloat($v),
            default => null,
        };
    }

    /** Writes a number as JavaScript and Go's encoding/json do. */
    public static function formatFloat(float $f): string
    {
        if (is_nan($f) || is_infinite($f)) {
            return '';
        }
        if ($f == 0.0) {
            return fdiv(1.0, $f) < 0 ? '-0' : '0';
        }
        // Shortest digits that read back as the same number.
        for ($p = 0; $p < 17; $p++) {
            $e = sprintf("%.{$p}e", $f);
            if ((float) $e === $f) {
                break;
            }
        }
        $neg = $e[0] === '-';
        if ($neg) {
            $e = substr($e, 1);
        }
        [$mant, $exp] = explode('e', $e);
        $digits = rtrim(str_replace('.', '', $mant), '0');
        $exp = (int) $exp;
        $abs = abs($f);
        if ($abs < 1e-6 || $abs >= 1e21) {
            $out = $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($exp < 0 ? '-' : '+') . abs($exp);
        } else {
            $point = $exp + 1;
            if ($point <= 0) {
                $out = '0.' . str_repeat('0', -$point) . $digits;
            } elseif ($point >= strlen($digits)) {
                $out = $digits . str_repeat('0', $point - strlen($digits));
            } else {
                $out = substr($digits, 0, $point) . '.' . substr($digits, $point);
            }
        }
        return ($neg ? '-' : '') . $out;
    }

    private static function toFloat(mixed $v): ?float
    {
        return is_int($v) || is_float($v) ? (float) $v : null;
    }

    private static function truthy(bool $found, mixed $v): bool
    {
        if (!$found) {
            return false;
        }
        return match (true) {
            $v === null => false,
            is_bool($v) => $v,
            is_string($v) => $v !== '',
            is_array($v) => $v !== [],
            $v instanceof \stdClass => get_object_vars($v) !== [],
            is_int($v), is_float($v) => (float) $v != 0.0,
            default => true,
        };
    }

    /** @param array{not: bool, path: list<string>, op: string, lit: mixed, line: int} $c */
    private function test(array $c): bool
    {
        [$found, $v] = $this->lookup($c['path']);
        if ($c['op'] === '') {
            return self::truthy($found, $v) !== $c['not'];
        }
        $l = $c['lit'];
        $eq = match (true) {
            $l === null => !$found || $v === null,
            is_string($l) => $found && is_string($v) && $v === $l,
            is_bool($l) => $found && is_bool($v) && $v === $l,
            default => $found && self::toFloat($v) !== null && self::toFloat($v) === (float) $l,
        };
        return $eq === ($c['op'] === '==');
    }

    private static function safeUrl(string $u): bool
    {
        if (str_starts_with($u, '/')) {
            return !str_starts_with($u, '//') && !str_starts_with($u, '/\\');
        }
        $l = strtolower($u);
        return str_starts_with($l, 'http:') || str_starts_with($l, 'https:') || str_starts_with($l, 'mailto:');
    }

    private static function escape(string $s): string
    {
        return strtr($s, self::ESCAPES);
    }

    /** @param list<Node> $nodes */
    private function nodes(Template $t, array $nodes): string
    {
        $w = '';
        foreach ($nodes as $x) {
            switch ($x->kind) {
                case 'text':
                    $w .= $x->s;
                    break;
                case 'value':
                    $w .= self::escape($this->scalar($t, $x->path, $x->line));
                    break;
                case 'tag':
                    foreach ($x->parts as $p) {
                        if (is_string($p)) {
                            $w .= $p;
                            continue;
                        }
                        $v = '';
                        foreach ($p['pieces'] as [$lit, $path]) {
                            $v .= $path === null ? $lit : $this->scalar($t, $path, $p['line']);
                        }
                        if ($p['url'] && !self::safeUrl($v)) {
                            $v = 'about:invalid';
                        }
                        $w .= self::escape($v);
                    }
                    if ($x->csrf) {
                        $w .= '<input type="hidden" name="_csrf" value="' . self::escape($this->csrf) . '">';
                    }
                    break;
                case 'if':
                    $done = false;
                    foreach ($x->branches as $b) {
                        if ($this->test($b['cond'])) {
                            $w .= $this->nodes($t, $b['body']);
                            $done = true;
                            break;
                        }
                    }
                    if (!$done) {
                        $w .= $this->nodes($t, $x->els);
                    }
                    break;
                case 'each':
                    [$found, $v] = $this->lookup($x->path);
                    $items = [];
                    if ($found && $v !== null) {
                        if (!is_array($v) || !array_is_list($v)) {
                            throw new MatchoError(I18n::f('%s:%d: <each> on %s, which is not an array', $t->file(), $x->line, implode('.', $x->path)));
                        }
                        $items = $v;
                    }
                    if ($items === []) {
                        $w .= $this->nodes($t, $x->empty);
                        break;
                    }
                    $last = count($items) - 1;
                    foreach ($items as $i => $it) {
                        $this->locals[] = ['loop', ['number' => $i + 1, 'first' => $i === 0, 'last' => $i === $last]];
                        $this->locals[] = [$x->name, $it];
                        try {
                            $w .= $this->nodes($t, $x->body);
                        } finally {
                            array_pop($this->locals);
                            array_pop($this->locals);
                        }
                    }
                    break;
                case 'zone':
                    if ($x->name === '') {
                        $w .= $this->main;
                    } elseif (array_key_exists($x->name, $this->filled)) {
                        $w .= $this->filled[$x->name];
                    } else {
                        $w .= $this->nodes($t, $x->def);
                    }
                    break;
                case 'part':
                    $p = $this->t[Template::partKey($x->name)];
                    $w .= $this->nodes($p, $p->body);
                    break;
            }
        }
        return $w;
    }

    // ── check ───────────────────────────────────────────────────────────────

    /** @var list<array<string, Schema>> */
    private array $scopes = [];

    /**
     * Checks the names of a view against the schemas of the routes that use it:
     * GET pages give their output schema, form pages their input schema.
     *
     * @param list<array{output?: ?Schema, input?: ?Schema}> $uses
     */
    public function check(string $view, array $uses): void
    {
        $t = $this->t[$view] ?? null;
        if ($t === null || $t->kind !== Template::PAGE) {
            throw new MatchoError(I18n::f('unknown view %q', $view));
        }
        $root = [];
        $raw = [];
        $inputs = [];
        $hasInput = false;
        foreach ($uses as $u) {
            $in = $u['input'] ?? null;
            if ($in !== null) {
                $hasInput = true;
                foreach (array_keys($in->properties()) as $k) {
                    $inputs[$k] = Schema::make(['string']);
                }
            }
            $out = $u['output'] ?? null;
            if ($out === null) {
                continue;
            }
            foreach ($out->properties() as $k => $p) {
                if (in_array($k, self::RESERVED, true)) {
                    throw new MatchoError(I18n::f('view %s: the output field %q hides a reserved name', $view, $k));
                }
                $b = $p->canonical();
                if (isset($raw[$k]) && $raw[$k] !== $b) {
                    throw new MatchoError(I18n::f('view %s: field %q has different schemas in the routes that use it', $view, $k));
                }
                $raw[$k] = $b;
                $root[$k] = $p;
            }
        }
        $root['user'] = Schema::make(['object', 'null'], [
            'id' => Schema::make(['string']),
            'scopes' => Schema::make(['array'], [], Schema::make(['string'])),
        ]);
        $bound = $t->fields;
        if ($t->layout !== '') {
            $bound = array_merge($bound, $this->t['layouts/' . $t->layout]->fields);
        }
        $names = array_keys($this->t);
        sort($names, SORT_STRING);
        foreach ($names as $n) {
            if ($this->t[$n]->kind === Template::PART) {
                $bound = array_merge($bound, $this->t[$n]->fields);
            }
        }
        foreach ($bound as $f) {
            $inputs[$f] ??= Schema::make(['string']);
        }
        if ($hasInput || $bound !== []) {
            $root['form'] = Schema::make(['object'], [
                'values' => Schema::make(['object'], $inputs),
                'errors' => Schema::make(['object'], $inputs),
                'messages' => Schema::make(['object'], $inputs),
            ]);
        }
        $this->scopes = [$root];
        try {
            $this->checkNodes($t, $t->body);
            $names = array_keys($t->fills);
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $this->checkNodes($t, $t->fills[$name]);
            }
            if ($t->layout !== '') {
                $l = $this->t['layouts/' . $t->layout];
                $this->checkNodes($l, $l->body);
            }
        } finally {
            $this->scopes = [];
        }
    }

    /** @param list<string> $path */
    private function resolve(Template $t, array $path, int $line): Schema
    {
        $cur = null;
        for ($i = count($this->scopes) - 1; $i >= 0 && $cur === null; $i--) {
            $cur = $this->scopes[$i][$path[0]] ?? null;
        }
        if ($cur === null) {
            throw new MatchoError(I18n::f('%s:%d: unknown name %q', $t->file(), $line, $path[0]));
        }
        foreach (array_slice($path, 1) as $i => $seg) {
            $at = implode('.', array_slice($path, 0, $i + 1));
            if (ctype_digit($seg) && strlen($seg) <= 18 && $cur->has('array') && $cur->items() !== null) {
                $cur = $cur->items();
                continue;
            }
            $next = $cur->properties()[$seg] ?? null;
            if (!$cur->has('object') || $next === null) {
                throw new MatchoError(I18n::f('%s:%d: %q has no field %q', $t->file(), $line, $at, $seg));
            }
            $cur = $next;
        }
        return $cur;
    }

    /** @param list<string> $path */
    private function checkScalar(Template $t, array $path, int $line): void
    {
        $s = $this->resolve($t, $path, $line);
        if ($s->has('object') || $s->has('array')) {
            throw new MatchoError(I18n::f('%s:%d: { %s } is an object or an array', $t->file(), $line, implode('.', $path)));
        }
    }

    /** @param list<Node> $nodes */
    private function checkNodes(Template $t, array $nodes): void
    {
        foreach ($nodes as $x) {
            switch ($x->kind) {
                case 'value':
                    $this->checkScalar($t, $x->path, $x->line);
                    break;
                case 'tag':
                    foreach ($x->parts as $p) {
                        if (is_array($p)) {
                            foreach ($p['pieces'] as [, $path]) {
                                if ($path !== null) {
                                    $this->checkScalar($t, $path, $p['line']);
                                }
                            }
                        }
                    }
                    break;
                case 'if':
                    foreach ($x->branches as $b) {
                        $this->resolve($t, $b['cond']['path'], $b['cond']['line']);
                        $this->checkNodes($t, $b['body']);
                    }
                    $this->checkNodes($t, $x->els);
                    break;
                case 'each':
                    $s = $this->resolve($t, $x->path, $x->line);
                    if (!$s->has('array') || $s->items() === null) {
                        throw new MatchoError(I18n::f('%s:%d: <each> on %s, which is not an array', $t->file(), $x->line, implode('.', $x->path)));
                    }
                    foreach ($this->scopes as $sc) {
                        if (isset($sc[$x->name])) {
                            throw new MatchoError(I18n::f('%s:%d: loop name %q hides a visible name', $t->file(), $x->line, $x->name));
                        }
                    }
                    if ($x->name === 'loop') {
                        throw new MatchoError(I18n::f('%s:%d: loop name %q hides a visible name', $t->file(), $x->line, $x->name));
                    }
                    $this->scopes[] = [
                        $x->name => $s->items(),
                        'loop' => Schema::make(['object'], [
                            'number' => Schema::make(['integer']), 'first' => Schema::make(['boolean']), 'last' => Schema::make(['boolean']),
                        ]),
                    ];
                    try {
                        $this->checkNodes($t, $x->body);
                    } finally {
                        array_pop($this->scopes);
                    }
                    $this->checkNodes($t, $x->empty);
                    break;
                case 'zone':
                    $this->checkNodes($t, $x->def);
                    break;
                case 'part':
                    $p = $this->t[Template::partKey($x->name)];
                    $this->checkNodes($p, $p->body);
                    break;
            }
        }
    }
}
