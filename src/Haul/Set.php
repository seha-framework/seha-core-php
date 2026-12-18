<?php

declare(strict_types=1);

namespace Seha\Haul;

use Seha\Gateway\Config;
use Seha\Gateway\Toml;
use Seha\I18n;
use Seha\Schema\Schema;

/** The declarations of contract/jobs.toml and contract/shift.toml (both optional). */
final class Set
{
    private const JOB_NAME = '/^[a-z][a-z0-9_]{0,40}(\.[a-z][a-z0-9_]{0,40}){0,3}$/D';
    private const QUEUE = '/^[a-z][a-z0-9_]{0,40}$/D';

    /**
     * @param array<string, Job> $jobs
     * @param list<Shift> $shifts
     */
    public function __construct(public readonly array $jobs, public readonly array $shifts)
    {
    }

    /** @return list<string> */
    public function names(): array
    {
        $n = array_keys($this->jobs);
        sort($n);
        return $n;
    }

    /** Formats seconds as Go's time.Duration.String does. */
    public static function goDuration(float $seconds): string
    {
        $ns = (int) round($seconds * 1e9);
        if ($ns === 0) {
            return '0s';
        }
        $sign = $ns < 0 ? '-' : '';
        $ns = abs($ns);
        $frac = static function (int $v, int $unit, int $digits): string {
            $whole = intdiv($v, $unit);
            $rest = $v % $unit;
            return $rest === 0 ? (string) $whole : $whole . '.' . rtrim(sprintf("%0{$digits}d", $rest), '0');
        };
        if ($ns < 1000) {
            return $sign . $ns . 'ns';
        }
        if ($ns < 1000000) {
            return $sign . $frac($ns, 1000, 3) . 'µs';
        }
        if ($ns < 1000000000) {
            return $sign . $frac($ns, 1000000, 6) . 'ms';
        }
        $h = intdiv($ns, 3600 * 1000000000);
        $ns %= 3600 * 1000000000;
        $m = intdiv($ns, 60 * 1000000000);
        $ns %= 60 * 1000000000;
        return $sign . ($h ? "{$h}h" : '') . ($h || $m ? "{$m}m" : '') . $frac($ns, 1000000000, 9) . 's';
    }

    private static function duration(mixed $s, float $def, float $lo, float $hi): float
    {
        if ($s === null || $s === '') {
            return $def;
        }
        try {
            $d = is_string($s) ? Config::duration($s) : null;
        } catch (\InvalidArgumentException) {
            $d = null;
        }
        if ($d === null || $d < $lo || $d > $hi) {
            throw new HaulError(I18n::f('duration %q must be between %s and %s', is_string($s) ? $s : json_encode($s),
                self::goDuration($lo), self::goDuration($hi)));
        }
        return $d;
    }

    private static function unknown(array $entry, array $allowed): void
    {
        $extra = array_diff(array_keys($entry), $allowed);
        sort($extra);
        if ($extra !== []) {
            throw new HaulError(I18n::f('unknown keys: %s', implode(', ', $extra)));
        }
    }

    private static function read(string $path): array
    {
        return is_file($path) ? Toml::file($path) : [];
    }

    /** JSON value of a TOML value: tables become objects. */
    public static function json(mixed $v): mixed
    {
        if (is_array($v)) {
            if ($v === [] || !array_is_list($v)) {
                $o = new \stdClass();
                foreach ($v as $k => $x) {
                    $o->{$k} = self::json($x);
                }
                return $o;
            }
            return array_map(self::json(...), $v);
        }
        return $v;
    }

    private static function job(array $rj, string $contract): Job
    {
        self::unknown($rj, ['name', 'queue', 'input', 'timeout', 'attempts', 'backoff']);
        $name = $rj['name'] ?? null;
        if (!is_string($name) || preg_match(self::JOB_NAME, $name) !== 1) {
            throw new HaulError(I18n::t('name must look like mail.welcome (lowercase, dot-separated)'));
        }
        $queue = ($rj['queue'] ?? '') === '' ? 'default' : $rj['queue'];
        if (!is_string($queue) || preg_match(self::QUEUE, $queue) !== 1) {
            throw new HaulError(I18n::f('invalid queue %q', (string) $queue));
        }
        $rel = $rj['input'] ?? '';
        if (!is_string($rel) || $rel === '') {
            throw new HaulError(I18n::t('input is required (JSON Schema file in contract/)'));
        }
        if ($rel[0] === '/' || str_contains($rel, '\\') || in_array('..', explode('/', $rel), true)) {
            throw new HaulError(I18n::f('input: %w', 'path escapes contract/'));
        }
        $path = "$contract/$rel";
        $real = realpath($path);
        if ($real === false) {
            throw new HaulError(I18n::f('input: %w', "open $rel: no such file or directory"));
        }
        if (!str_starts_with($real, realpath($contract) . DIRECTORY_SEPARATOR)) {
            throw new HaulError(I18n::f('input: %w', 'path escapes contract/'));
        }
        try {
            $schema = Schema::fromFile($path);
        } catch (\Throwable $e) {
            throw new HaulError(I18n::f('input %s: %w', $rel, $e->getMessage()));
        }
        try {
            $timeout = self::duration($rj['timeout'] ?? null, 60.0, 1.0, 3600.0);
        } catch (HaulError $e) {
            throw new HaulError(I18n::f('timeout: %w', $e->getMessage()));
        }
        try {
            $backoff = self::duration($rj['backoff'] ?? null, 10.0, 1.0, 3600.0);
        } catch (HaulError $e) {
            throw new HaulError(I18n::f('backoff: %w', $e->getMessage()));
        }
        $attempts = $rj['attempts'] ?? 3;
        if (!is_int($attempts) || $attempts < 1 || $attempts > 25) {
            throw new HaulError(I18n::t('attempts must be between 1 and 25'));
        }
        return new Job($name, $queue, $schema, $rel, $timeout, $attempts, $backoff);
    }

    public static function zone(mixed $name): \DateTimeZone
    {
        if (!is_string($name) || $name === '' || $name === 'Local' || !in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) && $name !== 'UTC') {
            throw new HaulError(I18n::f('unknown zone %q', is_string($name) ? $name : ''));
        }
        return new \DateTimeZone($name);
    }

    /** @param array<string, Job> $jobs */
    private static function shift(array $rs, array $jobs): Shift
    {
        self::unknown($rs, ['name', 'every', 'zone', 'job', 'input']);
        $name = $rs['name'] ?? null;
        if (!is_string($name) || preg_match(self::JOB_NAME, $name) !== 1) {
            throw new HaulError(I18n::t('name must look like reports.daily (lowercase, dot-separated)'));
        }
        if (($rs['zone'] ?? '') === '') {
            throw new HaulError(I18n::t('zone is required (for example "UTC" or "Europe/Paris")'));
        }
        $zone = self::zone($rs['zone']);
        $every = is_string($rs['every'] ?? null) ? $rs['every'] : '';
        try {
            $cron = new Cron($every);
        } catch (HaulError $e) {
            throw new HaulError(I18n::f('every %q: %w', $every, $e->getMessage()));
        }
        $job = is_string($rs['job'] ?? null) ? ($jobs[$rs['job']] ?? null) : null;
        if ($job === null) {
            throw new HaulError(I18n::f('unknown job %q', is_string($rs['job'] ?? null) ? $rs['job'] : ''));
        }
        $input = is_array($rs['input'] ?? null) ? $rs['input'] : [];
        [, $errs] = $job->input->validate(self::json($input));
        if ($errs !== null) {
            throw new HaulError(I18n::f('input does not match %s: %s %s', $job->inputFile, $errs[0]['path'], $errs[0]['rule']));
        }
        $s = new Shift($name, $every, $zone, $job->name, $input, $cron);
        if ($s->next((float) gmmktime(0, 0, 0, 1, 1, 2000)) === null) {
            throw new HaulError(I18n::f('every %q: never runs', $every));
        }
        return $s;
    }

    public static function load(string $root): self
    {
        $contract = "$root/contract";
        try {
            $raw = self::read("$contract/jobs.toml");
            self::unknown($raw, ['job']);
        } catch (\Throwable $e) {
            throw new HaulError(I18n::f('contract/jobs.toml: %w', $e->getMessage()));
        }
        $errs = [];
        $jobs = [];
        foreach (array_values(is_array($raw['job'] ?? null) ? $raw['job'] : []) as $i => $rj) {
            $label = is_array($rj) && is_string($rj['name'] ?? null) && $rj['name'] !== '' ? $rj['name'] : '#' . ($i + 1);
            try {
                $j = self::job(is_array($rj) ? $rj : [], $contract);
            } catch (HaulError $e) {
                $errs[] = I18n::f('job %s: %w', $label, $e->getMessage());
                continue;
            }
            if (isset($jobs[$j->name])) {
                $errs[] = I18n::f('job %s: duplicate name', $j->name);
                continue;
            }
            $jobs[$j->name] = $j;
        }
        $shifts = [];
        try {
            $raw = self::read("$contract/shift.toml");
            self::unknown($raw, ['shift']);
        } catch (\Throwable $e) {
            $errs[] = I18n::f('contract/shift.toml: %w', $e->getMessage());
            $raw = [];
        }
        $seen = [];
        foreach (array_values(is_array($raw['shift'] ?? null) ? $raw['shift'] : []) as $i => $rs) {
            $label = is_array($rs) && is_string($rs['name'] ?? null) && $rs['name'] !== '' ? $rs['name'] : '#' . ($i + 1);
            try {
                $s = self::shift(is_array($rs) ? $rs : [], $jobs);
            } catch (HaulError $e) {
                $errs[] = I18n::f('shift %s: %w', $label, $e->getMessage());
                continue;
            }
            if (isset($seen[$s->name])) {
                $errs[] = I18n::f('shift %s: duplicate name', $s->name);
                continue;
            }
            $seen[$s->name] = true;
            $shifts[] = $s;
        }
        if ($errs !== []) {
            throw new HaulError(implode("\n", $errs));
        }
        return new self($jobs, $shifts);
    }
}
