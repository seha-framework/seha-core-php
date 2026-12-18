<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Schema\Schema;

/** A route of contract/routes.toml. */
final class Route
{
    /** @var list<array{0: string, 1: string}> segments: [literal, ''] or ['', param name] */
    public array $segs = [];

    /**
     * @param list<string> $scopes
     * @param array<string, string> $params
     */
    public function __construct(
        public readonly string $id,
        public readonly string $method,
        public readonly string $path,
        public readonly string $access,
        public readonly array $scopes,
        public readonly array $params,
        public readonly ?Schema $query,
        public readonly ?Schema $input,
        public readonly Schema $output,
        public readonly ?string $inputFile,
        public readonly int $status,
        public readonly ?Rate $rate,
        public readonly bool $idempotent,
        public readonly string $handler,
        public readonly string $unit,
        public readonly string $outputFile = '',
        public readonly ?string $queryFile = null,
        public readonly string $view = '',
        public readonly string $redirect = '',
    ) {
    }

    /** An HTML page route. */
    public function isPage(): bool
    {
        return $this->view !== '';
    }
}
