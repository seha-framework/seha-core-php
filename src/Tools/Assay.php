<?php

declare(strict_types=1);

namespace Seha\Tools;

use Seha\Gateway\Config;
use Seha\Gateway\Contract;

/**
 * Audit of a PHP project, with the controls and messages of the Go core:
 * contract, configuration of every environment, database access in
 * application code, secrets left in clear, lock files and known vulnerabilities.
 */
final class Assay
{
    public const FAIL = 1;
    public const WARN = 2;
    public const CONTROLS = ['routes', 'config', 'sql', 'secrets', 'deps', 'crypto'];
    private const SKIP_DIRS = ['.git', 'var', 'bin', 'vendor', 'node_modules', '__pycache__', '.venv', 'target'];
    private const MAX_SCAN = 1 << 20;
    private const PHP_RAW_SQL = '/(->\s*(query|exec|prepare)\s*\(|\b(mysqli_query|pg_query|sqlite_query)\s*\()[^;]*(\$\w+|"\s*\.|\.\s*")/i';
    private const PY_RAW_SQL = '/\.(execute|executemany|executescript)\s*\(\s*(f["\']|[^,)]*%\s*[(\w]|[^,)]*\.format\(|[^,)]*\+)/';
    private const SECRET_PATTERNS = [
        '/-----BEGIN ([A-Z]+ )?PRIVATE KEY-----/' => 'plaintext private key',
        '/\bAKIA[0-9A-Z]{16}\b/' => 'AWS key id',
        '/\bgh[pousr]_[A-Za-z0-9]{36,}\b/' => 'GitHub token',
        '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/' => 'Slack token',
        '/\bsk_live_[A-Za-z0-9]{16,}\b/' => 'live Stripe key',
        '/\bAIza[0-9A-Za-z_-]{35}\b/' => 'Google API key',
        '#\b[a-z][a-z0-9+.-]*://[^\s:/@"\']+:[^\s@"\'/]{3,}@#' => 'URL with a password',
    ];
    private const SECRET_ASSIGN = '/\b[\w.-]*(pass(word)?|secret|token|api_?key|private_?key)[\w.-]*["\']?\s*[:=]>?\s*["\']([^"\'\s]{12,})["\']/i';
    private const SENSITIVE = '#(^|/)(\.env(\..+)?|[^/]+\.(key|pem|p12|pfx)|id_(rsa|ed25519|ecdsa))$#';

    /** @var list<array{control: string, level: int, file: string, line: int, message: string}> */
    private array $out = [];

    private function __construct(private readonly string $root)
    {
    }

    /**
     * @param callable(string): ?string|null $which finds an external tool; null skips vulnerability checks
     * @return list<array{control: string, level: int, file: string, line: int, message: string}>
     */
    public static function run(string $root, ?callable $which = null): array
    {
        $a = new self($root);
        $a->routes();
        $a->configs();
        $files = $a->files();
        $a->sql($files);
        $a->secrets($files);
        $a->deps($which);
        $order = array_flip(self::CONTROLS);
        $out = $a->out;
        usort($out, static fn($x, $y) => $order[$x['control']] <=> $order[$y['control']]);
        return $out;
    }

    public static function format(array $f): string
    {
        $loc = $f['file'] . ($f['line'] > 0 ? ':' . $f['line'] : '');
        return $loc !== '' ? "$loc {$f['message']}" : $f['message'];
    }

    private function add(string $control, int $level, string $file, int $line, string $message): void
    {
        $this->out[] = ['control' => $control, 'level' => $level, 'file' => $file, 'line' => $line, 'message' => \Seha\I18n::t($message)];
    }

    private function routes(): void
    {
        try {
            Contract::load($this->root);
        } catch (\Throwable $e) {
            foreach (explode("\n", $e->getMessage()) as $l) {
                if (trim($l) !== '') {
                    $this->add('routes', self::FAIL, 'contract/routes.toml', 0, trim($l));
                }
            }
        }
    }

    private function configs(): void
    {
        foreach (['local', 'test', 'prod'] as $env) {
            try {
                $cfg = Config::load($this->root, $env);
            } catch (\Throwable $e) {
                $msg = (string) preg_replace('/^configuration( \([a-z]+\))?: /', '', $e->getMessage());
                foreach (explode('; ', $msg) as $l) {
                    $control = str_contains($l, 'Argon2id') || str_contains($l, 'tokens.format') ? 'crypto' : 'config';
                    $this->add($control, self::FAIL, "config/env/$env.toml", 0, trim($l));
                }
                continue;
            }
            if ($env === 'prod' && $cfg->get('security', 'hsts_preload', false)) {
                $this->add('config', self::WARN, 'config/env/prod.toml', 0, 'hsts_preload is on: a commitment that is hard to undo');
            }
            if ($env === 'prod' && $cfg->origins === []) {
                $this->add('config', self::WARN, 'config/env/prod.toml', 0,
                    'no CORS origin: browsers on other domains will be refused');
            }
        }
    }

    /** @return list<string> */
    private function files(): array
    {
        $out = [];
        $walk = function (string $dir, string $rel) use (&$walk, &$out): void {
            $names = scandir($dir) ?: [];
            sort($names, SORT_STRING);
            foreach ($names as $n) {
                if ($n === '.' || $n === '..') {
                    continue;
                }
                $p = "$dir/$n";
                $r = $rel === '' ? $n : "$rel/$n";
                if (is_link($p)) {
                    continue;
                }
                if (is_dir($p)) {
                    if (!in_array($n, self::SKIP_DIRS, true)) {
                        $walk($p, $r);
                    }
                } elseif (is_file($p)) {
                    $out[] = $r;
                }
            }
        };
        $walk($this->root, '');
        return $out;
    }

    private function read(string $rel): ?string
    {
        $p = "{$this->root}/$rel";
        $size = @filesize($p);
        if ($size === false || $size > self::MAX_SCAN) {
            return null;
        }
        $b = @file_get_contents($p);
        return $b === false ? null : $b;
    }

    /** @param list<string> $files */
    private function sql(array $files): void
    {
        foreach ($files as $f) {
            if (!str_starts_with($f, 'app/') && !str_starts_with($f, 'units/')) {
                continue;
            }
            [$re, $msg] = match (pathinfo($f, PATHINFO_EXTENSION)) {
                'php' => [self::PHP_RAW_SQL, 'SQL built from a variable: use bound parameters'],
                'py' => [self::PY_RAW_SQL, 'SQL built by string formatting: use bound parameters'],
                default => [null, ''],
            };
            $b = $re === null ? null : $this->read($f);
            if ($b === null) {
                continue;
            }
            foreach (explode("\n", $b) as $i => $line) {
                if (preg_match($re, $line) === 1) {
                    $this->add('sql', self::FAIL, $f, $i + 1, $msg);
                }
            }
        }
    }

    /** @param list<string> $files */
    private function secrets(array $files): void
    {
        $ignored = $this->gitignored();
        foreach ($files as $f) {
            if (preg_match(self::SENSITIVE, $f) === 1 && !str_ends_with($f, '.env.example')) {
                $ignored($f)
                    ? $this->add('secrets', self::WARN, $f, 0, 'sensitive file present (ignored by git)')
                    : $this->add('secrets', self::FAIL, $f, 0, 'sensitive file not ignored by git');
                continue;
            }
            if ($f === 'config/vault.sealed' || self::binary($f)) {
                continue;
            }
            $b = $this->read($f);
            if ($b === null || str_contains($b, "\0")) {
                continue;
            }
            foreach (explode("\n", $b) as $i => $line) {
                foreach (self::SECRET_PATTERNS as $re => $msg) {
                    if (preg_match($re, $line) === 1) {
                        $this->add('secrets', self::FAIL, $f, $i + 1, $msg);
                    }
                }
                if (preg_match(self::SECRET_ASSIGN, $line, $m) === 1) {
                    $v = $m[count($m) - 1];
                    if (self::entropy($v) >= 3.5 && !self::placeholder($v)) {
                        $this->add('secrets', self::FAIL, $f, $i + 1,
                            'probable plaintext secret: put it in the vault (lode vault:seal)');
                    }
                }
            }
        }
    }

    private static function binary(string $f): bool
    {
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        return in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'pdf', 'zip', 'gz', 'woff', 'woff2', 'db', 'sqlite'], true)
            || $f === 'go.sum' || str_ends_with($f, '.lock');
    }

    private static function placeholder(string $v): bool
    {
        if (preg_match('/^[a-z_][a-z0-9_]*\(.*\)$/', $v) === 1) {
            return true;
        }
        $l = strtolower($v);
        foreach (['example', 'changeme', 'xxxx', 'placeholder', 'your_', '<', '${', '{{'] as $w) {
            if (str_contains($l, $w)) {
                return true;
            }
        }
        return false;
    }

    private static function entropy(string $s): float
    {
        $chars = mb_str_split($s);
        $n = count($chars);
        $h = 0.0;
        foreach (array_count_values($chars) as $c) {
            $p = $c / $n;
            $h -= $p * log($p, 2);
        }
        return $h;
    }

    /**
     * Matcher for the simple patterns of the root .gitignore: "name", "*.ext",
     * "/dir/" and "dir/". Negations count as not ignored.
     *
     * @return \Closure(string): bool
     */
    private function gitignored(): \Closure
    {
        $pats = [];
        foreach (explode("\n", (string) @file_get_contents("{$this->root}/.gitignore")) as $l) {
            $l = trim($l);
            if ($l !== '' && $l[0] !== '#' && $l[0] !== '!') {
                $pats[] = $l;
            }
        }
        return static function (string $f) use ($pats): bool {
            foreach ($pats as $p) {
                $anchored = str_starts_with($p, '/');
                $p = trim($p, '/');
                if ($anchored) {
                    if ($f === $p || str_starts_with($f, "$p/")) {
                        return true;
                    }
                    continue;
                }
                foreach ([...explode('/', $f), $f] as $part) {
                    if (fnmatch($p, $part, FNM_PATHNAME)) {
                        return true;
                    }
                }
            }
            return false;
        };
    }

    /** @param callable(string): ?string|null $which */
    private function deps(?callable $which): void
    {
        if (!is_file("{$this->root}/composer.json")) {
            return;
        }
        if (!is_file("{$this->root}/composer.lock")) {
            $this->add('deps', self::FAIL, 'composer.lock', 0, 'lock file missing');
            return;
        }
        if ($which === null) {
            return;
        }
        $bin = $which('composer');
        if ($bin === null) {
            $this->add('deps', self::WARN, '', 0, 'composer missing: PHP vulnerabilities not checked (composer audit)');
            return;
        }
        $proc = proc_open([$bin, 'audit', '--locked', '--no-interaction', '--format=plain'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        if ($proc === false) {
            $this->add('deps', self::WARN, '', 0, 'composer audit: cannot run');
            return;
        }
        $res = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($proc) !== 0) {
            $msg = trim((string) $res);
            if (strlen($msg) > 2000) {
                $msg = substr($msg, 0, 2000) . '…';
            }
            $this->add('deps', self::FAIL, '', 0, "composer audit:\n$msg");
        }
    }
}
