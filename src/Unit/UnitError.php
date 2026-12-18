<?php

declare(strict_types=1);

namespace Seha\Unit;

/** An error whose kind belongs to the SEHA catalog; forwarded to the gateway. */
final class UnitError extends \RuntimeException
{
    /** @param list<array{path: string, rule: string}> $fields */
    public function __construct(public readonly string $kind, string $message = '', public readonly array $fields = [])
    {
        parent::__construct($message === '' ? $kind : $message);
    }
}
