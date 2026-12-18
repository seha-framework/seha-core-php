<?php

declare(strict_types=1);

namespace Seha\Haul;

use Seha\I18n;

/** Schedule expression: minute hour day-of-month month day-of-week. */
final class Cron
{
    private int $min;
    private int $hour;
    private int $dom;
    private int $mon;
    private int $dow;
    private bool $domAny;
    private bool $dowAny;

    public function __construct(string $expr)
    {
        $f = preg_split('/\s+/', trim($expr)) ?: [];
        if (trim($expr) === '' || count($f) !== 5) {
            throw new HaulError(I18n::t('five fields expected: minute hour day month weekday'));
        }
        [$this->min] = self::field($f[0], 0, 59);
        [$this->hour] = self::field($f[1], 0, 23);
        [$this->dom, $this->domAny] = self::field($f[2], 1, 31);
        [$this->mon] = self::field($f[3], 1, 12);
        [$this->dow, $this->dowAny] = self::field($f[4], 0, 7);
        if ($this->dow & (1 << 7)) {
            $this->dow |= 1;
        }
    }

    /** @return array{0: int, 1: bool} */
    private static function field(string $f, int $lo, int $hi): array
    {
        $bits = 0;
        foreach (explode(',', $f) as $part) {
            $step = 1;
            if (str_contains($part, '/')) {
                [$part, $s] = explode('/', $part, 2);
                if (!ctype_digit($s) || (int) $s < 1 || (int) $s > $hi) {
                    throw new HaulError(I18n::f('invalid step in %q', "$part/$s"));
                }
                $step = (int) $s;
            }
            $a = $lo;
            $b = $hi;
            if ($part === '*') {
            } elseif (str_contains($part, '-')) {
                [$x, $y] = explode('-', $part, 2);
                if (!ctype_digit($x) || !ctype_digit($y) || (int) $x > (int) $y) {
                    throw new HaulError(I18n::f('invalid range %q', $part));
                }
                [$a, $b] = [(int) $x, (int) $y];
            } else {
                if (!ctype_digit($part)) {
                    throw new HaulError(I18n::f('invalid value %q', $part));
                }
                $a = $b = (int) $part;
                if ($step > 1) {
                    $b = $hi;
                }
            }
            if ($a < $lo || $b > $hi) {
                throw new HaulError(I18n::f('%q is outside %d-%d', $part, $lo, $hi));
            }
            for ($v = $a; $v <= $b; $v += $step) {
                $bits |= 1 << $v;
            }
        }
        return [$bits, $f === '*'];
    }

    private function day(int $day, int $wd): bool
    {
        $dom = (bool) ($this->dom >> $day & 1);
        $dow = (bool) ($this->dow >> $wd & 1);
        return match (true) {
            $this->domAny && $this->dowAny => true,
            $this->domAny => $dow,
            $this->dowAny => $dom,
            default => $dom || $dow,
        };
    }

    public function next(\DateTimeZone $zone, float $after): ?\DateTimeImmutable
    {
        $t = intdiv((int) floor($after), 60) * 60 + 60;
        $end = $t + 366 * 24 * 3600 * 5;
        while ($t < $end) {
            $d = (new \DateTimeImmutable('@' . $t))->setTimezone($zone);
            [$mi, $h, $day, $mo, $wd] = array_map('intval', explode(' ', $d->format('i G j n w')));
            if (!($this->hour >> $h & 1) || !($this->mon >> $mo & 1) || !$this->day($day, $wd)) {
                $t += (60 - $mi) * 60;
                continue;
            }
            if ($this->min >> $mi & 1) {
                return $d;
            }
            $t += 60;
        }
        return null;
    }

    public static function label(\DateTimeImmutable $d): string
    {
        return $d->format('Y-m-d H:i T');
    }
}
