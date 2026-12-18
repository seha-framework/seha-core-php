<?php

declare(strict_types=1);

namespace Seha\Auth;

/** PASETO v4.public (Ed25519), with footer and implicit assertion. */
final class Paseto
{
    private const HEADER = 'v4.public.';

    public static function pae(string ...$pieces): string
    {
        $out = pack('P', count($pieces) & PHP_INT_MAX);
        foreach ($pieces as $p) {
            $out .= pack('P', strlen($p) & PHP_INT_MAX) . $p;
        }
        return $out;
    }

    public static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function unb64(string $s): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $s) !== 1 || strlen($s) % 4 === 1) {
            return null;
        }
        $raw = base64_decode(strtr($s, '-_', '+/'), true);
        return $raw !== false && self::b64($raw) === $s ? $raw : null;
    }

    public static function sign(string $sk, string $message, string $footer, string $implicit): string
    {
        $sig = sodium_crypto_sign_detached(self::pae(self::HEADER, $message, $footer, $implicit), $sk);
        $tok = self::HEADER . self::b64($message . $sig);
        return $footer !== '' ? $tok . '.' . self::b64($footer) : $tok;
    }

    public static function footer(string $token, int $max): ?string
    {
        if (!str_starts_with($token, self::HEADER)) {
            return null;
        }
        $parts = explode('.', substr($token, strlen(self::HEADER)));
        if (count($parts) !== 2 || strlen($parts[1]) > intdiv($max * 4 + 2, 3)) {
            return null;
        }
        $f = self::unb64($parts[1]);
        return $f === null || $f === '' ? null : $f;
    }

    public static function verify(string $pk, string $token, string $implicit): ?string
    {
        if (strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || !str_starts_with($token, self::HEADER)) {
            return null;
        }
        $parts = explode('.', substr($token, strlen(self::HEADER)));
        if (count($parts) > 2) {
            return null;
        }
        $body = self::unb64($parts[0]);
        if ($body === null || strlen($body) < SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        $footer = '';
        if (count($parts) === 2) {
            $footer = self::unb64($parts[1]);
            if ($footer === null || $footer === '') {
                return null;
            }
        }
        $msg = substr($body, 0, -SODIUM_CRYPTO_SIGN_BYTES);
        $sig = substr($body, -SODIUM_CRYPTO_SIGN_BYTES);
        return sodium_crypto_sign_verify_detached($sig, self::pae(self::HEADER, $msg, $footer, $implicit), $pk) ? $msg : null;
    }
}
