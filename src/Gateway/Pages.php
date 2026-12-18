<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\I18n;
use Seha\Matcho\Set;
use Seha\Schema\Schema;

/**
 * HTML pages of the gateway: views from app/views, urlencoded forms with a
 * CSRF token bound to a pre-session cookie, files of public/ under /assets/,
 * HTML error pages. Same behaviour and token format as the Go gateway.
 */
trait Pages
{
    private ?Set $views = null;
    private bool $rootPage = false;
    private string $pageKey = '';
    private ?PageSessions $pages = null;

    /** Reports whether the contract declares HTML pages. */
    public function hasPages(): bool
    {
        return $this->views !== null;
    }

    /** Attaches the store of signed-in page sessions. */
    public function usePageSessions(PageSessions $p): void
    {
        $this->pages = $p;
    }

    /**
     * The signed-in principal and its cookie, if any.
     *
     * @return array{0: ?Principal, 1: string}
     */
    private function pageSession(HttpRequest $req): array
    {
        $v = $req->cookie(self::PAGE_COOKIE);
        if ($v === null || $this->pages === null) {
            return [null, ''];
        }
        $p = $this->pages->lookup($v);
        return $p === null ? [null, ''] : [$p, $v];
    }

    public static function pageCsp(): string
    {
        return "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; "
            . "connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";
    }

    /** Sets the key that signs the CSRF tokens of page forms. */
    public function usePageKey(string $key): void
    {
        $this->pageKey = $key;
    }

    /** Loads app/views when the contract declares pages, and checks every view against its routes. */
    private function setupPages(): void
    {
        $uses = [];
        foreach ($this->contract->routes as $r) {
            if (!$r->isPage()) {
                continue;
            }
            $uses[$r->view][] = $r->method === 'GET' ? ['output' => $r->output] : ['input' => $r->input];
            if ($r->path === '/') {
                $this->rootPage = true;
            }
        }
        if ($uses === []) {
            return;
        }
        $manifest = is_file("{$this->root}/seha.toml") ? Toml::file("{$this->root}/seha.toml") : [];
        $kind = $manifest['ui']['kind'] ?? '';
        $kind = is_string($kind) ? $kind : '';
        if ($kind !== 'matcho') {
            throw new \RuntimeException(I18n::f('the contract declares pages: set [ui] kind = "matcho" in seha.toml (now %q)', $kind));
        }
        try {
            $set = Set::load("{$this->root}/app/views", $this->contract->models);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(I18n::f('app/views: %w', $e));
        }
        $errs = [];
        ksort($uses, SORT_STRING);
        foreach ($uses as $view => $u) {
            $view = (string) $view;
            if (!$set->has($view)) {
                $errs[] = I18n::f('view %q: app/views/%s.matcho is missing', $view, $view);
                continue;
            }
            try {
                $set->check($view, $u);
            } catch (\RuntimeException $e) {
                $errs[] = $e->getMessage();
            }
        }
        $errOut = Schema::make(['object'], ['status' => Schema::make(['integer']), 'message' => Schema::make(['string'])]);
        foreach ([400, 401, 403, 404, 405, 413, 415, 429, 500, 503] as $code) {
            if ($set->has("errors/$code")) {
                try {
                    $set->check("errors/$code", [['output' => $errOut]]);
                } catch (\RuntimeException $e) {
                    $errs[] = $e->getMessage();
                }
            }
        }
        if ($errs !== []) {
            throw new \RuntimeException(implode("\n", $errs));
        }
        $this->views = $set;
    }

    /** @return list<string> */
    private function checkPages(): array
    {
        if ($this->views === null) {
            return [];
        }
        foreach ($this->contract->routes as $r) {
            if ($r->isPage() && $r->method === 'POST' && strlen($this->pageKey) < 32) {
                return [I18n::f('route %s: page forms need a signing key (register the auth service)', $r->id)];
            }
            if ($r->isPage() && $r->access !== 'public' && $this->pages === null) {
                return [I18n::f('route %s: pages with access %q need page sessions (register the auth service)', $r->id, $r->access)];
            }
        }
        return [];
    }

    private function isPageRequest(HttpRequest $req): bool
    {
        return $this->views !== null && !Contract::isApiPath($req->path());
    }

    private static function b64(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    private function pageMac(string $nonce, string $pre): string
    {
        return hash_hmac('sha256', $nonce . hash('sha256', $pre, true), $this->pageKey, true);
    }

    /** A page form must come from the site itself. */
    private static function sameSite(HttpRequest $req): bool
    {
        $o = $req->header('origin');
        if ($o === '') {
            return false;
        }
        $u = parse_url($o);
        if (!is_array($u) || ($u['host'] ?? '') === '') {
            return false;
        }
        $host = $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        if (strcasecmp($host, $req->header('host')) !== 0) {
            return false;
        }
        $site = $req->header('sec-fetch-site');
        return $site === '' || $site === 'same-origin';
    }

    /** The token is bound to the session cookie when the visitor is signed in, otherwise to the pre-session cookie. */
    private function checkPageCsrf(HttpRequest $req, string $token, string $bind): bool
    {
        $pre = $bind !== '' ? $bind : $req->cookie(self::PRE_SESSION_COOKIE);
        if ($pre === null || $this->pageKey === '' || preg_match('/^[A-Za-z0-9_-]*$/D', $token) !== 1) {
            return false;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== 48) {
            return false;
        }
        return hash_equals($this->pageMac(substr($raw, 0, 16), $pre), substr($raw, 16));
    }

    /**
     * Writes a page; a page with a post form gets a pre-session cookie when it
     * has none, and the token bound to it.
     *
     * @param array<string, mixed> $data
     */
    private function renderPage(HttpRequest $req, HttpResponse $res, int $status, string $view, array $data,
        ?Principal $user = null, string $bind = ''): void
    {
        $data['user'] = $user === null ? null : ['id' => $user->subject, 'scopes' => array_values($user->scopes)];
        $token = '';
        if ($this->views->forms($view) && $this->pageKey !== '') {
            $pre = $bind !== '' ? $bind : $req->cookie(self::PRE_SESSION_COOKIE);
            if ($bind === '' && ($pre === null || strlen($pre) !== 43)) {
                $pre = self::b64(random_bytes(32));
                $res->add('Set-Cookie', self::PRE_SESSION_COOKIE . "=$pre; Path=/; HttpOnly; Secure; SameSite=Lax");
            }
            $nonce = random_bytes(16);
            $token = self::b64($nonce . $this->pageMac($nonce, $pre));
        }
        self::writeHtml($res, $status, $this->views->render($view, $data, $token));
    }

    private static function writeHtml(HttpResponse $res, int $status, string $body): void
    {
        $res->set('Content-Security-Policy', self::pageCsp());
        // no-referrer would make browsers send "Origin: null" on form posts.
        $res->set('Referrer-Policy', 'same-origin');
        $res->set('Content-Type', 'text/html; charset=utf-8');
        $res->set('Content-Length', (string) strlen($body));
        $res->status = $status;
        $res->body = $body;
    }

    /** Answers an error with app/views/errors/<code>.matcho when present, otherwise a plain built-in page. */
    public function failPage(HttpRequest $req, HttpResponse $res, string $trace, GatewayError $e): void
    {
        $kind = $e->kind;
        if (!isset(self::CATALOG[$kind])) {
            $this->log->error('unknown error kind', ['trace' => $trace, 'kind' => $kind]);
            $kind = 'system.fault';
        }
        [, $status, $default] = self::CATALOG[$kind];
        $msg = I18n::t($e->getMessage() === '' || $status >= 500 ? $default : $e->getMessage());
        if ($status >= 500) {
            $this->log->error('server error', ['trace' => $trace, 'cause' => $e->getPrevious()?->getMessage() ?? '']);
        }
        if ($e->retryAfter > 0) {
            $res->set('Retry-After', (string) max(1, $e->retryAfter));
        }
        $view = "errors/$status";
        if ($this->views !== null && $this->views->has($view)) {
            try {
                $this->renderPage($req, $res, $status, $view, ['status' => $status, 'message' => $msg]);
                return;
            } catch (\Throwable $rerr) {
                $this->log->error('error page failed', ['trace' => $trace, 'view' => $view, 'error' => $rerr->getMessage()]);
            }
        }
        $esc = strtr($msg, ['&' => '&amp;', "'" => '&#39;', '<' => '&lt;', '>' => '&gt;', '"' => '&#34;']);
        $body = "<!doctype html>\n<html lang=\"" . I18n::locale() . "\">\n<head><meta charset=\"utf-8\"><title>$status"
            . "</title></head>\n<body>\n<h1>$status</h1>\n<p>$esc</p>\n</body>\n</html>\n";
        self::writeHtml($res, $status, $body);
    }

    /** Explains a broken schema rule to the person filling a form. */
    private const RULE_MESSAGES = [
        'required' => 'This field is required.',
        'type' => 'This value has the wrong type.',
        'enum' => 'This value is not one of the allowed choices.',
        'minLength' => 'This value is too short.',
        'maxLength' => 'This value is too long.',
        'pattern' => 'This value has an invalid format.',
        'format' => 'This value has an invalid format.',
        'minimum' => 'This value is too small.',
        'maximum' => 'This value is too large.',
        'range' => 'This value is too large.',
        'minItems' => 'Too few values.',
        'maxItems' => 'Too many values.',
        'control_char' => 'This value contains forbidden characters.',
        'unknown_field' => 'This field is not expected.',
        'credentials' => 'Invalid email or password.',
    ];

    /** Runs a page route: session, quotas, query, form, handler, output, view. */
    private function servePage(HttpRequest $req, HttpResponse $res, Route $route, array $params, string $trace, string $ip): void
    {
        $this->allow($res, $trace, 'global', $ip, $this->config->get('rate', 'global'), true);
        try {
            [$user, $bind] = $this->pageSession($req);
        } catch (\Throwable $e) {
            throw new GatewayError('system.unavailable', '', [], 0, $e);
        }
        if ($route->access !== 'public') {
            if ($user === null) {
                throw new GatewayError('auth.missing');
            }
            $this->allow($res, $trace, 'authenticated', 'u:' . $user->subject, $this->config->get('rate', 'authenticated'), true);
            foreach ($route->scopes as $s) {
                if (!$user->hasScope($s)) {
                    throw new GatewayError('authz.scope_missing');
                }
            }
        }
        $rate = $this->routeRate($route);
        if ($rate !== null) {
            $key = $rate->scope === 'user' && $user !== null ? 'u:' . $user->subject : $ip;
            $this->allow($res, $trace, $route->id, $key, $rate, true);
        }
        $q = $req->query();
        if ($q === null) {
            throw new GatewayError('request.malformed');
        }
        [$query, $ferrs, $repeated] = Schema::coerceQuery($route->query, $q);
        if ($repeated) {
            throw new GatewayError('request.param_repeated');
        }
        if ($ferrs !== null) {
            throw new GatewayError('input.invalid', '', $ferrs);
        }
        $reshow = fn(array $vals, array $ferrs) => $this->renderPage($req, $res, 422, $route->view,
            ['form' => self::formData($route, $vals, $ferrs)], $user, $bind);
        $input = null;
        $vals = [];
        if ($route->method === 'POST') {
            [$input, $vals, $ferrs] = $this->readForm($req, $route, $bind);
            if ($ferrs !== null) {
                $reshow($vals, $ferrs);
                return;
            }
        } elseif ($req->body !== '' || $req->bodyTooLarge || (int) $req->header('content-length') > 0) {
            throw new GatewayError('request.malformed', 'This route accepts no body.');
        }
        $call = new Call($route, $trace, $params, $query, $input, $ip, $user, $req);
        if ($this->pages !== null) {
            $call->bindPage($this->pages, $bind);
        }
        try {
            $out = ($this->handlers[$route->handler])($call);
        } catch (GatewayError $e) {
            if ($route->method === 'POST' && $e->kind === 'input.invalid' && $e->fields !== []) {
                $reshow($vals, $e->fields);
                return;
            }
            throw $e;
        }
        $data = $this->checkOutput($route, $out, $trace);
        foreach ($call->cookies as $c) {
            $res->add('Set-Cookie', $c);
        }
        $m = $data instanceof \stdClass ? get_object_vars($data) : [];
        if ($route->method === 'POST') {
            $res->set('Location', self::redirectTo($route, $params, $m));
            $res->status = 303;
            $res->body = '';
            return;
        }
        $this->renderPage($req, $res, 200, $route->view, $m, $user, $bind);
    }

    /**
     * Reads and validates an urlencoded form. Field errors come back with the
     * submitted values, for the view to show them again.
     *
     * @return array{0: mixed, 1: array<string, list<string>>, 2: ?list<array{path: string, rule: string}>} input, values, field errors
     */
    private function readForm(HttpRequest $req, Route $route, string $bind): array
    {
        if (!self::sameSite($req)) {
            throw new GatewayError('csrf.invalid');
        }
        $mt = strtolower(trim(explode(';', $req->header('content-type'), 2)[0]));
        if ($mt !== 'application/x-www-form-urlencoded') {
            throw new GatewayError('request.media_type');
        }
        if ($req->bodyTooLarge || strlen($req->body) > (int) $this->config->get('server', 'body_limit')) {
            throw new GatewayError('request.too_large');
        }
        $vals = self::parseForm($req->body);
        if ($vals === null) {
            throw new GatewayError('request.malformed');
        }
        $tok = $vals['_csrf'] ?? [];
        if (count($tok) !== 1 || !$this->checkPageCsrf($req, $tok[0], $bind)) {
            throw new GatewayError('csrf.invalid');
        }
        unset($vals['_csrf']);
        $props = $route->input->properties();
        foreach ($props as $name => $p) {
            if (!isset($vals[$name]) && $p->has('boolean') && !$p->has('array')) {
                $vals[$name] = ['false'];
            }
        }
        [$input, $ferrs, $repeated] = Schema::coerceQuery($route->input, $vals);
        if ($repeated) {
            throw new GatewayError('request.param_repeated');
        }
        return [$input, $vals, $ferrs];
    }

    /**
     * form.values, form.errors and form.messages; secret fields are never shown again.
     *
     * @param array<string, list<string>> $vals
     * @param list<array{path: string, rule: string}> $ferrs
     * @return array<string, mixed>
     */
    private static function formData(Route $route, array $vals, array $ferrs): array
    {
        $props = $route->input->properties();
        $values = [];
        $errs = [];
        $msgs = [];
        foreach ($props as $name => $p) {
            if (($vals[$name] ?? []) !== [] && !$p->secret) {
                $values[$name] = $vals[$name][0];
            }
        }
        foreach ($ferrs as $f) {
            $name = explode('/', ltrim($f['path'], '/'), 2)[0];
            $name = str_replace(['~1', '~0'], ['/', '~'], $name);
            if (isset($errs[$name]) || !isset($props[$name])) {
                continue;
            }
            $errs[$name] = $f['rule'];
            $msgs[$name] = I18n::t(self::RULE_MESSAGES[$f['rule']] ?? 'This value is invalid.');
        }
        return ['values' => $values, 'errors' => $errs, 'messages' => $msgs];
    }

    /** @return array<string, list<string>>|null null when the body is malformed */
    private static function parseForm(string $body): ?array
    {
        $out = [];
        foreach (explode('&', $body) as $pair) {
            if (str_contains($pair, ';') || preg_match('/%(?![0-9A-Fa-f]{2})/', $pair) === 1) {
                return null;
            }
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out[urldecode($k)][] = urldecode($v);
        }
        return $out;
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed> $out
     */
    private static function redirectTo(Route $route, array $params, array $out): string
    {
        $loc = $route->redirect;
        foreach (Contract::redirectNames($route->redirect) as $name) {
            $v = $params[$name] ?? null;
            if ($v === null) {
                $x = $out[$name] ?? null;
                if (is_string($x)) {
                    $v = $x;
                } elseif (is_int($x)) {
                    $v = (string) $x;
                } else {
                    throw GatewayError::wrap(new \RuntimeException("redirect: no value for {{$name}}"));
                }
            }
            if ($v === '') {
                throw GatewayError::wrap(new \RuntimeException("redirect: empty value for {{$name}}"));
            }
            $esc = str_replace(['%24', '%26', '%2B', '%3A', '%3D', '%40'], ['$', '&', '+', ':', '=', '@'], rawurlencode($v));
            $at = strpos($loc, '{' . $name . '}');
            $loc = substr_replace($loc, $esc, (int) $at, strlen($name) + 2);
        }
        return $loc;
    }

    private const ASSET_TYPES = [
        'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2', 'txt' => 'text/plain; charset=utf-8',
    ];

    /** Serves public/ under /assets/: no hidden file, no link, no listing, closed list of types. */
    private function serveAsset(HttpRequest $req, HttpResponse $res, string $trace): void
    {
        if ($req->method !== 'GET' && $req->method !== 'HEAD') {
            $res->set('Allow', 'GET, HEAD');
            $this->failPage($req, $res, $trace, new GatewayError('request.method_denied'));
            return;
        }
        $notFound = fn() => $this->failPage($req, $res, $trace, new GatewayError('resource.not_found'));
        $raw = substr($req->path(), 8);
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $raw) === 1) {
            $notFound();
            return;
        }
        $rel = rawurldecode($raw);
        $base = basename($rel);
        $dot = strrpos($base, '.');
        $ctype = $dot === false ? null : (self::ASSET_TYPES[strtolower(substr($base, $dot + 1))] ?? null);
        if ($ctype === null || $rel === '' || strpbrk($rel, "\\\x00") !== false) {
            $notFound();
            return;
        }
        $segs = explode('/', $rel);
        foreach ($segs as $seg) {
            if ($seg === '' || $seg[0] === '.') {
                $notFound();
                return;
            }
        }
        $pub = "{$this->root}/public";
        if (is_link($pub)) {
            $notFound();
            return;
        }
        $path = $pub;
        foreach ($segs as $seg) {
            $path .= "/$seg";
            clearstatcache(true, $path);
            if (is_link($path) || !file_exists($path)) {
                $notFound();
                return;
            }
        }
        $body = is_file($path) ? @file_get_contents($path) : false;
        if ($body === false) {
            $notFound();
            return;
        }
        $res->set('Content-Type', $ctype);
        $res->set('Cache-Control', 'public, max-age=3600');
        if ($ctype === 'image/svg+xml') {
            $res->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");
        }
        $res->set('Last-Modified', gmdate('D, d M Y H:i:s', (int) filemtime($path)) . ' GMT');
        $res->set('Content-Length', (string) strlen($body));
        $res->status = 200;
        $res->body = $req->method === 'HEAD' ? '' : $body;
    }
}
