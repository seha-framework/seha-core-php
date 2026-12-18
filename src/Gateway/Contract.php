<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Model\ModelError;
use Seha\Model\Models;
use Seha\Schema\Schema;

/** The set of routes; refuses any route that breaks the contract rules. */
final class Contract
{
    public const PARAM_FORMATS = [
        'uuid' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',
        'int' => '/^(0|[1-9][0-9]{0,15})$/D',
        'slug' => '/^[a-z0-9][a-z0-9-]{0,127}$/D',
    ];
    private const ID = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D';
    private const SCOPE = '/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/D';
    private const LITERAL = '/^[a-z0-9][a-z0-9._-]*$/D';
    private const PARAM = '/^\{([a-z][a-z0-9_]*)\}$/D';
    private const KEYS = ['id', 'method', 'path', 'access', 'public_reason', 'scopes', 'params', 'query', 'input',
        'output', 'status', 'rate', 'idempotent', 'handler', 'unit', 'view', 'redirect'];
    private const VERSION = '/^v[0-9]+$/D';
    private const VIEW = '/^[a-z0-9_-]+(\/[a-z0-9_-]+)*$/D';
    private const PLACEHOLDER = '/\{([a-z][a-z0-9_]*)\}/';
    private const REDIRECT = '#^/[A-Za-z0-9._~/-]*$#D';

    /** @var array<string, Route> */
    public array $routes = [];

    public Models $models;

    /** @var array<string, string> public_reason by route id */
    public array $publicReasons = [];
    /** @var list<array{name: string, model: string, page: bool, actions: list<string>}> the [[resource]] tables */
    public array $resources = [];

    public static function load(string $root): self
    {
        $dir = "$root/contract";
        $doc = Toml::file("$dir/routes.toml");
        foreach (array_keys($doc) as $k) {
            if ($k !== 'route' && $k !== 'resource') {
                throw new \RuntimeException("contract: unknown key $k");
            }
        }
        $c = new self();
        try {
            $c->models = Models::load($root);
        } catch (ModelError $e) {
            throw new \RuntimeException($e->getMessage());
        }
        $errs = [];
        $shapes = [];
        $routes = $doc['route'] ?? [];
        foreach ($doc['resource'] ?? [] as $n => $rs) {
            $label = is_string($rs['name'] ?? null) && $rs['name'] !== '' ? $rs['name'] : '#' . ($n + 1);
            try {
                $routes = array_merge($routes, self::expand($rs, $c->models));
                $with = array_values($rs['with'] ?? []);
                $seams = array_values($rs['seam'] ?? []);
                sort($with, SORT_STRING);
                sort($seams, SORT_STRING);
                $c->resources[] = ['name' => $rs['name'], 'model' => $rs['model'], 'page' => !self::isApiPath($rs['path']),
                    'actions' => array_values(array_filter(self::ACTIONS, static fn($a) => in_array($a, $rs['actions'], true))),
                    'with' => $with, 'seams' => $seams];
            } catch (\RuntimeException $e) {
                $errs[] = \Seha\I18n::f('resource %s: %w', $label, $e->getMessage());
            }
        }
        foreach ($routes as $n => $rr) {
            $label = is_string($rr['id'] ?? null) ? $rr['id'] : '#' . ($n + 1);
            try {
                $r = self::build($rr, $dir, $c->models);
            } catch (\RuntimeException $e) {
                $errs[] = sprintf(\Seha\I18n::t('route %s: %s'), $label, \Seha\I18n::t($e->getMessage()));
                continue;
            }
            if (isset($c->routes[$r->id])) {
                $errs[] = sprintf(\Seha\I18n::t('route %s: duplicate id'), $r->id);
                continue;
            }
            $shape = $r->method . ' ' . implode('/', array_map(static fn($s) => $s[1] !== '' ? '{}' : $s[0], $r->segs));
            if (isset($shapes[$shape])) {
                $errs[] = sprintf(\Seha\I18n::t('route %s: same method and path as %s'), $r->id, $shapes[$shape]);
                continue;
            }
            $shapes[$shape] = $r->id;
            $c->routes[$r->id] = $r;
            $c->publicReasons[$r->id] = trim((string) ($rr['public_reason'] ?? ''));
        }
        if ($errs !== []) {
            throw new \RuntimeException(\Seha\I18n::t("contract:\n  ") . implode("\n  ", $errs));
        }
        ksort($c->routes, SORT_STRING);
        return $c;
    }

    /** @param array<string, mixed> $rr */
    private static function build(array $rr, string $dir, Models $models): Route
    {
        foreach (array_keys($rr) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                throw new \RuntimeException("unknown key $k");
            }
        }
        $str = static function (string $k) use ($rr): string {
            $v = $rr[$k] ?? '';
            if (!is_string($v)) {
                throw new \RuntimeException("$k: string expected");
            }
            return $v;
        };
        $id = $str('id');
        $method = $str('method');
        $access = $str('access');
        $scopes = $rr['scopes'] ?? [];
        $params = $rr['params'] ?? [];
        if (!is_array($scopes) || !array_is_list($scopes) || array_filter($scopes, 'is_string') !== $scopes) {
            throw new \RuntimeException('scopes: list of strings expected');
        }
        if (!is_array($params) || ($params !== [] && array_is_list($params)) || array_filter($params, 'is_string') !== $params) {
            throw new \RuntimeException('params: table of strings expected');
        }
        if (preg_match(self::ID, $id) !== 1) {
            throw new \RuntimeException('invalid id (resource.action)');
        }
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new \RuntimeException("method \"$method\" is not accepted");
        }
        switch ($access) {
            case '':
                throw new \RuntimeException('`access` is required, there is no default');
            case 'public':
                if (strlen(trim($str('public_reason'))) < 10) {
                    throw new \RuntimeException('public route without `public_reason`');
                }
                if ($scopes !== []) {
                    throw new \RuntimeException('scopes are forbidden on a public route');
                }
                break;
            case 'session':
                if ($scopes !== []) {
                    throw new \RuntimeException('scopes are reserved to access = "scope"');
                }
                break;
            case 'scope':
                if ($scopes === []) {
                    throw new \RuntimeException('access = "scope" without `scopes`');
                }
                foreach ($scopes as $s) {
                    if (preg_match(self::SCOPE, $s) !== 1) {
                        throw new \RuntimeException("invalid scope \"$s\" (resource:action)");
                    }
                }
                break;
            default:
                throw new \RuntimeException("unknown access \"$access\" (public, session, scope)");
        }
        $view = $str('view');
        $redirect = $str('redirect');
        $segs = self::parsePath($str('path'), $params, $view !== '');
        $output = self::schema($dir, $str('output'), true, $models);
        $input = null;
        $inputFile = null;
        if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $inputFile = $str('input');
            $input = self::schema($dir, $inputFile, true, $models);
        } elseif ($str('input') !== '') {
            throw new \RuntimeException("input is forbidden for $method");
        }
        $query = null;
        if ($str('query') !== '') {
            $query = self::schema($dir, $str('query'), false, $models);
            $query?->checkQuery();
        }
        $status = $rr['status'] ?? 0;
        if (!is_int($status)) {
            throw new \RuntimeException('status: integer expected');
        }
        $declaredStatus = $status;
        if ($status === 0) {
            $status = $method === 'POST' ? 201 : 200;
        } elseif (!in_array($status, [200, 201, 202], true)) {
            throw new \RuntimeException("status $status is not accepted (200, 201, 202)");
        }
        $rate = null;
        if ($str('rate') !== '') {
            try {
                $rate = Rate::parse($str('rate'));
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException($e->getMessage());
            }
        }
        $idem = $rr['idempotent'] ?? false;
        if (!is_bool($idem) || ($idem && $method !== 'POST' && $method !== 'PATCH')) {
            throw new \RuntimeException('idempotent is reserved to POST and PATCH');
        }
        if ($view === '' && $redirect !== '') {
            throw new \RuntimeException('redirect is reserved for page routes (view)');
        }
        if ($view !== '') {
            self::checkPage($method, $view, $redirect, $declaredStatus, $idem, $params, $input, $output);
            if ($method === 'POST') {
                $status = 303;
            }
        }
        $handler = $str('handler') !== '' ? $str('handler') : $id;
        if (preg_match(self::ID, $handler) !== 1) {
            throw new \RuntimeException('invalid handler');
        }
        $r = new Route($id, $method, $str('path'), $access, $scopes, $params, $query, $input, $output,
            $inputFile, $status, $rate, $idem, $handler, $str('unit'), $str('output'),
            $str('query') !== '' ? $str('query') : null, $view, $redirect);
        $r->segs = $segs;
        return $r;
    }

    /**
     * @param array<string, string> $params
     * @return list<array{0: string, 1: string}>
     */
    private static function parsePath(string $path, array $params, bool $page): array
    {
        if ($path === '/' && $page) {
            foreach (array_keys($params) as $name) {
                throw new \RuntimeException(\Seha\I18n::f('params.%s is declared but missing from the path', $name));
            }
            return [];
        }
        if (str_contains($path, '//') || !str_starts_with($path, '/') || str_ends_with($path, '/')) {
            throw new \RuntimeException("invalid path \"$path\"");
        }
        $parts = explode('/', substr($path, 1));
        if ($page) {
            if (preg_match(self::VERSION, $parts[0]) === 1) {
                throw new \RuntimeException(\Seha\I18n::f('page path %q: /vN/ is reserved for the API', $path));
            }
        } elseif (count($parts) < 2 || preg_match(self::VERSION, $parts[0]) !== 1) {
            throw new \RuntimeException("path \"$path\": /vN/ version prefix is required");
        }
        $used = [];
        $segs = [];
        foreach ($parts as $p) {
            if (preg_match(self::PARAM, $p, $m) === 1) {
                $name = $m[1];
                if (isset($used[$name])) {
                    throw new \RuntimeException("parameter {{$name}} repeated");
                }
                if (!isset(self::PARAM_FORMATS[$params[$name] ?? ''])) {
                    throw new \RuntimeException("parameter {{$name}}: declare its format in params (uuid, int, slug)");
                }
                $used[$name] = true;
                $segs[] = ['', $name];
                continue;
            }
            if (preg_match(self::LITERAL, $p) !== 1) {
                throw new \RuntimeException("invalid segment \"$p\"");
            }
            $segs[] = [$p, ''];
        }
        foreach (array_keys($params) as $name) {
            if (!isset($used[$name])) {
                throw new \RuntimeException("params.$name declared but missing from the path");
            }
        }
        return $segs;
    }

    /**
     * Rules of an HTML page route: GET renders the view, POST reads a form and
     * answers 303 to redirect.
     *
     * @param array<string, string> $params
     */
    private static function checkPage(string $method, string $view, string $redirect, int $status, bool $idem,
        array $params, ?Schema $input, Schema $output): void
    {
        $f = static fn(string $fmt, mixed ...$a) => new \RuntimeException(\Seha\I18n::f($fmt, ...$a));
        if (preg_match(self::VIEW, $view) !== 1) {
            throw $f('invalid view name %q', $view);
        }
        if ($method !== 'GET' && $method !== 'POST') {
            throw $f('a page accepts GET or POST, not %s', $method);
        }
        if ($status !== 0 || $idem) {
            throw $f('status and idempotent are not used by page routes');
        }
        if ($method === 'GET') {
            if ($redirect !== '') {
                throw $f('redirect is only used by POST pages');
            }
            return;
        }
        if ($redirect === '') {
            throw $f('a POST page requires redirect');
        }
        try {
            $input?->checkQuery();
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(\Seha\I18n::f('input: %w', $e));
        }
        $rest = (string) preg_replace(self::PLACEHOLDER, 'x', $redirect);
        if (preg_match(self::REDIRECT, $rest) !== 1 || str_starts_with($rest, '//')) {
            throw $f('redirect %q: local path expected', $redirect);
        }
        foreach (self::redirectNames($redirect) as $name) {
            if (isset($params[$name])) {
                continue;
            }
            $p = $output->properties()[$name] ?? null;
            if ($p === null || !$p->isScalar() || !($p->has('string') || $p->has('integer'))) {
                throw $f('redirect: {%s} is neither a parameter nor a string or integer output field', $name);
            }
        }
    }

    /** @return list<string> the {name} placeholders of a redirect path */
    public static function redirectNames(string $redirect): array
    {
        preg_match_all(self::PLACEHOLDER, $redirect, $m);
        return $m[1];
    }

    /** Reports a path under /v<N>/, answered in JSON. */
    public const ACTIONS = ['index', 'show', 'create', 'update', 'delete'];
    private const RESOURCE_KEYS = ['name', 'model', 'path', 'access', 'public_reason', 'public_write_reason', 'scopes',
        'rate', 'actions', 'with', 'seam'];

    /** "+a+b" for the sorted, distinct names; null when a name repeats. @param mixed $names */
    private static function suffix(mixed $names): ?string
    {
        if (!is_array($names)) {
            return null;
        }
        $s = array_values(array_map('strval', $names));
        sort($s, SORT_STRING);
        if (count(array_unique($s)) !== count($s)) {
            return null;
        }
        return $s === [] ? '' : '+' . implode('+', $s);
    }

    /**
     * The routes of one [[resource]]: index, show, create, update, delete of a model.
     *
     * @param array<string, mixed> $rs
     * @return list<array<string, mixed>>
     */
    private static function expand(array $rs, Models $models): array
    {
        $t = static fn(string $f, mixed ...$a): string => \Seha\I18n::f($f, ...$a);
        $unknown = array_values(array_diff(array_keys($rs), self::RESOURCE_KEYS));
        sort($unknown, SORT_STRING);
        if ($unknown !== []) {
            throw new \RuntimeException($t('unknown key %s', $unknown[0]));
        }
        $name = $rs['name'] ?? '';
        $model = $rs['model'] ?? '';
        $path = $rs['path'] ?? '';
        if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/D', $name) !== 1) {
            throw new \RuntimeException($t('invalid resource name'));
        }
        if (!is_string($model) || !isset($models->models[$model])) {
            throw new \RuntimeException($t('unknown model %q', is_string($model) ? $model : ''));
        }
        $path = is_string($path) ? $path : '';
        $page = !self::isApiPath($path);
        if ($page ? preg_match('#^(/[a-z0-9_-]+)+$#D', $path) !== 1 : (strpbrk($path, '{}') !== false || str_ends_with($path, '/'))) {
            throw new \RuntimeException($t('path: /vN/... or a page path without parameters expected'));
        }
        $actions = $rs['actions'] ?? [];
        if (!is_array($actions) || $actions === []) {
            throw new \RuntimeException($t('actions is required'));
        }
        $want = [];
        foreach ($actions as $a) {
            if (!in_array($a, self::ACTIONS, true) || isset($want[$a])) {
                throw new \RuntimeException($t('unknown or repeated action %q', is_string($a) ? $a : ''));
            }
            $want[$a] = true;
        }
        $scopes = $rs['scopes'] ?? [];
        foreach (array_keys($scopes) as $a) {
            if (!isset($want[$a])) {
                throw new \RuntimeException($t('scopes.%s: no such action', (string) $a));
            }
        }
        $rels = self::suffix($rs['with'] ?? []);
        $seams = self::suffix($rs['seam'] ?? []);
        if ($rels === null || $seams === null) {
            throw new \RuntimeException($t('with and seam: repeated name'));
        }
        if ($rels !== '' && !isset($want['index']) && !isset($want['show'])) {
            throw new \RuntimeException($t('with needs the index or show action'));
        }
        if ($seams !== '' && !isset($want['index'])) {
            throw new \RuntimeException($t('seam needs the index action'));
        }
        $idParam = ['id' => $models->models[$model]['key'] === 'serial' ? 'int' : 'uuid'];
        $access = $rs['access'] ?? '';
        $out = [];
        foreach (self::ACTIONS as $a) {
            if (!isset($want[$a])) {
                continue;
            }
            $r = ['id' => "$name.$a", 'access' => $access];
            if (($rs['public_reason'] ?? '') !== '') {
                $r['public_reason'] = $rs['public_reason'];
            }
            if (isset($rs['rate'])) {
                $r['rate'] = $rs['rate'];
            }
            $r += match ($a) {
                'index' => ['method' => 'GET', 'path' => $path, 'query' => Models::ref($model, 'query') . $seams, 'output' => Models::ref($model, 'list') . $rels],
                'show' => ['method' => 'GET', 'path' => "$path/{id}", 'params' => $idParam, 'output' => Models::ref($model, '') . $rels],
                'create' => ['method' => 'POST', 'path' => $path, 'input' => Models::ref($model, 'create'), 'output' => Models::ref($model, '')],
                'update' => ['method' => 'PATCH', 'path' => "$path/{id}", 'params' => $idParam, 'input' => Models::ref($model, 'update'), 'output' => Models::ref($model, '')],
                default => ['method' => 'DELETE', 'path' => "$path/{id}", 'params' => $idParam, 'output' => Models::ref($model, 'deleted')],
            };
            if ($page) {
                $r['view'] = "$name/$a";
                if ($a === 'create') {
                    $r['redirect'] = "$path/{id}";
                } elseif ($a === 'update') {
                    $r['method'] = 'POST';
                    $r['redirect'] = "$path/{id}";
                } elseif ($a === 'delete') {
                    $r['method'] = 'POST';
                    $r['path'] = "$path/{id}/delete";
                    $r['input'] = Models::ref($model, 'delete');
                    $r['redirect'] = $path;
                }
            }
            if (($scopes[$a] ?? []) !== []) {
                $r['access'] = 'scope';
                $r['scopes'] = array_values($scopes[$a]);
                unset($r['public_reason']);
            } elseif ($access === 'public' && $a !== 'index' && $a !== 'show') {
                $write = $rs['public_write_reason'] ?? '';
                if (!is_string($write) || strlen(trim($write)) < 10) {
                    throw new \RuntimeException($t('action %s: a public resource writes only with `public_write_reason`', $a));
                }
                $r['public_reason'] = $write;
            }
            $out[] = $r;
        }
        return $out;
    }

    public static function isApiPath(string $path): bool
    {
        $p = str_starts_with($path, '/') ? substr($path, 1) : $path;
        return preg_match(self::VERSION, explode('/', $p, 2)[0]) === 1;
    }

    private static function schema(string $dir, string $rel, bool $required, Models $models): ?Schema
    {
        if ($rel === '') {
            if ($required) {
                throw new \RuntimeException('schema is required');
            }
            return null;
        }
        $derived = Models::parseRef($rel);
        if ($derived !== null) {
            try {
                $doc = json_decode(Models::canonical($models->schema($derived[0], $derived[1])), false);
                return Schema::compile($doc, '');
            } catch (ModelError $e) {
                throw new \RuntimeException($e->getMessage());
            }
        }
        if (preg_match('#^schemas/[A-Za-z0-9_.-]+\.json$#D', $rel) !== 1 || str_contains($rel, '..')) {
            throw new \RuntimeException("\"$rel\": schemas/<name>.json expected");
        }
        $base = realpath("$dir/schemas");
        $path = realpath("$dir/$rel");
        if ($base === false || $path === false || !str_starts_with($path, $base . '/')) {
            throw new \RuntimeException("$rel: not found");
        }
        if (filesize($path) > (1 << 20)) {
            throw new \RuntimeException("$rel: larger than 1 MiB");
        }
        try {
            $s = Schema::fromFile($path);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException("$rel: " . $e->getMessage());
        }
        if (!$s->only('object')) {
            throw new \RuntimeException("$rel: the root must be of type object");
        }
        return $s;
    }

    /**
     * @return array{0: ?Route, 1: array<string, string>, 2: list<string>} route, params, allowed methods
     */
    public function match(string $method, string $escapedPath): array
    {
        if (!str_starts_with($escapedPath, '/')) {
            return [null, [], []];
        }
        $parts = [];
        foreach ($escapedPath === '/' ? [] : explode('/', substr($escapedPath, 1)) as $p) {
            if (preg_match('/%(?![0-9A-Fa-f]{2})/', $p) === 1) {
                return [null, [], []];
            }
            $u = rawurldecode($p);
            if ($u === '' || strpbrk($u, "/\x00") !== false) {
                return [null, [], []];
            }
            $parts[] = $u;
        }
        $best = null;
        $bestParams = [];
        $bestScore = -1;
        $allowed = [];
        foreach ($this->routes as $r) {
            if (count($parts) !== count($r->segs)) {
                continue;
            }
            $params = [];
            $score = 0;
            foreach ($r->segs as $i => [$lit, $name]) {
                if ($name === '') {
                    if ($lit !== $parts[$i]) {
                        continue 2;
                    }
                    $score++;
                    continue;
                }
                if (preg_match(self::PARAM_FORMATS[$r->params[$name]], $parts[$i]) !== 1) {
                    continue 2;
                }
                $params[$name] = $parts[$i];
            }
            $allowed[$r->method] = true;
            if ($r->method === $method && $score > $bestScore) {
                [$best, $bestParams, $bestScore] = [$r, $params, $score];
            }
        }
        if ($best !== null) {
            return [$best, $bestParams, []];
        }
        $allowed = array_keys($allowed);
        sort($allowed);
        return [null, [], $allowed];
    }
}
