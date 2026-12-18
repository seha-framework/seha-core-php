<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Data\Db;
use Seha\Log\Logger;
use Seha\Schema\Schema;
use Seha\Unit\Request;
use Seha\Unit\StrictJson;
use Seha\Unit\UnitError;

/**
 * The HTTP gateway: contract routing, security headers, CORS, rate limits,
 * authentication, scopes, CSRF, strict input and output validation, envelope.
 * Same behaviour as the Go gateway; a route without a handler refuses the start.
 */
final class Gateway
{
    use Pages;

    /** Binds the CSRF token of page forms; it carries no right. */
    public const PRE_SESSION_COOKIE = '__Host-seha_pre';
    /** Carries a signed-in page session. */
    public const PAGE_COOKIE = '__Host-seha_page';
    public const CATALOG = [
        'request.malformed' => ['SEHA-REQ-0001', 400, 'Malformed request.'],
        'request.param_repeated' => ['SEHA-REQ-0002', 400, 'Repeated query parameter.'],
        'request.method_denied' => ['SEHA-REQ-0003', 405, 'Method not allowed on this resource.'],
        'request.too_large' => ['SEHA-REQ-0004', 413, 'Request body too large.'],
        'request.media_type' => ['SEHA-REQ-0005', 415, 'Unsupported content type.'],
        'auth.missing' => ['SEHA-AUTH-0001', 401, 'Authentication required.'],
        'auth.invalid' => ['SEHA-AUTH-0002', 401, 'Invalid authentication.'],
        'auth.expired' => ['SEHA-AUTH-0003', 401, 'Authentication expired.'],
        'auth.revoked' => ['SEHA-AUTH-0004', 401, 'Authentication revoked.'],
        'authz.scope_missing' => ['SEHA-AUTHZ-0001', 403, 'Insufficient rights.'],
        'csrf.invalid' => ['SEHA-CSRF-0001', 403, 'Invalid CSRF token.'],
        'cors.origin_denied' => ['SEHA-CORS-0001', 403, 'Origin not allowed.'],
        'resource.not_found' => ['SEHA-RES-0001', 404, 'Resource not found.'],
        'resource.conflict' => ['SEHA-RES-0002', 409, 'Conflict with the state of the resource.'],
        'idempotency.mismatch' => ['SEHA-IDEM-0001', 409, 'Idempotency key already used for another request.'],
        'input.invalid' => ['SEHA-VAL-0001', 422, 'The request contains invalid fields.'],
        'rate.exceeded' => ['SEHA-RATE-0001', 429, 'Request rate limit exceeded.'],
        'system.fault' => ['SEHA-SYS-0001', 500, 'Internal error.'],
        'system.unavailable' => ['SEHA-SYS-0002', 503, 'Service temporarily unavailable.'],
    ];
    private const CORS_HEADERS = ['authorization', 'content-type', 'idempotency-key', 'seha-csrf'];
    private const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** @var array<string, callable(Call): mixed> */
    private array $handlers = [];
    /** @var list<string> */
    private array $regErrors = [];
    private ?Authenticator $auth = null;
    /** @var \Closure(): float */
    private \Closure $clock;

    public function __construct(
        public readonly string $root,
        public readonly Config $config,
        public readonly Contract $contract,
        public readonly State $state,
        public readonly Logger $log,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** Loads the configuration and the contract of the project at $root; fails closed. */
    public static function boot(string $root, ?string $env = null, ?\Closure $clock = null, ?string $statePath = null): self
    {
        $root = rtrim($root, '/');
        $env ??= (string) getenv('SEHA_ENV');
        \Seha\I18n::setLocale(\Seha\I18n::project($root));
        $cfg = Config::load($root, $env);
        $contract = Contract::load($root);
        $state = new State($statePath ?? ($env === 'test' ? ':memory:' : "$root/var/run/gateway.sqlite"));
        $log = new Logger((string) $cfg->get('log', 'level', 'info'));
        $gw = new self($root, $cfg, $contract, $state, $log, $clock);
        $gw->setupPages();
        return $gw;
    }

    public function now(): float
    {
        return ($this->clock)();
    }

    /** Opens the project database from database.url or the variable named by database.url_env. */
    public function openDb(): Db
    {
        [$driver, $url, $timeout] = $this->dbSettings();
        return Db::connect($driver, $url, $timeout);
    }

    /** @return array{0: string, 1: string, 2: int} driver, URL (SQLite paths made absolute) and timeout in ms */
    public function dbSettings(): array
    {
        $url = (string) $this->config->get('database', 'url', '');
        $envName = (string) $this->config->get('database', 'url_env', '');
        if ($envName !== '' && ($v = getenv($envName)) !== false && $v !== '') {
            $url = $v;
        }
        if ($url === '') {
            throw new \RuntimeException(\Seha\I18n::f("database: set %s or database.url", $envName));
        }
        $driver = (string) $this->config->get('database', 'driver', '');
        if ($driver === 'sqlite' && !str_starts_with($url, 'sqlite::memory:')) {
            $path = substr($url, 7);
            if (!str_starts_with($path, '/')) {
                $path = $this->root . '/' . $path;
                $url = 'sqlite:' . $path;
            }
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0o700, true) && !is_dir(dirname($path))) {
                throw new \RuntimeException('database: cannot create ' . dirname($path));
            }
        }
        $timeout = (int) round(1000 * (float) $this->config->get('database', 'statement_timeout', 5.0));
        return [$driver, $url, max(1, $timeout)];
    }

    public function useAuthenticator(Authenticator $a): void
    {
        $this->auth = $a;
    }

    /** @param callable(Call): mixed $h */
    public function handle(string $id, callable $h): void
    {
        $known = false;
        foreach ($this->contract->routes as $r) {
            if ($r->handler === $id) {
                $known = true;
                break;
            }
        }
        if (!$known) {
            $this->regErrors[] = "handler $id: no route declares it";
            return;
        }
        if (isset($this->handlers[$id])) {
            $this->regErrors[] = "handler $id: registered twice";
            return;
        }
        $this->handlers[$id] = $h;
    }

    /**
     * Registers every handler file of $dir. Each file returns
     * ['op' => string, 'handle' => callable(Request): mixed, 'input' => ?string],
     * the same form as a unit handler: the code moves between gateway and unit unchanged.
     */
    public function loadHandlers(string $dir): void
    {
        $files = glob(rtrim($dir, '/') . '/*.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $h = (static fn(string $f): mixed => require $f)($file);
            $name = basename($file);
            if (!is_array($h) || !is_string($h['op'] ?? null) || !is_callable($h['handle'] ?? null)) {
                $this->regErrors[] = "$name: must return ['op' => string, 'handle' => callable]";
                continue;
            }
            $route = null;
            foreach ($this->contract->routes as $r) {
                if ($r->handler === $h['op']) {
                    $route = $r;
                }
            }
            if ($route !== null && ($h['input'] ?? null) !== $route->inputFile) {
                $this->regErrors[] = "$name: input must be " . var_export($route->inputFile, true) . ' as in the contract';
                continue;
            }
            $fn = $h['handle'];
            $this->handle($h['op'], static fn(Call $c): mixed => $fn($c->request()));
        }
    }

    /** Records a registration error; check() then refuses to start. */
    public function refuse(string $message): void
    {
        $this->regErrors[] = $message;
    }

    /** Fails unless every route of the contract has exactly one handler. */
    public function check(): void
    {
        $errs = $this->regErrors;
        [$declared, $me] = Controllers::units($this->root);
        foreach ($this->contract->routes as $r) {
            $owner = $this->routeOwner($r, $me);
            if ($owner !== $me) {
                if (!in_array($owner, $declared, true)) {
                    $errs[] = \Seha\I18n::f('route %s: unit %q is not declared in seha.toml', $r->id, $owner);
                    continue;
                }
                $this->handlers[$r->handler] = $this->delegate($r, $owner);
                continue;
            }
            if (!isset($this->handlers[$r->handler])) {
                $errs[] = "route {$r->id}: no handler {$r->handler}";
            }
        }
        array_push($errs, ...$this->checkPages());
        if ($errs !== []) {
            throw new \RuntimeException("start refused:\n  " . implode("\n  ", $errs));
        }
    }

    private function routeOwner(Route $r, string $me): string
    {
        return $r->unit === '' || $r->unit === 'gateway' ? $me : $r->unit;
    }

    /** @return array<string, string> route id => owning unit */
    public function routeOwners(): array
    {
        $me = Controllers::units($this->root)[1];
        $out = [];
        foreach ($this->contract->routes as $r) {
            $out[$r->id] = $this->routeOwner($r, $me);
        }
        return $out;
    }

    /**
     * Forwards a fully checked call to the owning unit: the gateway has
     * authenticated, authorized and validated the input; the output is
     * validated again by the pipeline.
     */
    private function delegate(Route $r, string $owner): \Closure
    {
        $client = null;
        $timeout = max((float) $this->config->get('server', 'write_timeout', 10.0) - 1.0, 1.0);
        return function (Call $c) use ($r, $owner, &$client, $timeout): mixed {
            $client ??= new \Seha\Unit\Client("{$this->root}/var/run/$owner.sock", \Seha\Unit\Server::tokenFromEnv());
            $p = $c->principal === null ? null : ['sub' => $c->principal->subject, 'scopes' => array_values($c->principal->scopes),
                'exp' => gmdate('Y-m-d\\TH:i:s\\Z', (int) $c->principal->expiresAt)];
            $res = $client->request($r->id, $c->trace, $p, $c->params, $c->query, $c->input, $timeout);
            if (is_array($res['page'] ?? null)) {
                $c->list = $res['page'];
            }
            return $res['data'] ?? null;
        };
    }

    public function serve(HttpRequest $req): HttpResponse
    {
        $res = new HttpResponse();
        $start = $this->now();
        $trace = self::trace($start);
        $this->securityHeaders($res);
        $res->set('Seha-Trace', $trace);
        $ip = $this->clientIp($req);
        $routeId = '-';
        $page = $this->isPageRequest($req);
        try {
            $routeId = $this->pipeline($req, $res, $trace, $ip, $page, $routeId);
        } catch (GatewayError | UnitError $e) {
            $page ? $this->failPage($req, $res, $trace, GatewayError::wrap($e)) : $this->fail($res, $trace, GatewayError::wrap($e));
        } catch (\Throwable $e) {
            $this->log->error('unhandled failure', ['trace' => $trace, 'route' => $routeId, 'error' => $e::class . ': ' . $e->getMessage()]);
            $page ? $this->failPage($req, $res, $trace, GatewayError::wrap($e)) : $this->fail($res, $trace, GatewayError::wrap($e));
        }
        $this->log->info('request', ['trace' => $trace, 'method' => $req->method, 'route' => $routeId,
            'status' => $res->status, 'duration_ms' => (int) round(($this->now() - $start) * 1000), 'ip' => $ip]);
        return $res;
    }

    private function pipeline(HttpRequest $req, HttpResponse $res, string $trace, string $ip, bool $page, string &$routeId): string
    {
        if ($this->serveWelcome($req, $res)) {
            return 'local.welcome';
        }
        if ($page && str_starts_with($req->path(), '/assets/')) {
            $routeId = 'assets';
            $this->serveAsset($req, $res, $trace);
            return $routeId;
        }
        [$route, $params, $allowed] = $this->contract->match($req->method, $req->path());
        if ($page && ($route === null || $route->isPage())) {
            if ($route === null) {
                if ($allowed !== []) {
                    $res->set('Allow', implode(', ', $allowed));
                    $this->failPage($req, $res, $trace, new GatewayError('request.method_denied'));
                } else {
                    $this->failPage($req, $res, $trace, new GatewayError('resource.not_found'));
                }
                return '-';
            }
            $routeId = $route->id;
            $this->servePage($req, $res, $route, $params, $trace, $ip);
            return $routeId;
        }
        $origin = $req->header('origin');
        if ($req->method === 'OPTIONS' && $origin !== '' && $req->header('access-control-request-method') !== '') {
            $this->preflight($req, $res, $trace, $origin);
            return '-';
        }
        if ($route === null) {
            if ($allowed !== []) {
                $res->set('Allow', implode(', ', $allowed));
                $this->fail($res, $trace, new GatewayError('request.method_denied'));
            } else {
                $this->fail($res, $trace, new GatewayError('resource.not_found'));
            }
            return '-';
        }
        if ($origin !== '') {
            $res->add('Vary', 'Origin');
            if (!isset($this->config->origins[$origin]) && !$this->localSameOrigin($req, $origin)) {
                $this->fail($res, $trace, new GatewayError('cors.origin_denied'));
                return $route->id;
            }
            $res->set('Access-Control-Allow-Origin', $origin);
            $res->set('Access-Control-Allow-Credentials', 'true');
            $res->set('Access-Control-Expose-Headers', 'Seha-Trace, RateLimit, RateLimit-Policy, Retry-After');
        }
        if (!$this->allow($res, $trace, 'global', $ip, $this->config->get('rate', 'global'))) {
            return $route->id;
        }
        $rate = $this->routeRate($route);
        if ($rate !== null && $rate->scope !== 'user' && !$this->allow($res, $trace, $route->id, $ip, $rate)) {
            return $route->id;
        }
        $principal = null;
        if ($route->access !== 'public') {
            $principal = $this->authenticate($req);
            $auth = $this->config->get('rate', 'authenticated');
            if ($auth !== null && !$this->allow($res, $trace, 'authenticated', 'u:' . $principal->subject, $auth)) {
                return $route->id;
            }
            foreach ($route->scopes as $s) {
                if (!$principal->hasScope($s)) {
                    throw new GatewayError('authz.scope_missing');
                }
            }
        }
        if ($this->auth !== null && $req->method !== 'GET') {
            $this->auth->checkCsrf($req, $route->id);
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
        if ($rate !== null && $rate->scope === 'user'
            && !$this->allow($res, $trace, $route->id, $principal !== null ? 'u:' . $principal->subject : $ip, $rate)) {
            return $route->id;
        }
        $input = $this->readBody($req, $route);
        $call = new Call($route, $trace, $params, $query, $input, $ip, $principal, $req);
        $out = ($this->handlers[$route->handler])($call);
        $data = $this->checkOutput($route, $out, $trace);
        $meta = ['trace' => $trace];
        if ($call->list !== null) {
            $bad = self::badPage($call->list);
            if ($bad !== null) {
                $this->log->error('invalid page', ['trace' => $trace, 'route' => $route->id, 'error' => $bad]);
                throw GatewayError::wrap(new \RuntimeException('invalid page: ' . $bad));
            }
            $meta['page'] = $call->list;
        }
        foreach ($call->cookies as $c) {
            $res->add('Set-Cookie', $c);
        }
        $res->json($route->status, ['ok' => true, 'data' => $data, 'meta' => $meta]);
        return $route->id;
    }

    private function routeRate(Route $r): ?Rate
    {
        if ($r->rate !== null) {
            return $r->rate;
        }
        return str_starts_with($r->id, 'auth.') ? $this->config->get('rate', 'auth') : null;
    }

    private function allow(HttpResponse $res, string $trace, string $name, string $key, ?Rate $rate, bool $throw = false): bool
    {
        if ($rate === null) {
            return true;
        }
        $d = $this->state->hit("$name|$key", $rate, $this->now());
        $res->set('RateLimit-Policy', sprintf('"%s";q=%d;w=%d', $name, $rate->count, $rate->period));
        $res->set('RateLimit', sprintf('"%s";r=%d;t=%d', $name, $d['remaining'], $d['reset']));
        if ($d['allowed']) {
            return true;
        }
        if ($throw) {
            throw new GatewayError('rate.exceeded', '', [], max(1, $d['retry']));
        }
        $res->set('Retry-After', (string) max(1, $d['retry']));
        $this->fail($res, $trace, new GatewayError('rate.exceeded'));
        return false;
    }

    private function authenticate(HttpRequest $req): Principal
    {
        if ($this->auth === null) {
            throw new GatewayError($req->header('authorization') === '' && !$req->hasCookies() ? 'auth.missing' : 'auth.invalid');
        }
        return $this->auth->authenticate($req);
    }

    private function readBody(HttpRequest $req, Route $route): mixed
    {
        if ($route->input === null) {
            if ($req->body !== '' || $req->bodyTooLarge || (int) $req->header('content-length') > 0) {
                throw new GatewayError('request.malformed', 'This route accepts no body.');
            }
            return null;
        }
        if (!self::jsonMediaType($req->header('content-type'))) {
            throw new GatewayError('request.media_type');
        }
        if ($req->bodyTooLarge || strlen($req->body) > (int) $this->config->get('server', 'body_limit')) {
            throw new GatewayError('request.too_large');
        }
        [$ok, $v] = StrictJson::decodeObjects($req->body, (int) $this->config->get('server', 'json_max_depth'));
        if (!$ok) {
            throw new GatewayError('request.malformed');
        }
        [$out, $ferrs] = $route->input->validate($v);
        if ($ferrs !== null) {
            throw new GatewayError('input.invalid', '', $ferrs);
        }
        return $out;
    }

    public static function jsonMediaType(string $v): bool
    {
        $parts = array_map('trim', explode(';', $v));
        if (strtolower(array_shift($parts)) !== 'application/json') {
            return false;
        }
        foreach ($parts as $p) {
            [$k, $val] = array_pad(explode('=', $p, 2), 2, '');
            if (strtolower(trim($k)) !== 'charset' || strtolower(trim($val, " \"")) !== 'utf-8') {
                return false;
            }
        }
        return true;
    }

    private function checkOutput(Route $route, mixed $data, string $trace): mixed
    {
        if ($data === []) {
            $data = new \stdClass();
        }
        try {
            $raw = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw GatewayError::wrap($e);
        }
        [$ok, $v] = StrictJson::decodeObjects($raw, 64);
        [$out, $ferrs] = $ok ? $route->output->validate($v) : [null, [['path' => '', 'rule' => 'json']]];
        if ($ferrs !== null) {
            $msg = implode(', ', array_map(static fn($f) => $f['path'] . ':' . $f['rule'], $ferrs));
            $this->log->error('output contract violated', ['trace' => $trace, 'route' => $route->id, 'error' => $msg]);
            throw GatewayError::wrap(new \RuntimeException("output contract violated: $msg"));
        }
        return $out;
    }

    /**
     * Checks a page set by a handler before it leaves the server.
     *
     * @param array<string, mixed> $p
     */
    public static function badPage(array $p): ?string
    {
        $limit = $p['limit'] ?? null;
        if (!is_int($limit) || $limit < 1 || $limit > 100) {
            return 'limit out of range 1..100';
        }
        $next = $p['next'] ?? '';
        if (!is_string($next) || strlen($next) > 512 || preg_match('/^[A-Za-z0-9_.-]*$/D', $next) !== 1) {
            return 'cursor outside base64url and "."';
        }
        return null;
    }

    private function preflight(HttpRequest $req, HttpResponse $res, string $trace, string $origin): void
    {
        $res->add('Vary', 'Origin');
        $res->add('Vary', 'Access-Control-Request-Method');
        $res->add('Vary', 'Access-Control-Request-Headers');
        if (!isset($this->config->origins[$origin])) {
            $this->fail($res, $trace, new GatewayError('cors.origin_denied'));
            return;
        }
        $want = $req->header('access-control-request-method');
        [$route, , $allowed] = $this->contract->match($want, $req->path());
        if ($route === null) {
            $this->fail($res, $trace, new GatewayError($allowed === [] ? 'resource.not_found' : 'request.method_denied'));
            return;
        }
        foreach (explode(',', $req->header('access-control-request-headers')) as $h) {
            $h = strtolower(trim($h));
            if ($h !== '' && !in_array($h, self::CORS_HEADERS, true)) {
                $this->fail($res, $trace, new GatewayError('cors.origin_denied', sprintf(\Seha\I18n::t('Header not allowed: %s'), $h)));
                return;
            }
        }
        $res->set('Access-Control-Allow-Origin', $origin);
        $res->set('Access-Control-Allow-Credentials', 'true');
        $res->set('Access-Control-Allow-Methods', $want);
        $res->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, Idempotency-Key, Seha-CSRF');
        $res->set('Access-Control-Max-Age', '600');
        $res->status = 204;
    }

    /** Answers GET / in the local environment, to a loopback peer, when no page claims "/". */
    private function serveWelcome(HttpRequest $req, HttpResponse $res): bool
    {
        if ($this->config->env !== 'local' || $req->path() !== '/' || !in_array($req->method, ['GET', 'HEAD'], true)
            || !self::isLoopback($req->remoteAddr) || $this->contract->match('GET', '/')[0] !== null) {
            return false;
        }
        $routes = [];
        $ids = [];
        foreach ($this->contract->routes as $r) {
            $routes[] = ['method' => $r->method, 'path' => $r->path, 'access' => $r->access, 'id' => $r->id];
            $ids[$r->id] = true;
        }
        $manifest = is_file("{$this->root}/seha.toml") ? Toml::file("{$this->root}/seha.toml") : [];
        $page = Welcome::page($req->header('accept-language'), (string) ($manifest['project']['name'] ?? basename($this->root)),
            $req->header('host'), 'PHP', 'php', (int) $this->config->get('password', 'min_length', 12),
            isset($ids['auth.login']), isset($ids['auth.register']), $routes);
        $res->status = 200;
        $res->set('Content-Security-Policy', Welcome::csp());
        $res->set('Content-Type', 'text/html; charset=utf-8');
        $res->body = $req->method === 'GET' ? $page : '';
        return true;
    }

    private function localSameOrigin(HttpRequest $req, string $origin): bool
    {
        if ($this->config->env !== 'local' || !self::isLoopback($req->remoteAddr) || $origin !== 'http://' . $req->header('host')) {
            return false;
        }
        $host = preg_replace('/:[0-9]+$/', '', $req->header('host'));
        return $host === 'localhost' || self::isLoopback(trim((string) $host, '[]'));
    }

    private static function isLoopback(string $ip): bool
    {
        $p = @inet_pton($ip);
        if ($p === false) {
            return false;
        }
        if (strlen($p) === 16 && str_starts_with($p, str_repeat("\0", 10) . "\xff\xff")) {
            $p = substr($p, 12);
        }
        return strlen($p) === 4 ? $p[0] === "\x7f" : $p === str_repeat("\0", 15) . "\x01";
    }

    public function fail(HttpResponse $res, string $trace, GatewayError $e): void
    {
        $kind = $e->kind;
        if (!isset(self::CATALOG[$kind])) {
            $this->log->error('unknown error kind', ['trace' => $trace, 'kind' => $kind]);
            $kind = 'system.fault';
        }
        [$code, $status, $default] = self::CATALOG[$kind];
        $msg = $e->getMessage() === '' || $status >= 500 ? $default : $e->getMessage();
        $body = ['code' => $code, 'kind' => $kind, 'message' => \Seha\I18n::t($msg)];
        if ($e->fields !== []) {
            $body['fields'] = $e->fields;
        }
        if ($e->retryAfter > 0) {
            $res->set('Retry-After', (string) max(1, $e->retryAfter));
        }
        if ($status >= 500) {
            $cause = $e->getPrevious();
            $this->log->error('server error', ['trace' => $trace, 'cause' => $cause?->getMessage() ?? '']);
            if ($this->config->env === 'local' && $this->config->get('server', 'debug', false) && $cause !== null) {
                $body['debug'] = $cause->getMessage();
            }
        }
        $res->json($status, ['ok' => false, 'error' => $body, 'meta' => ['trace' => $trace]]);
    }

    private function securityHeaders(HttpResponse $res): void
    {
        self::baseHeaders($res);
        if ($this->config->get('security', 'hsts', false)) {
            $res->set('Strict-Transport-Security', 'max-age=63072000; includeSubDomains'
                . ($this->config->get('security', 'hsts_preload', false) ? '; preload' : ''));
        }
    }

    /** Headers that do not depend on the configuration, also sent when the gateway cannot start. */
    public static function baseHeaders(HttpResponse $res): void
    {
        $res->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        $res->set('X-Frame-Options', 'DENY');
        $res->set('X-Content-Type-Options', 'nosniff');
        $res->set('Referrer-Policy', 'no-referrer');
        $res->set('Permissions-Policy', 'accelerometer=(), camera=(), geolocation=(), microphone=(), payment=(), usb=()');
        $res->set('Cross-Origin-Opener-Policy', 'same-origin');
        $res->set('Cross-Origin-Resource-Policy', 'same-origin');
        $res->set('Cache-Control', 'no-store');
    }

    /** Client address: the peer, or the first untrusted hop of X-Forwarded-For when the peer is a trusted proxy. */
    private function clientIp(HttpRequest $req): string
    {
        $peer = self::unmap($req->remoteAddr);
        if (!$this->trusted($peer)) {
            return $peer;
        }
        $hops = explode(',', implode(',', $req->headerValues('x-forwarded-for')));
        $last = $peer;
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $a = trim($hops[$i]);
            if (@inet_pton($a) === false) {
                return $last;
            }
            $a = self::unmap($a);
            if (!$this->trusted($a)) {
                return $a;
            }
            $last = $a;
        }
        return $last;
    }

    private static function unmap(string $ip): string
    {
        $p = @inet_pton($ip);
        if ($p === false) {
            return $ip;
        }
        if (strlen($p) === 16 && str_starts_with($p, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($p, 12));
        }
        return (string) inet_ntop($p);
    }

    private function trusted(string $ip): bool
    {
        $p = @inet_pton($ip);
        if ($p === false) {
            return false;
        }
        foreach ($this->config->proxies as [$net, $bits]) {
            if (strlen($net) !== strlen($p)) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            if (substr($net, 0, $bytes) !== substr($p, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ((ord($net[$bytes]) & $mask) === (ord($p[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    /** 128-bit trace: 48-bit milliseconds then random, as 26 Crockford base32 characters. */
    public static function trace(float $now): string
    {
        $ms = (int) floor($now * 1000);
        $b = '';
        for ($i = 5; $i >= 0; $i--) {
            $b .= chr(($ms >> (8 * $i)) & 0xff);
        }
        $b .= random_bytes(10);
        $bits = '';
        foreach (str_split($b) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $bits = '00' . $bits;
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::CROCKFORD[bindec($chunk)];
        }
        return $out;
    }
}
