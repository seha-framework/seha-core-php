<?php

declare(strict_types=1);

namespace Seha\Unit;

/** A call received from the gateway. Input was validated by the gateway. */
final class Request
{
    private ?\Closure $signIn = null;
    private ?\Closure $signOut = null;
    private ?\Closure $pager = null;
    /** @var array{limit: int, next?: string}|null */
    private ?array $listPage = null;
    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $query
     * @param list<string> $scopes
     */
    private function __construct(
        public readonly string $op,
        public readonly string $trace,
        public readonly ?string $subject,
        public readonly array $scopes,
        public readonly array $params,
        public readonly array $query,
        public readonly mixed $input,
    ) {
    }

    /** @param array<string, mixed> $m */
    public static function fromMessage(array $m): self
    {
        $p = $m['principal'] ?? null;
        $params = is_array($m['params'] ?? null) ? $m['params'] : [];
        foreach ($params as $k => $v) {
            if (!is_string($k) || !is_string($v)) {
                throw new UnitError('request.malformed', 'invalid params');
            }
        }
        return new self(
            (string) ($m['op'] ?? ''),
            is_string($m['trace'] ?? null) ? $m['trace'] : '',
            is_array($p) && is_string($p['sub'] ?? null) ? $p['sub'] : null,
            is_array($p) && is_array($p['scopes'] ?? null) ? array_values(array_filter($p['scopes'], 'is_string')) : [],
            $params,
            is_array($m['query'] ?? null) ? $m['query'] : [],
            $m['input'] ?? null,
        );
    }

    /**
     * Gives a gateway page call its session functions.
     *
     * @param \Closure(string, string): void $signIn
     * @param \Closure(): void $signOut
     */
    public function withPage(\Closure $signIn, \Closure $signOut): self
    {
        $r = clone $this;
        $r->signIn = $signIn;
        $r->signOut = $signOut;
        return $r;
    }

    /** Sends every page set by paginate() to $pager as well. */
    public function withPager(\Closure $pager): self
    {
        $r = clone $this;
        $r->pager = $pager;
        return $r;
    }

    /**
     * Adds meta.page to the response: the page size and the cursor of the
     * next page (empty on the last page).
     */
    public function paginate(string $next, int $limit): void
    {
        $this->listPage = $next === '' ? ['limit' => $limit] : ['limit' => $limit, 'next' => $next];
        if ($this->pager !== null) {
            ($this->pager)($this->listPage);
        }
    }

    /** @return array{limit: int, next?: string}|null */
    public function listPage(): ?array
    {
        return $this->listPage;
    }

    /**
     * Checks the credentials and opens a page session, closing the one the
     * request carried. Bad credentials come back as a form error on the field
     * "password". Page routes only.
     */
    public function signIn(string $email, string $password): void
    {
        if ($this->signIn === null) {
            throw new \LogicException('SignIn is only available on page routes with page sessions');
        }
        ($this->signIn)($email, $password);
    }

    /** Closes the page session of the request, if any. */
    public function signOut(): void
    {
        if ($this->signOut === null) {
            throw new \LogicException('SignOut is only available on page routes with page sessions');
        }
        ($this->signOut)();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** Throws authz.scope_missing unless the caller holds $scope. */
    public function requireScope(string $scope): void
    {
        if (!$this->hasScope($scope)) {
            throw new UnitError('authz.scope_missing', 'missing scope');
        }
    }

    /** Throws auth.missing on a call without a principal. */
    public function requireSubject(): string
    {
        if ($this->subject === null) {
            throw new UnitError('auth.missing', 'authentication required');
        }
        return $this->subject;
    }
}
