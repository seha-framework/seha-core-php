<?php

declare(strict_types=1);

namespace Seha\Matcho;

use Seha\I18n;

/** Reads one .matcho source into a Template; refuses anything outside the language. */
final class Parser
{
    public const IDENT = '/^[A-Za-z_][A-Za-z0-9_]*$/D';
    public const VIEW_NAME = '/^[a-z0-9_-]+(\/[a-z0-9_-]+)*$/D';
    private const SEG = '/^([A-Za-z_][A-Za-z0-9_]*|[0-9]+)$/D';
    private const ZONE = '/^[a-z][a-z0-9_-]*$/D';
    private const INT = '/^-?(0|[1-9][0-9]{0,15})$/D';
    private const NAME_ATTR = '/^(layout|zone|name)="([^"]*)"$/D';
    private const MAX_DEPTH = 32;
    private const URL_ATTRS = ['href' => true, 'src' => true, 'action' => true, 'formaction' => true, 'poster' => true, 'cite' => true];
    private const CONTROLS = ['if' => true, 'elif' => true, 'else' => true, 'each' => true, 'empty' => true,
        'use' => true, 'fill' => true, 'zone' => true, 'part' => true,
        '/if' => true, '/each' => true, '/fill' => true, '/zone' => true];

    private int $n;
    /** @var list<array<string, mixed>> */
    private array $toks = [];
    /** @var list<array{0: int, 1: int}> ranges removed from text by the line rules */
    private array $del = [];
    /** @var list<array{0: int, 1: int}> */
    private array $ctlSpans = [];
    private int $textStart = 0;

    private function __construct(private readonly Template $t, private readonly string $src)
    {
        $this->n = strlen($src);
    }

    public static function parse(string $name, string $src): Template
    {
        $p = new self(new Template($name), $src);
        $p->scan();
        $p->lineRules();
        $p->build();
        return $p->t;
    }

    private function line(int $off): int
    {
        return substr_count($this->src, "\n", 0, $off) + 1;
    }

    private function err(int $off, string $format, mixed ...$a): MatchoError
    {
        return new MatchoError(I18n::f('%s:%d: ' . $format, $this->t->file(), $this->line($off), ...$a));
    }

    /** Go's strings.TrimSpace for ASCII text. */
    public static function trim(string $s): string
    {
        return trim($s, " \t\n\v\f\r");
    }

    /** @return list<string>|null */
    public static function parsePath(string $s): ?array
    {
        $parts = explode('.', $s);
        if (preg_match(self::IDENT, $parts[0]) !== 1) {
            return null;
        }
        foreach (array_slice($parts, 1) as $x) {
            if (preg_match(self::SEG, $x) !== 1) {
                return null;
            }
        }
        return $parts;
    }

    private function flush(int $end): void
    {
        if ($end > $this->textStart) {
            $this->toks[] = ['kind' => 'text', 'start' => $this->textStart, 'end' => $end];
        }
    }

    private function scan(): void
    {
        $src = $this->src;
        $n = $this->n;
        $i = 0;
        while ($i < $n) {
            $c = $src[$i];
            if ($c === '\\' && $i + 1 < $n && $src[$i + 1] === '{') {
                $this->flush($i);
                $this->toks[] = ['kind' => 'lit', 'start' => $i, 'end' => $i + 2, 's' => '{'];
                $i += 2;
                $this->textStart = $i;
            } elseif ($c === '{') {
                $j = strpos($src, '}', $i);
                $nl = strpos($src, "\n", $i);
                if ($j === false || ($nl !== false && $nl < $j)) {
                    throw $this->err($i, 'unexpected "{" (write \{ for a literal brace)');
                }
                $inner = self::trim(substr($src, $i + 1, $j - $i - 1));
                $path = self::parsePath($inner);
                if ($path === null) {
                    throw $this->err($i, 'invalid path %q', $inner);
                }
                $this->flush($i);
                $this->toks[] = ['kind' => 'value', 'start' => $i, 'end' => $j + 1, 'path' => $path];
                $i = $j + 1;
                $this->textStart = $i;
            } elseif ($c === '<' && substr_compare($src, '<!--', $i, 4) === 0) {
                $end = strpos($src, '-->', $i + 4);
                if ($end === false) {
                    throw $this->err($i, 'unterminated HTML comment');
                }
                $k = strpos(substr($src, $i, $end - $i), '{');
                if ($k !== false) {
                    throw $this->err($i + $k, '"{" is not allowed in an HTML comment');
                }
                $i = $end + 3;
            } elseif ($c === '<' && (substr_compare($src, '<{', $i, 2) === 0 || substr_compare($src, '</{', $i, 3) === 0)) {
                throw $this->err($i, 'a value is not allowed in a tag or attribute name');
            } elseif ($c === '<') {
                $ok = $this->control($i);
                if ($ok > 0) {
                    $i = $ok;
                    $this->textStart = $i;
                    continue;
                }
                if ($i + 1 < $n && ($src[$i + 1] === '!' || $src[$i + 1] === '/')) {
                    $end = strpos($src, '>', $i);
                    if ($end === false) {
                        throw $this->err($i, 'unterminated tag');
                    }
                    $k = strpos(substr($src, $i, $end - $i), '{');
                    if ($k !== false) {
                        throw $this->err($i + $k, 'a value is not allowed in a tag or attribute name');
                    }
                    $i = $end + 1;
                    continue;
                }
                if ($i + 1 < $n && self::isLetter($src[$i + 1])) {
                    [$end, $tag] = $this->startTag($i);
                    if ($tag !== null) {
                        $this->flush($i);
                        $this->toks[] = ['kind' => 'tag', 'start' => $i, 'end' => $end, 'tag' => $tag];
                        $this->textStart = $end;
                    }
                    $i = $end;
                    continue;
                }
                $i++;
            } else {
                $i++;
            }
        }
        $this->flush($n);
    }

    private static function isLetter(string $c): bool
    {
        return ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z');
    }

    private static function isSpace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\f";
    }

    /** Reads a matcho tag at $i; returns the offset after it, or 0 when the text at $i is not one. */
    private function control(int $i): int
    {
        $src = $this->src;
        $n = $this->n;
        $j = $i + 1;
        if ($j < $n && $src[$j] === '/') {
            $j++;
        }
        while ($j < $n && $src[$j] >= 'a' && $src[$j] <= 'z') {
            $j++;
        }
        $name = substr($src, $i + 1, $j - $i - 1);
        if (!isset(self::CONTROLS[$name]) || $j >= $n || ($src[$j] !== ' ' && $src[$j] !== '>')) {
            return 0;
        }
        if ($name === 'use' && substr($src, $j, 8) !== ' layout=') {
            return 0;
        }
        $k = $j;
        $quoted = false;
        while ($k < $n && ($quoted || $src[$k] !== '>')) {
            if ($src[$k] === '"') {
                $quoted = !$quoted;
            }
            if ($src[$k] === "\n") {
                throw $this->err($i, 'tags may not span lines');
            }
            $k++;
        }
        if ($k >= $n) {
            throw $this->err($i, 'unterminated tag');
        }
        $inner = self::trim(substr($src, $j, $k - $j));
        $tok = ['kind' => 'ctl', 'start' => $i, 'end' => $k + 1, 'ctl' => $name, 'arg' => ''];
        $bad = fn() => $this->err($i, 'invalid <%s> tag', $name);
        switch ($name) {
            case 'if':
            case 'elif':
                $c = self::parseCond($inner);
                if ($c === null) {
                    throw $this->err($i, 'invalid condition %q', $inner);
                }
                $c['line'] = $this->line($i);
                $tok['cond'] = $c;
                break;
            case 'each':
                $f = preg_split('/[ \t\n\v\f\r]+/', $inner, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if (count($f) !== 3 || $f[1] !== 'in' || preg_match(self::IDENT, $f[0]) !== 1 || self::parsePath($f[2]) === null) {
                    throw $bad();
                }
                $tok['each'] = [$f[0], $f[2]];
                break;
            case 'use':
            case 'fill':
            case 'part':
                $want = ['use' => 'layout', 'fill' => 'zone', 'part' => 'name'][$name];
                if (preg_match(self::NAME_ATTR, $inner, $m) !== 1 || $m[1] !== $want) {
                    throw $bad();
                }
                if (($name === 'fill' && preg_match(self::ZONE, $m[2]) !== 1)
                    || ($name !== 'fill' && preg_match(self::VIEW_NAME, $m[2]) !== 1)) {
                    throw $bad();
                }
                $tok['arg'] = $m[2];
                break;
            case 'zone':
                if ($inner !== '') {
                    if (preg_match(self::NAME_ATTR, $inner, $m) !== 1 || $m[1] !== 'name' || preg_match(self::ZONE, $m[2]) !== 1) {
                        throw $bad();
                    }
                    $tok['arg'] = $m[2];
                }
                break;
            default:
                if ($inner !== '') {
                    throw $bad();
                }
        }
        $this->flush($i);
        $this->toks[] = $tok;
        $this->ctlSpans[] = [$i, $k + 1];
        return $k + 1;
    }

    /** @return array{not: bool, path: list<string>, op: string, lit: mixed, line: int}|null */
    private static function parseCond(string $s): ?array
    {
        $c = ['not' => false, 'path' => [], 'op' => '', 'lit' => null, 'line' => 0];
        if (str_starts_with($s, 'not ')) {
            $c['not'] = true;
            $s = self::trim(substr($s, 4));
        }
        $left = $s;
        foreach (['==', '!='] as $op) {
            $at = strpos($s, $op);
            if ($at !== false) {
                if ($c['not']) {
                    return null;
                }
                $left = self::trim(substr($s, 0, $at));
                $c['op'] = $op;
                [$ok, $lit] = self::parseLiteral(self::trim(substr($s, $at + 2)));
                if (!$ok) {
                    return null;
                }
                $c['lit'] = $lit;
                break;
            }
        }
        $path = self::parsePath($left);
        if ($path === null) {
            return null;
        }
        $c['path'] = $path;
        return $c;
    }

    /** @return array{0: bool, 1: mixed} */
    private static function parseLiteral(string $s): array
    {
        $n = strlen($s);
        if ($s === 'true') {
            return [true, true];
        }
        if ($s === 'false') {
            return [true, false];
        }
        if ($s === 'null') {
            return [true, null];
        }
        if ($n >= 2 && $s[0] === '"' && $s[$n - 1] === '"' && strpbrk(substr($s, 1, $n - 2), "\"\\") === false) {
            return [true, substr($s, 1, $n - 2)];
        }
        if (preg_match(self::INT, $s) === 1) {
            return [true, (int) $s];
        }
        return [false, null];
    }

    /**
     * Reads an HTML start tag at $i. Returns a tag node only when the tag holds
     * values or is a post form; otherwise the tag stays plain text.
     *
     * @return array{0: int, 1: ?Node}
     */
    private function startTag(int $i): array
    {
        $src = $this->src;
        $n = $this->n;
        $j = $i + 1;
        while ($j < $n && (self::isLetter($src[$j]) || ($src[$j] >= '0' && $src[$j] <= '9') || $src[$j] === '-' || $src[$j] === ':')) {
            $j++;
        }
        $name = strtolower(substr($src, $i + 1, $j - $i - 1));
        if ($j < $n && $src[$j] === '{') {
            throw $this->err($j, 'a value is not allowed in a tag or attribute name');
        }
        if ($name === 'style') {
            throw $this->err($i, '<style> is not allowed, use a file in public/');
        }
        $tg = new Node('tag');
        $dynamic = false;
        $litStart = $i;
        $selfClosing = false;
        while (true) {
            while ($j < $n && self::isSpace($src[$j])) {
                $j++;
            }
            if ($j >= $n) {
                throw $this->err($i, 'unterminated tag');
            }
            if ($src[$j] === '>') {
                $j++;
                break;
            }
            if (substr($src, $j, 2) === '/>') {
                $j += 2;
                $selfClosing = true;
                break;
            }
            $as = $j;
            while ($j < $n && !self::isSpace($src[$j]) && $src[$j] !== '=' && $src[$j] !== '>' && substr($src, $j, 2) !== '/>') {
                if ($src[$j] === '{') {
                    throw $this->err($j, 'a value is not allowed in a tag or attribute name');
                }
                if ($src[$j] === '"' || $src[$j] === "'" || $src[$j] === '<') {
                    throw $this->err($j, 'malformed tag');
                }
                $j++;
            }
            $an = strtolower(substr($src, $as, $j - $as));
            if ($an === '') {
                throw $this->err($j, 'malformed tag');
            }
            if (str_starts_with($an, 'on')) {
                throw $this->err($as, 'on* attributes are not allowed (%s)', $an);
            }
            while ($j < $n && self::isSpace($src[$j])) {
                $j++;
            }
            if ($j >= $n || $src[$j] !== '=') {
                continue;
            }
            $j++;
            while ($j < $n && self::isSpace($src[$j])) {
                $j++;
            }
            if ($j >= $n) {
                throw $this->err($i, 'unterminated tag');
            }
            $q = $src[$j];
            if ($q === '"' || $q === "'") {
                $end = strpos($src, $q, $j + 1);
                if ($end === false) {
                    throw $this->err($i, 'unterminated tag');
                }
                $vs = $j + 1;
                $ve = $end;
                $raw = substr($src, $vs, $ve - $vs);
                $j = $ve + 1;
                $pieces = $this->attrPieces($vs, $raw);
                $hasValue = false;
                foreach ($pieces as $pc) {
                    if ($pc[1] !== null) {
                        $hasValue = true;
                    }
                }
                if ($hasValue) {
                    if ($an === 'style') {
                        throw $this->err($vs, 'a value is not allowed in the style attribute');
                    }
                    if ($name === 'form' && ($an === 'action' || $an === 'method')) {
                        throw $this->err($vs, 'the form method and action must be written without values');
                    }
                    $dynamic = true;
                    $tg->parts[] = substr($src, $litStart, $vs - $litStart);
                    $tg->parts[] = ['pieces' => $pieces, 'url' => isset(self::URL_ATTRS[$an]) && $pieces[0][1] !== null, 'line' => $this->line($vs)];
                    $litStart = $ve;
                } elseif (count($pieces) === 1 && $pieces[0][0] !== $raw) {
                    // an escaped brace: keep the unescaped text
                    $dynamic = true;
                    $tg->parts[] = substr($src, $litStart, $vs - $litStart);
                    $tg->parts[] = $pieces[0][0];
                    $litStart = $ve;
                }
            } else {
                $vs = $j;
                while ($j < $n && !self::isSpace($src[$j]) && $src[$j] !== '>') {
                    $j++;
                }
                $raw = substr($src, $vs, $j - $vs);
                if (str_contains($raw, '{')) {
                    throw $this->err($vs, 'a value is not allowed in an unquoted attribute');
                }
            }
            if ($name === 'form' && $an === 'method' && strcasecmp($raw, 'post') === 0) {
                $tg->csrf = true;
            }
            if ($name === 'form' && $an === 'action'
                && (!str_starts_with($raw, '/') || str_starts_with($raw, '//') || str_starts_with($raw, '/\\'))) {
                throw $this->err($i, 'form action must be a local path starting with /');
            }
        }
        if ($name === 'script' && !$selfClosing) {
            $end = strpos(strtolower(substr($src, $j)), '</script');
            if ($end === false || self::trim(substr($src, $j, $end)) !== '') {
                throw $this->err($i, 'inline <script> is not allowed, use <script src>');
            }
        }
        if (!$dynamic && !$tg->csrf) {
            return [$j, null];
        }
        $tg->parts[] = substr($src, $litStart, $j - $litStart);
        return [$j, $tg];
    }

    /** Reports a matcho tag name at $s[$i] === '<'. */
    private static function controlAt(string $s, int $i): bool
    {
        $n = strlen($s);
        $j = $i + 1;
        if ($j < $n && $s[$j] === '/') {
            $j++;
        }
        while ($j < $n && $s[$j] >= 'a' && $s[$j] <= 'z') {
            $j++;
        }
        $name = substr($s, $i + 1, $j - $i - 1);
        return isset(self::CONTROLS[$name]) && $j < $n && ($s[$j] === ' ' || $s[$j] === '>')
            && !($name === 'use' && substr($s, $j, 8) !== ' layout=');
    }

    /** @return list<array{0: string, 1: ?list<string>}> literal or value pieces */
    private function attrPieces(int $off, string $raw): array
    {
        $n = strlen($raw);
        for ($k = 0; $k < $n; $k++) {
            if ($raw[$k] === '<' && self::controlAt($raw, $k)) {
                throw $this->err($off + $k, 'matcho tags are not allowed inside an HTML tag');
            }
        }
        $out = [];
        $lit = '';
        for ($k = 0; $k < $n; $k++) {
            if ($raw[$k] === '\\' && $k + 1 < $n && $raw[$k + 1] === '{') {
                $lit .= '{';
                $k++;
            } elseif ($raw[$k] === '{') {
                $end = strpos($raw, '}', $k);
                if ($end === false) {
                    throw $this->err($off + $k, 'unexpected "{" (write \{ for a literal brace)');
                }
                $inner = self::trim(substr($raw, $k + 1, $end - $k - 1));
                $path = self::parsePath($inner);
                if ($path === null) {
                    throw $this->err($off + $k, 'invalid path %q', $inner);
                }
                if ($lit !== '') {
                    $out[] = [$lit, null];
                    $lit = '';
                }
                $out[] = ['', $path];
                $k = $end;
            } else {
                $lit .= $raw[$k];
            }
        }
        if ($lit !== '' || $out === []) {
            $out[] = [$lit, null];
        }
        return $out;
    }

    /** Removes lines that hold only matcho tags, and the rest of the line around a <fill> block. */
    private function lineRules(): void
    {
        $src = $this->src;
        $n = $this->n;
        $ls = 0;
        $span = 0;
        $spans = count($this->ctlSpans);
        while ($ls <= $n) {
            $le = strpos($src, "\n", $ls);
            if ($le === false) {
                $le = $n;
            }
            $has = false;
            $only = true;
            $pos = $ls;
            while ($span < $spans && $this->ctlSpans[$span][0] < $le) {
                [$s0, $s1] = $this->ctlSpans[$span];
                if (ltrim(substr($src, $pos, $s0 - $pos), " \t") !== '') {
                    $only = false;
                }
                $has = true;
                $pos = $s1;
                $span++;
            }
            if (ltrim(substr($src, $pos, $le - $pos), " \t") !== '') {
                $only = false;
            }
            if ($has && $only) {
                $this->del[] = [$ls, $le < $n ? $le + 1 : $le];
            }
            if ($le >= $n) {
                break;
            }
            $ls = $le + 1;
        }
        foreach ($this->toks as $t) {
            if ($t['kind'] !== 'ctl' || ($t['ctl'] !== 'fill' && $t['ctl'] !== '/fill')) {
                continue;
            }
            if ($t['ctl'] === 'fill') {
                $nl = strrpos(substr($src, 0, $t['start']), "\n");
                $b = $nl === false ? 0 : $nl + 1;
                if (trim(substr($src, $b, $t['start'] - $b), " \t") === '') {
                    $this->del[] = [$b, $t['start']];
                }
                continue;
            }
            $e = strpos($src, "\n", $t['end']);
            $end = $e === false ? $n : $e + 1;
            if (trim(substr($src, $t['end'], $end - $t['end']), " \t\n") === '') {
                $this->del[] = [$t['end'], $end];
            }
        }
    }

    private function text(int $start, int $end): string
    {
        $b = '';
        $pos = $start;
        while ($pos < $end) {
            $next = $end;
            $skip = -1;
            foreach ($this->del as [$d0, $d1]) {
                if ($d0 <= $pos && $pos < $d1) {
                    $skip = $d1;
                    break;
                }
                if ($d0 > $pos && $d0 < $next) {
                    $next = $d0;
                }
            }
            if ($skip >= 0) {
                $pos = $skip;
                continue;
            }
            $b .= substr($this->src, $pos, $next - $pos);
            $pos = $next;
        }
        return $b;
    }

    private function build(): void
    {
        $t = $this->t;
        // A frame: ctl, node (if/each/zone), slot (where children go), fill name, offset.
        $stack = [['ctl' => '', 'node' => null, 'slot' => 'root', 'fill' => '', 'off' => 0]];
        $seenContent = false;
        $add = function (Node $n) use (&$stack, $t): void {
            $f = $stack[count($stack) - 1];
            $x = $f['node'];
            switch ($f['slot']) {
                case 'root':
                    $t->body[] = $n;
                    break;
                case 'fill':
                    $t->fills[$f['fill']][] = $n;
                    break;
                case 'branch':
                    $x->branches[count($x->branches) - 1]['body'][] = $n;
                    break;
                case 'els':
                    $x->els[] = $n;
                    break;
                case 'body':
                    $x->body[] = $n;
                    break;
                case 'empty':
                    $x->empty[] = $n;
                    break;
                case 'def':
                    $x->def[] = $n;
                    break;
            }
        };
        $push = function (array $f) use (&$stack): void {
            if (count($stack) > self::MAX_DEPTH) {
                throw $this->err($f['off'], 'nesting deeper than 32 levels');
            }
            $stack[] = $f;
        };
        foreach ($this->toks as $tk) {
            switch ($tk['kind']) {
                case 'text':
                    $s = $this->text($tk['start'], $tk['end']);
                    if (self::trim($s) !== '') {
                        $seenContent = true;
                    }
                    if ($s !== '') {
                        $n = new Node('text');
                        $n->s = $s;
                        $add($n);
                    }
                    continue 2;
                case 'lit':
                    $seenContent = true;
                    $n = new Node('text');
                    $n->s = $tk['s'];
                    $add($n);
                    continue 2;
                case 'value':
                    $seenContent = true;
                    $n = new Node('value');
                    $n->path = $tk['path'];
                    $n->line = $this->line($tk['start']);
                    $add($n);
                    continue 2;
                case 'tag':
                    $seenContent = true;
                    $add($tk['tag']);
                    continue 2;
            }
            $top = count($stack) - 1;
            $f = $stack[$top];
            $unexpected = fn() => $this->err($tk['start'], '<%s> without its opening tag', ltrim($tk['ctl'], '/'));
            switch ($tk['ctl']) {
                case 'use':
                    if ($t->kind !== Template::PAGE) {
                        throw $this->err($tk['start'], '<use> is only allowed in a page');
                    }
                    if ($seenContent || $t->layout !== '' || count($stack) > 1) {
                        throw $this->err($tk['start'], '<use> must be the first line of a page');
                    }
                    $t->layout = $tk['arg'];
                    $t->useLine = $this->line($tk['start']);
                    break;
                case 'if':
                    $n = new Node('if');
                    $n->branches[] = ['cond' => $tk['cond'], 'body' => []];
                    $add($n);
                    $push(['ctl' => 'if', 'node' => $n, 'slot' => 'branch', 'fill' => '', 'off' => $tk['start']]);
                    break;
                case 'elif':
                    if ($f['ctl'] !== 'if' || $f['node']->hasElse) {
                        throw $unexpected();
                    }
                    $f['node']->branches[] = ['cond' => $tk['cond'], 'body' => []];
                    break;
                case 'else':
                    if ($f['ctl'] !== 'if' || $f['node']->hasElse) {
                        throw $unexpected();
                    }
                    $f['node']->hasElse = true;
                    $stack[$top]['slot'] = 'els';
                    break;
                case '/if':
                    if ($f['ctl'] !== 'if') {
                        throw $unexpected();
                    }
                    array_pop($stack);
                    break;
                case 'each':
                    $n = new Node('each');
                    $n->name = $tk['each'][0];
                    $n->path = self::parsePath($tk['each'][1]) ?? [];
                    $n->line = $this->line($tk['start']);
                    $add($n);
                    $push(['ctl' => 'each', 'node' => $n, 'slot' => 'body', 'fill' => '', 'off' => $tk['start']]);
                    break;
                case 'empty':
                    if ($f['ctl'] !== 'each' || $f['node']->hasEmpty) {
                        throw $unexpected();
                    }
                    $f['node']->hasEmpty = true;
                    $stack[$top]['slot'] = 'empty';
                    break;
                case '/each':
                    if ($f['ctl'] !== 'each') {
                        throw $unexpected();
                    }
                    array_pop($stack);
                    break;
                case 'fill':
                    if ($t->kind !== Template::PAGE || count($stack) > 1) {
                        throw $this->err($tk['start'], '<fill> is only allowed at the top level of a page with a layout');
                    }
                    if (array_key_exists($tk['arg'], $t->fills)) {
                        throw $this->err($tk['start'], 'zone %q filled twice', $tk['arg']);
                    }
                    $t->fills[$tk['arg']] = [];
                    $push(['ctl' => 'fill', 'node' => null, 'slot' => 'fill', 'fill' => $tk['arg'], 'off' => $tk['start']]);
                    break;
                case '/fill':
                    if ($f['ctl'] !== 'fill') {
                        throw $unexpected();
                    }
                    array_pop($stack);
                    break;
                case 'zone':
                    if ($t->kind !== Template::LAYOUT) {
                        throw $this->err($tk['start'], '<zone> is only allowed in a layout');
                    }
                    $n = new Node('zone');
                    $n->name = $tk['arg'];
                    $add($n);
                    if ($tk['arg'] === '') {
                        $t->zones++;
                        break;
                    }
                    $push(['ctl' => 'zone', 'node' => $n, 'slot' => 'def', 'fill' => '', 'off' => $tk['start']]);
                    break;
                case '/zone':
                    if ($f['ctl'] !== 'zone') {
                        throw $unexpected();
                    }
                    array_pop($stack);
                    break;
                case 'part':
                    $seenContent = true;
                    $n = new Node('part');
                    $n->name = $tk['arg'];
                    $n->line = $this->line($tk['start']);
                    $add($n);
                    break;
            }
        }
        if (count($stack) > 1) {
            $f = $stack[count($stack) - 1];
            throw $this->err($f['off'], '<%s> is not closed', $f['ctl']);
        }
        if ($t->fills !== [] && $t->layout === '') {
            throw new MatchoError(I18n::f('%s: <fill> needs <use layout> at the top of the page', $t->file()));
        }
        if ($t->kind === Template::LAYOUT && $t->zones !== 1) {
            throw new MatchoError(I18n::f('%s: a layout needs exactly one <zone>', $t->file()));
        }
    }
}
