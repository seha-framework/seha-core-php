<?php

declare(strict_types=1);

namespace Seha\Unit;

/**
 * JSON decoding with the rules of the Go core's strictjson: valid UTF-8,
 * bounded depth, no duplicate keys. json_decode alone keeps the last duplicate.
 */
final class StrictJson
{
    public const MAX_DEPTH = 64;

    /** Returns null when the document is rejected. */
    public static function decode(string $json): mixed
    {
        if (!mb_check_encoding($json, 'UTF-8') || self::hasDuplicateKeys($json)) {
            return null;
        }
        try {
            return json_decode($json, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Same rules, objects decoded as \stdClass (the form Schema validates).
     *
     * @return array{0: bool, 1: mixed} accepted, value
     */
    public static function decodeObjects(string $json, int $depth = self::MAX_DEPTH): array
    {
        if ($json === '' || !mb_check_encoding($json, 'UTF-8') || self::hasDuplicateKeys($json)) {
            return [false, null];
        }
        try {
            return [true, json_decode($json, false, $depth + 1, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)];
        } catch (\JsonException) {
            return [false, null];
        }
    }

    /** Scans objects and reports a key seen twice at the same level. */
    private static function hasDuplicateKeys(string $s): bool
    {
        $stack = [];
        $len = strlen($s);
        $expectKey = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '"') {
                $start = $i;
                for ($i++; $i < $len && $s[$i] !== '"'; $i++) {
                    if ($s[$i] === '\\') {
                        $i++;
                    }
                }
                if ($expectKey && $stack !== []) {
                    $key = json_decode(substr($s, $start, $i - $start + 1));
                    $top = count($stack) - 1;
                    if ($stack[$top] !== null) {
                        if (isset($stack[$top][$key])) {
                            return true;
                        }
                        $stack[$top][$key] = true;
                    }
                    $expectKey = false;
                }
                continue;
            }
            switch ($c) {
                case '{':
                    $stack[] = [];
                    $expectKey = true;
                    break;
                case '[':
                    $stack[] = null;
                    break;
                case '}':
                case ']':
                    array_pop($stack);
                    break;
                case ',':
                    $expectKey = $stack !== [] && end($stack) !== null;
                    break;
            }
        }
        return false;
    }
}
