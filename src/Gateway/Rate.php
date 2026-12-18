<?php

declare(strict_types=1);

namespace Seha\Gateway;

/** A quota "N/unit/scope", e.g. "30/min/user". */
final class Rate
{
    private const UNITS = ['s' => 1, 'min' => 60, 'h' => 3600, 'd' => 86400];

    private function __construct(public readonly int $count, public readonly int $period, public readonly string $scope)
    {
    }

    public static function parse(string $s): self
    {
        $p = explode('/', $s);
        if (count($p) !== 3) {
            throw new \InvalidArgumentException("quota \"$s\": N/unit/scope expected");
        }
        if (preg_match('/^[1-9][0-9]{0,6}$/', $p[0]) !== 1 || (int) $p[0] > 1_000_000) {
            throw new \InvalidArgumentException("quota \"$s\": invalid number");
        }
        if (!isset(self::UNITS[$p[1]])) {
            throw new \InvalidArgumentException("quota \"$s\": unit among s, min, h, d");
        }
        if (!in_array($p[2], ['ip', 'user', 'account'], true)) {
            throw new \InvalidArgumentException("quota \"$s\": scope among ip, user, account");
        }
        return new self((int) $p[0], self::UNITS[$p[1]], $p[2]);
    }

    public function __toString(): string
    {
        return $this->count . '/' . array_search($this->period, self::UNITS, true) . '/' . $this->scope;
    }
}
