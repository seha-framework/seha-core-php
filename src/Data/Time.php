<?php

declare(strict_types=1);

namespace Seha\Data;

/** Timestamps as stored by both cores (SQLite text, PostgreSQL timestamptz) and as the API returns them. */
final class Time
{
    /** Value to bind for a timestamp column. */
    public static function db(Db $db, ?float $t = null): string
    {
        $t ??= microtime(true);
        $frac = rtrim(sprintf('%06d', (int) round(fmod($t, 1) * 1e6) % 1000000), '0');
        $base = gmdate('Y-m-d H:i:s', (int) floor($t)) . ($frac !== '' ? ".$frac" : '');
        if ($db->driver === 'mysql') {
            return gmdate('Y-m-d H:i:s', (int) floor($t)) . sprintf('.%06d', (int) round(fmod($t, 1) * 1e6) % 1000000);
        }
        return $db->driver === 'postgres' ? "$base+00:00" : "$base +0000 UTC";
    }

    /** Parses a stored timestamp; null when unreadable. */
    public static function parse(string $s): ?float
    {
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})[ T]([0-9]{2}:[0-9]{2}:[0-9]{2})(\.[0-9]{1,9})?(?: ?(Z|[+-][0-9]{2}(?::?[0-9]{2})?)(?: [A-Z]{3,5})?)?$/D', $s, $m) !== 1) {
            return null;
        }
        $zone = ($m[4] ?? '') === '' || $m[4] === 'Z' ? '+00:00' : $m[4];
        if (strlen($zone) === 3) {
            $zone .= ':00';
        }
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:sP', "{$m[1]} {$m[2]}$zone");
        return $d === false ? null : $d->getTimestamp() + (float) ('0' . ($m[3] ?? ''));
    }

    /** RFC 3339 in UTC, whole seconds, as the JSON format "date-time" expects. */
    public static function rfc3339(string|float $t): string
    {
        $v = is_string($t) ? self::parse($t) : $t;
        if ($v === null) {
            throw new \InvalidArgumentException("unreadable timestamp \"$t\"");
        }
        return gmdate('Y-m-d\TH:i:s\Z', (int) floor($v));
    }
}
