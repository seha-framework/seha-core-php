<?php

declare(strict_types=1);

namespace Seha\Config;

/**
 * Encrypted secrets of config/vault.sealed, same format as the Go core:
 * "SEHA-VAULT v1\n" + base64(nonce ‖ XChaCha20-Poly1305(JSON)), header as associated data.
 */
final class Vault
{
    public const KEY_ENV = 'SEHA_VAULT_KEY';
    public const FILE = 'config/vault.sealed';
    public const LOCAL_KEY_FILE = 'var/vault.key';
    private const HEADER = "SEHA-VAULT v1\n";
    private const NAME = '/^[A-Z][A-Z0-9_]{0,63}$/D';

    public static function validName(string $n): bool
    {
        return preg_match(self::NAME, $n) === 1;
    }

    public static function exists(string $root): bool
    {
        return file_exists("$root/" . self::FILE) || is_link("$root/" . self::FILE);
    }

    public static function newKey(): string
    {
        return random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    }

    public static function encodeKey(string $k): string
    {
        return rtrim(strtr(base64_encode($k), '+/', '-_'), '=');
    }

    public static function parseKey(string $s): string
    {
        $s = trim($s);
        foreach ([strtr($s, '-_', '+/'), $s] as $c) {
            $b = base64_decode($c, true);
            if ($b !== false && strlen($b) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                return $b;
            }
        }
        throw new \RuntimeException('vault: key must be 32 bytes in base64');
    }

    /** The key from SEHA_VAULT_KEY, or in local only from var/vault.key; null when there is none. */
    public static function findKey(string $root, bool $local): ?string
    {
        $v = (string) getenv(self::KEY_ENV);
        if ($v !== '') {
            return self::parseKey($v);
        }
        if (!$local) {
            return null;
        }
        $p = "$root/" . self::LOCAL_KEY_FILE;
        if (!file_exists($p) && !is_link($p)) {
            return null;
        }
        $st = lstat($p);
        if (is_link($p) || !is_file($p) || $st === false || ($st['mode'] & 0o077) !== 0) {
            throw new \RuntimeException('vault: ' . self::LOCAL_KEY_FILE . ' must be a regular file with mode 0400 or 0600');
        }
        return self::parseKey((string) file_get_contents($p));
    }

    public static function writeKeyFile(string $root, string $k): void
    {
        $dir = "$root/var";
        if (!is_dir($dir) && !mkdir($dir, 0o700, true)) {
            throw new \RuntimeException("vault: cannot create $dir");
        }
        self::writeAtomic("$root/" . self::LOCAL_KEY_FILE, self::encodeKey($k) . "\n", 0o400);
    }

    /** @return array<string, string> */
    public static function open(string $root, string $k): array
    {
        $raw = @file_get_contents("$root/" . self::FILE);
        if ($raw === false) {
            throw new \RuntimeException('vault: no ' . self::FILE);
        }
        if (!str_starts_with($raw, self::HEADER)) {
            throw new \RuntimeException('vault: unknown file format');
        }
        $blob = base64_decode(trim(substr($raw, strlen(self::HEADER))), true);
        if ($blob === false) {
            throw new \RuntimeException('vault: unknown file format');
        }
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($blob) < $n + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new \RuntimeException('vault: wrong key or altered file');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($blob, $n), self::HEADER, substr($blob, 0, $n), $k);
        if ($plain === false) {
            throw new \RuntimeException('vault: wrong key or altered file');
        }
        $m = json_decode($plain, true, 2);
        if (!is_array($m) || ($m !== [] && array_is_list($m))) {
            throw new \RuntimeException('vault: corrupt content');
        }
        foreach ($m as $name => $v) {
            if (!self::validName((string) $name) || !is_string($v)) {
                throw new \RuntimeException("vault: invalid name \"$name\"");
            }
        }
        ksort($m, SORT_STRING);
        return $m;
    }

    /** @param array<string, string> $m */
    public static function seal(string $root, string $k, array $m): void
    {
        foreach (array_keys($m) as $name) {
            if (!self::validName((string) $name)) {
                throw new \RuntimeException("vault: invalid name \"$name\" (A-Z, 0-9, _)");
            }
        }
        ksort($m, SORT_STRING);
        $plain = json_encode((object) $m, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $blob = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, self::HEADER, $nonce, $k);
        if (!is_dir("$root/config") && !mkdir("$root/config", 0o755, true)) {
            throw new \RuntimeException('vault: cannot create config/');
        }
        self::writeAtomic("$root/" . self::FILE, self::HEADER . base64_encode($blob) . "\n", 0o400);
    }

    /**
     * Exports the secrets as environment variables; a variable already set wins.
     *
     * @return list<string> names set
     */
    public static function apply(string $root, bool $local): array
    {
        if (!self::exists($root)) {
            return [];
        }
        $k = self::findKey($root, $local);
        if ($k === null) {
            throw new \RuntimeException('vault: no key (set ' . self::KEY_ENV . ')');
        }
        $set = [];
        foreach (self::open($root, $k) as $name => $v) {
            if (getenv($name) !== false) {
                continue;
            }
            putenv("$name=$v");
            $_ENV[$name] = $v;
            $set[] = $name;
        }
        return $set;
    }

    private static function writeAtomic(string $path, string $data, int $mode): void
    {
        $tmp = dirname($path) . '/.vault-' . bin2hex(random_bytes(6));
        $f = fopen($tmp, 'x');
        if ($f === false) {
            throw new \RuntimeException("vault: cannot write $path");
        }
        try {
            if (fwrite($f, $data) !== strlen($data) || !chmod($tmp, $mode) || !fflush($f) || !fsync($f)) {
                throw new \RuntimeException("vault: cannot write $path");
            }
        } finally {
            fclose($f);
        }
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("vault: cannot write $path");
        }
    }
}
