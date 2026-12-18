<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Unit\Request;

/** One validated call, given to a gateway handler. */
final class Call
{
    /** @var list<string> Set-Cookie values */
    public array $cookies = [];
    /** @var array{limit: int, next?: string}|null set by paginate() */
    public ?array $list = null;
    private ?PageSessions $pages = null;
    /** Cookie value of the page session of the request, if any. */
    private string $pageValue = '';

    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $query
     */
    public function __construct(
        public readonly Route $route,
        public readonly string $trace,
        public readonly array $params,
        public readonly array $query,
        public readonly mixed $input,
        public readonly string $clientIp,
        public readonly ?Principal $principal,
        public readonly HttpRequest $http,
    ) {
    }

    /** Input as associative arrays. */
    public function input(): array
    {
        if ($this->input === null) {
            return [];
        }
        $a = json_decode((string) json_encode($this->input), true);
        return is_array($a) ? $a : [];
    }

    public function bindPage(PageSessions $pages, string $value): void
    {
        $this->pages = $pages;
        $this->pageValue = $value;
    }

    /**
     * Checks the credentials and opens a page session, closing the one the
     * request carried. Bad credentials come back as a form error on the field
     * "password". Page routes only.
     */
    public function signIn(string $email, string $password): void
    {
        if ($this->pages === null) {
            throw new \LogicException('SignIn is only available on page routes with page sessions');
        }
        try {
            $sub = $this->pages->verify($this->clientIp, $email, $password);
        } catch (GatewayError $e) {
            if ($e->kind === 'auth.invalid') {
                throw new GatewayError('input.invalid', '', [['path' => '/password', 'rule' => 'credentials']]);
            }
            throw $e;
        }
        if ($this->pageValue !== '') {
            $this->pages->close($this->pageValue);
        }
        $this->pageValue = $this->pages->open($sub);
        $this->setCookie(Gateway::PAGE_COOKIE . "={$this->pageValue}; Path=/; HttpOnly; Secure; SameSite=Lax");
    }

    /** Closes the page session of the request, if any. */
    public function signOut(): void
    {
        if ($this->pages === null) {
            throw new \LogicException('SignOut is only available on page routes with page sessions');
        }
        if ($this->pageValue !== '') {
            $this->pages->close($this->pageValue);
            $this->pageValue = '';
        }
        $this->setCookie(Gateway::PAGE_COOKIE . '=; Path=/; Max-Age=0; HttpOnly; Secure; SameSite=Lax');
    }

    /** The same request object unit handlers receive. */
    public function request(): Request
    {
        $r = $this->unitRequest()->withPager(function (array $p): void {
            $this->list = $p;
        });
        return $this->pages === null ? $r : $r->withPage($this->signIn(...), $this->signOut(...));
    }

    private function unitRequest(): Request
    {
        return Request::fromMessage([
            'op' => $this->route->handler, 'trace' => $this->trace, 'params' => $this->params,
            'query' => $this->query, 'input' => $this->input(),
            'principal' => $this->principal === null ? null : ['sub' => $this->principal->subject, 'scopes' => $this->principal->scopes],
        ]);
    }

    /**
     * Adds meta.page to the response: the page size and the cursor of the
     * next page (empty on the last page).
     */
    public function paginate(string $next, int $limit): void
    {
        $this->list = $next === '' ? ['limit' => $limit] : ['limit' => $limit, 'next' => $next];
    }

    public function setCookie(string $value): void
    {
        $this->cookies[] = $value;
    }
}
