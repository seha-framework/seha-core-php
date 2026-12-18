<?php

declare(strict_types=1);

namespace Seha\Gateway;

/**
 * Project configuration: config/base.toml merged with config/env/<env>.toml.
 * Unknown keys, wrong types and unsafe values refuse the start.
 */
final class Config
{
    public const MIN_ARGON_MEMORY_KIB = 65536;
    public const MIN_ARGON_ITERATIONS = 3;

    /** Section => key => type (str, int, bool, list, dur, size, rate). */
    private const SHAPE = [
        'server' => ['host' => 'str', 'port' => 'int', 'body_limit' => 'size', 'json_max_depth' => 'int',
            'read_timeout' => 'dur', 'write_timeout' => 'dur', 'debug' => 'bool'],
        'cors' => ['origins' => 'list'],
        'security' => ['trusted_proxies' => 'list', 'hsts' => 'bool', 'hsts_preload' => 'bool'],
        'tokens' => ['format' => 'str', 'issuer' => 'str', 'audience' => 'str', 'key_dir' => 'str',
            'access_ttl' => 'dur', 'refresh_ttl_sliding' => 'dur', 'refresh_ttl_absolute' => 'dur', 'clock_skew' => 'dur'],
        'password' => ['algorithm' => 'str', 'memory_kib' => 'int', 'iterations' => 'int', 'parallelism' => 'int',
            'min_length' => 'int', 'max_length' => 'int'],
        'rate' => ['global' => 'rate', 'auth' => 'rate', 'auth_account' => 'rate', 'authenticated' => 'rate'],
        'database' => ['driver' => 'str', 'url' => 'str', 'url_env' => 'str', 'read_urls_env' => 'str',
            'statement_timeout' => 'dur', 'pool_min' => 'int', 'pool_max' => 'int', 'pool_idle' => 'dur', 'pool_lifetime' => 'dur'],
        'log' => ['format' => 'str', 'level' => 'str'],
    ];

    /** @var array<string, array<string, mixed>> */
    private array $v = [];
    /** @var array<string, true> */
    public readonly array $origins;
    /** @var list<array{0: string, 1: int}> CIDR as [packed network, prefix bits] */
    public readonly array $proxies;

    /** @param array<string, array<string, mixed>> $v */
    private function __construct(public readonly string $env, array $v)
    {
        $this->v = $v;
        $origins = [];
        foreach ($v['cors']['origins'] ?? [] as $o) {
            $origins[rtrim($o, '/')] = true;
        }
        $this->origins = $origins;
        $proxies = [];
        foreach ($v['security']['trusted_proxies'] ?? [] as $p) {
            $proxies[] = self::cidr($p) ?? throw new \LogicException('unreachable');
        }
        $this->proxies = $proxies;
    }

    public static function load(string $root, string $env): self
    {
        if (!in_array($env, ['local', 'test', 'prod'], true)) {
            throw new \RuntimeException($env === ''
                ? 'SEHA_ENV is not set (local, test or prod): start refused'
                : "SEHA_ENV=\"$env\" is unknown (local, test or prod)");
        }
        $base = Toml::file("$root/config/base.toml");
        $overPath = "$root/config/env/$env.toml";
        $over = is_file($overPath) ? Toml::file($overPath) : [];
        $merged = self::merge($base, $over);

        $errs = [];
        $v = [];
        foreach ($merged as $section => $table) {
            if (!isset(self::SHAPE[$section])) {
                $errs[] = "unknown key: $section";
                continue;
            }
            if (!is_array($table) || ($table !== [] && array_is_list($table))) {
                $errs[] = "$section: table expected";
                continue;
            }
            foreach ($table as $k => $val) {
                $type = self::SHAPE[$section][$k] ?? null;
                if ($type === null) {
                    $errs[] = "unknown key: $section.$k";
                    continue;
                }
                try {
                    $v[$section][$k] = self::convert($type, $val);
                } catch (\InvalidArgumentException $e) {
                    $errs[] = "$section.$k: " . $e->getMessage();
                }
            }
        }
        if ($errs !== []) {
            throw new \RuntimeException(\Seha\I18n::t('configuration: ') . implode('; ', array_map(\Seha\I18n::t(...), $errs)));
        }
        $c = new self($env, $v);
        $c->validate();
        return $c;
    }

    /**
     * @param array<string, mixed> $dst
     * @param array<string, mixed> $src
     * @return array<string, mixed>
     */
    private static function merge(array $dst, array $src): array
    {
        foreach ($src as $k => $val) {
            if (is_array($val) && !array_is_list($val) && is_array($dst[$k] ?? null) && !array_is_list($dst[$k])) {
                $dst[$k] = self::merge($dst[$k], $val);
                continue;
            }
            $dst[$k] = $val;
        }
        return $dst;
    }

    private static function convert(string $type, mixed $val): mixed
    {
        switch ($type) {
            case 'str':
                return is_string($val) ? $val : throw new \InvalidArgumentException('string expected');
            case 'int':
                return is_int($val) ? $val : throw new \InvalidArgumentException('integer expected');
            case 'bool':
                return is_bool($val) ? $val : throw new \InvalidArgumentException('boolean expected');
            case 'list':
                if (!is_array($val) || !array_is_list($val) || array_filter($val, 'is_string') !== $val) {
                    throw new \InvalidArgumentException('list of strings expected');
                }
                return $val;
            case 'dur':
                return is_string($val) ? self::duration($val) : throw new \InvalidArgumentException('duration expected');
            case 'size':
                return is_string($val) ? self::size($val) : throw new \InvalidArgumentException('size expected');
            case 'rate':
                return is_string($val) ? Rate::parse($val) : throw new \InvalidArgumentException('rate expected');
        }
        throw new \LogicException($type);
    }

    /** Parses a Go-style duration (and "Nd" for days) into seconds. */
    public static function duration(string $s): float
    {
        if (preg_match('/^([0-9]+)d$/', $s, $m) === 1) {
            $d = (int) $m[1];
            if ($d > 3650) {
                throw new \InvalidArgumentException("invalid duration \"$s\"");
            }
            return $d * 86400.0;
        }
        $units = ['ns' => 1e-9, 'us' => 1e-6, 'µs' => 1e-6, 'ms' => 1e-3, 's' => 1.0, 'm' => 60.0, 'h' => 3600.0];
        if ($s === '0') {
            return 0.0;
        }
        if (preg_match_all('/([0-9]+(?:\.[0-9]*)?|\.[0-9]+)(ns|us|µs|ms|s|m|h)/u', $s, $m, PREG_SET_ORDER) === 0
            || implode('', array_column($m, 0)) !== $s) {
            throw new \InvalidArgumentException("invalid duration \"$s\"");
        }
        $total = 0.0;
        foreach ($m as $part) {
            $total += (float) $part[1] * $units[$part[2]];
        }
        return $total;
    }

    public static function size(string $s): int
    {
        if (preg_match('/^([0-9]+)(MiB|KiB|B)?$/', $s, $m) !== 1) {
            throw new \InvalidArgumentException("invalid size \"$s\" (1 B to 64 MiB)");
        }
        $mult = ['MiB' => 1 << 20, 'KiB' => 1 << 10, 'B' => 1, '' => 1][$m[2] ?? ''];
        $n = (int) $m[1];
        if ($n <= 0 || $n > intdiv(64 << 20, $mult)) {
            throw new \InvalidArgumentException("invalid size \"$s\" (1 B to 64 MiB)");
        }
        return $n * $mult;
    }

    /** @return array{0: string, 1: int}|null */
    public static function cidr(string $p): ?array
    {
        $parts = explode('/', $p);
        if (count($parts) !== 2 || !ctype_digit($parts[1])) {
            return null;
        }
        $ip = @inet_pton($parts[0]);
        $bits = (int) $parts[1];
        if ($ip === false || $bits > strlen($ip) * 8) {
            return null;
        }
        return [$ip, $bits];
    }

    public function get(string $section, string $key, mixed $default = null): mixed
    {
        return $this->v[$section][$key] ?? $default;
    }

    private function validate(): void
    {
        $e = [];
        $g = fn(string $s, string $k, mixed $d = null): mixed => $this->get($s, $k, $d);
        if (@inet_pton((string) $g('server', 'host', '')) === false) {
            $e[] = 'server.host: IP address expected';
        }
        $port = (int) $g('server', 'port', 0);
        if ($port < 1 || $port > 65535) {
            $e[] = "server.port $port out of range";
        }
        if ($g('server', 'body_limit') === null) {
            $e[] = 'server.body_limit is required';
        }
        $depth = (int) $g('server', 'json_max_depth', 0);
        if ($depth < 1 || $depth > 64) {
            $e[] = 'server.json_max_depth: 1 to 64';
        }
        if (!$g('server', 'read_timeout') || !$g('server', 'write_timeout')) {
            $e[] = 'server.read_timeout and server.write_timeout are required';
        }
        foreach ($g('cors', 'origins', []) as $o) {
            if (($err = self::checkOrigin($o, $this->env)) !== null) {
                $e[] = "cors.origins: $err";
            }
        }
        foreach ($g('security', 'trusted_proxies', []) as $p) {
            if (self::cidr($p) === null) {
                $e[] = "security.trusted_proxies \"$p\": CIDR expected";
            }
        }
        if ($g('tokens', 'format') !== 'paseto.v4.public') {
            $e[] = 'tokens.format: only paseto.v4.public is supported';
        }
        $ttl = (float) $g('tokens', 'access_ttl', 0);
        if ($ttl <= 0 || $ttl > 3600) {
            $e[] = 'tokens.access_ttl: between 1 s and 1 h';
        }
        foreach (['issuer', 'audience'] as $k) {
            $s = (string) $g('tokens', $k, '');
            if ($s === '' || strlen($s) > 255) {
                $e[] = "tokens.$k is required (255 characters max)";
            }
        }
        if ((string) $g('tokens', 'key_dir', '') === '') {
            $e[] = 'tokens.key_dir is required';
        }
        $sl = (float) $g('tokens', 'refresh_ttl_sliding', 0);
        if ($sl <= 0 || (float) $g('tokens', 'refresh_ttl_absolute', 0) < $sl) {
            $e[] = 'tokens.refresh_ttl_sliding is required and <= refresh_ttl_absolute';
        }
        if ($g('password', 'algorithm') !== 'argon2id') {
            $e[] = 'password.algorithm: only argon2id is accepted';
        }
        if ($this->env !== 'test' && ((int) $g('password', 'memory_kib', 0) < self::MIN_ARGON_MEMORY_KIB
            || (int) $g('password', 'iterations', 0) < self::MIN_ARGON_ITERATIONS)) {
            $e[] = sprintf('password: Argon2id below the minimum (m >= %d KiB, t >= %d) outside the test environment',
                self::MIN_ARGON_MEMORY_KIB, self::MIN_ARGON_ITERATIONS);
        }
        $par = (int) $g('password', 'parallelism', 0);
        if ($par < 1 || $par > 255) {
            $e[] = 'password.parallelism: 1 to 255';
        }
        $min = (int) $g('password', 'min_length', 0);
        $max = (int) $g('password', 'max_length', 0);
        if ($min < 12 || $max > 128 || $min > $max) {
            $e[] = 'password: lengths between 12 and 128';
        }
        if ($g('rate', 'global') === null || $g('rate', 'auth') === null) {
            $e[] = 'rate.global and rate.auth are required';
        }
        if ($g('database', 'url') !== null && $this->env === 'prod') {
            $e[] = 'database.url is forbidden in prod: use database.url_env';
        }
        if (!in_array($g('log', 'level'), ['debug', 'info', 'warn', 'error'], true)) {
            $e[] = 'log.level is unknown';
        }
        if ($this->env === 'prod') {
            if ($g('server', 'debug', false)) {
                $e[] = 'server.debug is forbidden in prod';
            }
            if (!$g('security', 'hsts', false)) {
                $e[] = 'security.hsts is required in prod';
            }
            if ($g('log', 'level') === 'debug') {
                $e[] = 'log.level=debug is forbidden in prod';
            }
        }
        if ($e !== []) {
            throw new \RuntimeException(sprintf(\Seha\I18n::t('configuration (%s): %s'), $this->env, implode('; ', array_map(\Seha\I18n::t(...), $e))));
        }
    }

    public static function checkOrigin(string $o, string $env): ?string
    {
        if (strpbrk($o, '*?[]') !== false) {
            return "\"$o\": wildcard forbidden";
        }
        $u = parse_url($o);
        if (!is_array($u) || !isset($u['scheme'], $u['host']) || isset($u['user']) || isset($u['pass'])
            || (isset($u['path']) && $u['path'] !== '/') || isset($u['query']) || isset($u['fragment'])) {
            return "\"$o\": origin expected as scheme://host[:port]";
        }
        if ($u['scheme'] === 'http' && $env === 'prod') {
            return "\"$o\": http forbidden in prod";
        }
        if ($u['scheme'] !== 'http' && $u['scheme'] !== 'https') {
            return "\"$o\": http or https scheme expected";
        }
        $canon = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        if (rtrim($o, '/') !== $canon) {
            return "\"$o\": non-canonical form";
        }
        return null;
    }
}
