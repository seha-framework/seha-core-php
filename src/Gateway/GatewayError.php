<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Unit\UnitError;

/** An error answered with the catalogue entry of its kind. */
final class GatewayError extends \RuntimeException
{
    /**
     * @param list<array{path: string, rule: string}> $fields
     */
    public function __construct(
        public readonly string $kind,
        string $message = '',
        public readonly array $fields = [],
        public readonly int $retryAfter = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function wrap(\Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }
        if ($e instanceof UnitError) {
            return new self($e->kind, $e->getMessage() === $e->kind ? '' : $e->getMessage(), $e->fields, 0, $e);
        }
        return new self('system.fault', '', [], 0, $e);
    }
}
