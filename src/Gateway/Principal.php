<?php

declare(strict_types=1);

namespace Seha\Gateway;

/** The authenticated caller. */
final class Principal
{
    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $subject,
        public readonly array $scopes,
        public readonly string $tokenId,
        public readonly float $expiresAt,
    ) {
    }

    public function hasScope(string $s): bool
    {
        return in_array($s, $this->scopes, true);
    }
}
