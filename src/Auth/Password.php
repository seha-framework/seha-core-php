<?php

declare(strict_types=1);

namespace Seha\Auth;

/** Argon2id hashing in the PHC format shared with the Go core. */
final class Password
{
    private string $dummy;

    public function __construct(
        private readonly int $memoryKiB,
        private readonly int $iterations,
        private readonly int $parallelism,
        public readonly int $minLength,
        public readonly int $maxLength,
    ) {
        if ($memoryKiB < 1 || $iterations < 1 || $parallelism < 1) {
            throw new \InvalidArgumentException('incomplete Argon2id parameters');
        }
        $this->dummy = $this->rawHash(str_repeat("\0", 24));
    }

    public function checkPolicy(string $pw): bool
    {
        if (!mb_check_encoding($pw, 'UTF-8')) {
            return false;
        }
        $n = mb_strlen($pw, 'UTF-8');
        return $n >= $this->minLength && $n <= $this->maxLength;
    }

    public function hash(string $pw): string
    {
        if (!$this->checkPolicy($pw)) {
            throw new \InvalidArgumentException("password: {$this->minLength} to {$this->maxLength} characters");
        }
        return $this->rawHash($pw);
    }

    private function rawHash(string $pw): string
    {
        return password_hash($pw, PASSWORD_ARGON2ID, [
            'memory_cost' => $this->memoryKiB, 'time_cost' => $this->iterations, 'threads' => $this->parallelism,
        ]);
    }

    /** @return array{0: bool, 1: bool} matches, needs a new hash */
    public function verify(string $hash, string $pw): array
    {
        if (preg_match('/^\$argon2id\$v=19\$m=([0-9]+),t=([0-9]+),p=([0-9]+)\$[A-Za-z0-9+\/]+\$[A-Za-z0-9+\/]+$/D', $hash, $m) !== 1
            || strlen($pw) > 4 * $this->maxLength) {
            $this->dummy($pw);
            return [false, false];
        }
        if (!password_verify($pw, $hash)) {
            return [false, false];
        }
        $rehash = (int) $m[1] < $this->memoryKiB || (int) $m[2] < $this->iterations || (int) $m[3] !== $this->parallelism;
        return [true, $rehash];
    }

    /** Spends the cost of a real verification (unknown account). */
    public function dummy(string $pw): void
    {
        password_verify(substr($pw, 0, 4 * $this->maxLength), $this->dummy);
    }
}
