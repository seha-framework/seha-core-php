<?php

declare(strict_types=1);

namespace Seha\Log;

/**
 * One JSON object per line on stderr. Keys that look sensitive are masked
 * before writing, at any depth.
 */
final class Logger
{
    private const SENSITIVE = '/pass|secret|token|key|auth|cookie|session|card|iban|ssn/i';
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warn' => 2, 'error' => 3];

    /** @param resource|null $out */
    public function __construct(private readonly string $min = 'info', private $out = null, private readonly string $channel = 'app')
    {
        if (!isset(self::LEVELS[$min])) {
            throw new \InvalidArgumentException("unknown level $min");
        }
        // STDERR is only defined for the CLI SAPI.
        $this->out ??= defined('STDERR') ? \STDERR : fopen('php://stderr', 'w');
    }

    public function security(): self
    {
        return new self($this->min, $this->out, 'security');
    }

    /** @param array<string, mixed> $fields */
    public function log(string $level, string $msg, array $fields = []): void
    {
        if (!isset(self::LEVELS[$level]) || self::LEVELS[$level] < self::LEVELS[$this->min]) {
            return;
        }
        $line = ['time' => (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'), 'level' => strtoupper($level), 'channel' => $this->channel, 'msg' => $msg]
            + self::mask($fields);
        fwrite($this->out, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n");
    }

    /** @param array<string, mixed> $f */
    public function info(string $msg, array $f = []): void
    {
        $this->log('info', $msg, $f);
    }

    /** @param array<string, mixed> $f */
    public function warn(string $msg, array $f = []): void
    {
        $this->log('warn', $msg, $f);
    }

    /** @param array<string, mixed> $f */
    public function error(string $msg, array $f = []): void
    {
        $this->log('error', $msg, $f);
    }

    /**
     * @param array<mixed> $a
     * @return array<mixed>
     */
    public static function mask(array $a): array
    {
        foreach ($a as $k => $v) {
            if (is_string($k) && preg_match(self::SENSITIVE, $k) === 1) {
                $a[$k] = '[secret]';
            } elseif (is_array($v)) {
                $a[$k] = self::mask($v);
            }
        }
        return $a;
    }
}
