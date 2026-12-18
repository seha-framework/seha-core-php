<?php

declare(strict_types=1);

namespace Seha\Auth;

/**
 * The local key ring, same layout as the Go core:
 *   <dir>/secret.key          32 random bytes (hex), HMAC derivations
 *   <dir>/signing/<kid>.pem   Ed25519 PKCS#8 key; kid = UTC timestamp + random suffix
 * Directories 0700, files 0600, no symbolic links. The newest key signs.
 */
final class Keys
{
    public const RETAIN = 7200;
    private const KID = '/^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{8}$/D';
    /** DER prefix of an Ed25519 PKCS#8 private key; the 32-byte seed follows. */
    private const PKCS8_PREFIX = "\x30\x2e\x02\x01\x00\x30\x05\x06\x03\x2b\x65\x70\x04\x22\x04\x20";

    /** @param array<string, array{sk: string, pk: string}> $keys sorted oldest first */
    private function __construct(private readonly array $keys, private readonly string $secret)
    {
    }

    public static function load(string $dir): self
    {
        foreach ([$dir, "$dir/signing"] as $d) {
            self::checkPrivate($d, true);
        }
        self::checkPrivate("$dir/secret.key", false);
        $secret = hex2bin(trim((string) file_get_contents("$dir/secret.key"))) ?: '';
        if (strlen($secret) !== 32) {
            throw new \RuntimeException("$dir/secret.key: 32 hex bytes expected");
        }
        $keys = [];
        foreach (scandir("$dir/signing") ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $kid = str_ends_with($name, '.pem') ? substr($name, 0, -4) : '';
            if (preg_match(self::KID, $kid) !== 1) {
                throw new \RuntimeException("signing/$name: unexpected file name");
            }
            $path = "$dir/signing/$name";
            self::checkPrivate($path, false);
            $seed = self::readSeed((string) file_get_contents($path), $path);
            $pair = sodium_crypto_sign_seed_keypair($seed);
            $keys[$kid] = ['sk' => sodium_crypto_sign_secretkey($pair), 'pk' => sodium_crypto_sign_publickey($pair)];
        }
        if ($keys === []) {
            throw new \RuntimeException('no signing key: run "./lode keys:rotate"');
        }
        ksort($keys, SORT_STRING);
        return new self($keys, $secret);
    }

    private static function readSeed(string $pem, string $path): string
    {
        if (preg_match('/^-----BEGIN PRIVATE KEY-----\n([A-Za-z0-9+\/=\n]+)-----END PRIVATE KEY-----\n?$/D', $pem, $m) !== 1) {
            throw new \RuntimeException("$path: PKCS#8 PEM expected");
        }
        $der = base64_decode(str_replace("\n", '', $m[1]), true);
        if ($der === false || strlen($der) !== 48 || !str_starts_with($der, self::PKCS8_PREFIX)) {
            throw new \RuntimeException("$path: Ed25519 key expected");
        }
        return substr($der, 16);
    }

    private static function checkPrivate(string $p, bool $dir): void
    {
        clearstatcache(true, $p);
        if (!file_exists($p) && !is_link($p)) {
            throw new \RuntimeException('no signing key: run "./lode keys:rotate"');
        }
        if (is_link($p)) {
            throw new \RuntimeException("$p: symbolic link refused");
        }
        if ($dir !== is_dir($p)) {
            throw new \RuntimeException("$p: unexpected file type");
        }
        if ((fileperms($p) & 0o077) !== 0) {
            throw new \RuntimeException("$p: permissions too open (group or others)");
        }
    }

    /** @return array{0: string, 1: string} kid, secret key */
    public function active(): array
    {
        $kid = array_key_last($this->keys);
        return [$kid, $this->keys[$kid]['sk']];
    }

    public function publicKey(string $kid): ?string
    {
        return $this->keys[$kid]['pk'] ?? null;
    }

    public function derive(string $label): string
    {
        return hash_hmac('sha256', "seha/$label", $this->secret, true);
    }

    /**
     * Creates a new active key (and the master secret when missing), then removes
     * keys replaced more than RETAIN seconds ago. Returns the new kid.
     */
    public static function rotate(string $dir, ?int $now = null): string
    {
        $now ??= time();
        foreach ([$dir, "$dir/signing"] as $d) {
            if (!is_dir($d) && !mkdir($d, 0o700, true) && !is_dir($d)) {
                throw new \RuntimeException("cannot create $d");
            }
            chmod($d, 0o700);
            self::checkPrivate($d, true);
        }
        if (!file_exists("$dir/secret.key")) {
            self::writePrivate("$dir/secret.key", bin2hex(random_bytes(32)) . "\n");
        }
        $stamp = $now;
        $existing = [];
        foreach (scandir("$dir/signing") ?: [] as $name) {
            if (preg_match('/^([0-9]{8}T[0-9]{6}Z)-[0-9a-f]{8}\.pem$/D', $name, $m) === 1) {
                $t = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $m[1], new \DateTimeZone('UTC'));
                $existing[$name] = $t ? $t->getTimestamp() : 0;
            }
        }
        if ($existing !== []) {
            $last = max($existing);
            if ($stamp <= $last) {
                $stamp = $last + 1;
            }
        }
        $kid = gmdate('Ymd\THis\Z', $stamp) . '-' . bin2hex(random_bytes(4));
        $pair = sodium_crypto_sign_keypair();
        $seed = substr(sodium_crypto_sign_secretkey($pair), 0, 32);
        $pem = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode(self::PKCS8_PREFIX . $seed), 64, "\n")
            . "-----END PRIVATE KEY-----\n";
        self::writePrivate("$dir/signing/$kid.pem", $pem);
        $existing["$kid.pem"] = $stamp;
        asort($existing);
        $names = array_keys($existing);
        for ($i = 0; $i < count($names) - 1; $i++) {
            if ($now - $existing[$names[$i + 1]] > self::RETAIN) {
                unlink("$dir/signing/{$names[$i]}");
            }
        }
        self::load($dir);
        return $kid;
    }

    private static function writePrivate(string $p, string $data): void
    {
        $old = umask(0o077);
        try {
            $f = @fopen($p, 'x');
            if ($f === false) {
                throw new \RuntimeException("cannot create $p");
            }
            fwrite($f, $data);
            fclose($f);
            chmod($p, 0o600);
        } finally {
            umask($old);
        }
    }
}
