<?php

declare(strict_types=1);

namespace Seha;

/** Message translation. English is the source text; i18n/fr.json is a copy of the shared catalogue. */
final class I18n
{
    public const SUPPORTED = ['en', 'fr'];

    /** @var array<string, array<string, string>> */
    private static array $catalogs = [];
    private static string $current = 'en';

    public static function normalize(string $tag): string
    {
        $tag = strtolower(trim($tag));
        $tag = preg_split('/[_\-.@]/', $tag)[0] ?? '';
        return in_array($tag, self::SUPPORTED, true) ? $tag : '';
    }

    public static function setLocale(string $tag): void
    {
        self::$current = self::normalize($tag) ?: 'en';
    }

    public static function locale(): string
    {
        return self::$current;
    }

    public static function t(string $msg): string
    {
        if (self::$current === 'en') {
            return $msg;
        }
        if (!isset(self::$catalogs[self::$current])) {
            $raw = @file_get_contents(dirname(__DIR__) . '/i18n/' . self::$current . '.json');
            $data = is_string($raw) ? json_decode($raw, true) : null;
            self::$catalogs[self::$current] = is_array($data) ? $data : [];
        }
        $v = self::$catalogs[self::$current][$msg] ?? null;
        return is_string($v) ? $v : $msg;
    }

    /**
     * Translates a Go-style format and fills it: %s, %d, %w (text) and %q
     * (double-quoted as Go's strconv.Quote), %% for a percent sign.
     */
    public static function f(string $format, mixed ...$args): string
    {
        $fmt = self::t($format);
        $out = '';
        $n = 0;
        $len = strlen($fmt);
        for ($i = 0; $i < $len; $i++) {
            $c = $fmt[$i];
            if ($c !== '%' || $i + 1 >= $len) {
                $out .= $c;
                continue;
            }
            $verb = $fmt[++$i];
            if ($verb === '%') {
                $out .= '%';
                continue;
            }
            $a = $args[$n++] ?? '';
            $s = $a instanceof \Throwable ? $a->getMessage() : (is_bool($a) ? ($a ? 'true' : 'false') : (string) $a);
            $out .= $verb === 'q' ? self::quote($s) : $s;
        }
        return $out;
    }

    /** Go's strconv.Quote. */
    public static function quote(string $s): string
    {
        $out = '"';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            $o = ord($c);
            if ($o >= 0x80) {
                $n = $o >= 0xf0 ? 4 : ($o >= 0xe0 ? 3 : ($o >= 0xc0 ? 2 : 1));
                $ch = substr($s, $i, $n);
                if ($n > 1 && mb_check_encoding($ch, 'UTF-8')) {
                    $cp = mb_ord($ch, 'UTF-8');
                    $out .= preg_match('/^[\p{L}\p{M}\p{N}\p{P}\p{S}\x{20}]$/u', $ch) === 1 ? $ch
                        : ($cp > 0xffff ? sprintf('\\U%08x', $cp) : sprintf('\\u%04x', $cp));
                    $i += $n - 1;
                } else {
                    $out .= sprintf('\\x%02x', $o);
                }
                continue;
            }
            $out .= match ($c) {
                '"' => '\\"', '\\' => '\\\\', "\x07" => '\\a', "\x08" => '\\b', "\f" => '\\f',
                "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\x0b" => '\\v',
                default => $o < 0x20 || $o === 0x7f ? sprintf('\\x%02x', $o) : $c,
            };
        }
        return $out . '"';
    }

    /** SEHA_LOCALE, then [project] locale in seha.toml; English otherwise. */
    public static function project(string $root): string
    {
        $env = self::normalize((string) getenv('SEHA_LOCALE'));
        if ($env !== '') {
            return $env;
        }
        $raw = @file_get_contents($root . '/seha.toml');
        if (!is_string($raw)) {
            return 'en';
        }
        $section = '';
        foreach (preg_split('/\R/', $raw) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '[')) {
                $section = $line;
                continue;
            }
            if ($section === '[project]' && preg_match('/^locale\s*=\s*"([A-Za-z_.@-]{2,32})"\s*(#.*)?$/D', $line, $m)
                && self::normalize($m[1]) !== '') {
                return self::normalize($m[1]);
            }
        }
        return 'en';
    }

    /** SEHA_LOCALE, LC_ALL, LC_MESSAGES, LANG, then the macOS preference; English otherwise. */
    public static function system(): string
    {
        foreach (['SEHA_LOCALE', 'LC_ALL', 'LC_MESSAGES', 'LANG'] as $k) {
            $v = (string) getenv($k);
            if ($v !== '' && $v !== 'C' && $v !== 'POSIX') {
                return self::normalize($v) ?: 'en';
            }
        }
        if (PHP_OS_FAMILY === 'Darwin' && function_exists('proc_open')) {
            $p = @proc_open(['defaults', 'read', '-g', 'AppleLocale'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($p)) {
                $out = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($p);
                return self::normalize($out) ?: 'en';
            }
        }
        return 'en';
    }
}
