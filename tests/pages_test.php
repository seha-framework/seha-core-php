<?php

declare(strict_types=1);

// HTML pages of the PHP gateway: views, forms with CSRF, assets, error pages, boot refusals.

require __DIR__ . '/../src/autoload.php';

use Seha\Gateway\Gateway;
use Seha\Gateway\HttpRequest;

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

const NOTE_ID = '0190d0c4-6f2a-7c3b-9e1d-2a4b6c8d0e1f';
const KEY = '0123456789abcdef0123456789abcdef';

$health = <<<'T'
[[route]]
id = "system.health"
method = "GET"
path = "/v1/health"
access = "public"
public_reason = "Probe used by the load balancer."
output = "schemas/health.out.json"

T;
$pages = <<<'T'
[[route]]
id = "home.show"
method = "GET"
path = "/"
access = "public"
public_reason = "The home page is public."
output = "schemas/home.out.json"
view = "home"

[[route]]
id = "notes.new"
method = "GET"
path = "/notes/new"
access = "public"
public_reason = "The note form is public."
output = "schemas/empty.out.json"
view = "notes/new"

[[route]]
id = "notes.add"
method = "POST"
path = "/notes"
access = "public"
public_reason = "Anyone may leave a note."
input = "schemas/note.in.json"
output = "schemas/created.out.json"
view = "notes/new"
redirect = "/notes/{id}"

T;

function files(array $extra): array
{
    global $health, $pages;
    return array_merge([
        'seha.toml' => "[project]\nname = \"demo\"\n[ui]\nkind = \"matcho\"\n",
        'config/base.toml' => (string) file_get_contents(dirname(__DIR__, 3) . '/examples/forum/config/base.toml'),
        'contract/routes.toml' => $health . $pages,
        'contract/schemas/health.out.json' => '{"type":"object","additionalProperties":false,"properties":{"status":{"type":"string","maxLength":8}}}',
        'contract/schemas/home.out.json' => '{"type":"object","additionalProperties":false,"properties":{"title":{"type":"string","maxLength":40}}}',
        'contract/schemas/empty.out.json' => '{"type":"object","additionalProperties":false}',
        'contract/schemas/created.out.json' => '{"type":"object","additionalProperties":false,"properties":{"id":{"type":"string","format":"uuid"}}}',
        'contract/schemas/note.in.json' => '{"type":"object","additionalProperties":false,"required":["title"],"properties":{"title":{"type":"string","minLength":1,"maxLength":40},"pin":{"type":"boolean"},"code":{"type":"string","maxLength":10,"x-seha-secret":true}}}',
        'app/views/layouts/main.matcho' => "<!doctype html>\n<title><zone name=\"title\">Demo</zone></title>\n<zone>\n",
        'app/views/home.matcho' => "<use layout=\"main\">\n<fill zone=\"title\">{ title }</fill>\n<h1>{ title }</h1>\n",
        'app/views/notes/new.matcho' => "<form method=\"post\" action=\"/notes\">\n<input name=\"title\" value=\"{ form.values.title }\">\n"
            . "<if form.errors.title><p class=\"error\">{ form.messages.title }</p></if>\n<input name=\"code\" value=\"{ form.values.code }\">\n</form>\n",
        'app/views/errors/404.matcho' => "<p>{ status }: { message }</p>\n",
        'public/site.css' => "p{color:#111}\n",
        'public/.env' => "SECRET=1\n",
    ], $extra);
}

function project(array $files): string
{
    $root = sys_get_temp_dir() . '/seha-pages-' . bin2hex(random_bytes(4));
    register_shutdown_function(static fn() => exec('rm -rf ' . escapeshellarg($root)));
    foreach ($files as $rel => $body) {
        if ($body === null) {
            continue;
        }
        @mkdir(dirname("$root/$rel"), 0o755, true);
        file_put_contents("$root/$rel", $body);
    }
    return $root;
}

$added = null;
function boot(array $extra = []): Gateway
{
    global $added;
    $gw = Gateway::boot(project(files($extra)), 'test', null, ':memory:');
    $ok = static fn() => [];
    $gw->handle('system.health', static fn() => ['status' => 'up']);
    $gw->handle('home.show', static fn() => ['title' => 'Bonjour <toi>']);
    $gw->handle('notes.new', $ok);
    $gw->handle('notes.add', static function ($c) use (&$added) {
        $added = $c->input();
        return ['id' => NOTE_ID];
    });
    return $gw;
}

function send(Gateway $gw, string $method, string $target, string $body = '', array $headers = []): Seha\Gateway\HttpResponse
{
    $hs = ['host' => ['example.com']];
    foreach ($headers as $k => $v) {
        $hs[strtolower($k)] = [$v];
    }
    return $gw->serve(new HttpRequest($method, $target, $hs, $body, '203.0.113.7'));
}

$gw = boot();
$gw->usePageKey(KEY);
$gw->check();

$r = send($gw, 'GET', '/');
check($r->status === 200 && $r->body === "<!doctype html>\n<title>Bonjour &lt;toi&gt;</title>\n<h1>Bonjour &lt;toi&gt;</h1>\n", 'home: ' . $r->body);
check($r->get('Content-Type') === 'text/html; charset=utf-8' && $r->get('Content-Security-Policy') === Gateway::pageCsp()
    && $r->get('Referrer-Policy') === 'same-origin', 'page headers');
check($r->get('Set-Cookie') === null, 'a page without a form sets no cookie');
$r = send($gw, 'GET', '/missing');
check($r->status === 404 && $r->body === "<p>404: Resource not found.</p>\n", 'error view: ' . $r->body);
$r = send($gw, 'DELETE', '/notes');
check($r->status === 405 && $r->get('Allow') === 'POST'
    && $r->body === "<!doctype html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><title>405</title></head>\n<body>\n<h1>405</h1>\n<p>Method not allowed on this resource.</p>\n</body>\n</html>\n", 'built-in error page');
$r = send($gw, 'GET', '/v1/missing');
check($r->status === 404 && str_starts_with((string) $r->get('Content-Type'), 'application/json'), 'API errors stay JSON');
check(send($gw, 'GET', '/v1/health')->status === 200, 'API still served');

// Form.
$r = send($gw, 'GET', '/notes/new');
$ck = (string) $r->get('Set-Cookie');
check($r->status === 200 && preg_match('/^__Host-seha_pre=([A-Za-z0-9_-]{43}); Path=\/; HttpOnly; Secure; SameSite=Lax$/D', $ck, $cm) === 1, "pre-session cookie: $ck");
check(preg_match('/name="_csrf" value="([^"]+)"/', $r->body, $tm) === 1, 'token in the form');
$cookie = '__Host-seha_pre=' . ($cm[1] ?? '');
$token = $tm[1] ?? '';
$post = static fn(array $form, array $h = []) => send($gw, 'POST', '/notes', http_build_query($form),
    array_merge(['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => 'http://example.com', 'Cookie' => $cookie], $h));
$r = $post(['_csrf' => $token, 'title' => 'hello']);
check($r->status === 303 && $r->get('Location') === '/notes/' . NOTE_ID, "redirect: {$r->status} {$r->body}");
check($added === ['pin' => false, 'title' => 'hello'], 'absent boolean is false: ' . json_encode($added));
$r = $post(['_csrf' => $token, 'title' => '', 'code' => 'hunter2']);
check($r->status === 422 && str_contains($r->body, '<p class="error">This value is too short.</p>'), '422: ' . $r->body);
check(str_contains($r->body, '<input name="code" value="">'), 'secret values are not shown again');
$r = $post(['_csrf' => $token, 'title' => str_repeat('<', 41)]);
check($r->status === 422 && str_contains($r->body, 'value="' . str_repeat('&lt;', 41) . '"'), 'values shown again, escaped');
check(send($gw, 'GET', '/notes/new', '', ['Cookie' => $cookie])->get('Set-Cookie') === null, 'cookie kept');
foreach ([
    'no token' => $post(['title' => 'x']),
    'bad token' => $post(['_csrf' => substr($token, 0, -2) . 'AA', 'title' => 'x']),
    'other origin' => $post(['_csrf' => $token, 'title' => 'x'], ['Origin' => 'http://evil.example']),
    'no origin' => send($gw, 'POST', '/notes', http_build_query(['_csrf' => $token, 'title' => 'x']), ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => $cookie]),
    'cross site' => $post(['_csrf' => $token, 'title' => 'x'], ['Sec-Fetch-Site' => 'cross-site']),
    'other cookie' => $post(['_csrf' => $token, 'title' => 'x'], ['Cookie' => '__Host-seha_pre=' . str_repeat('A', 43)]),
] as $name => $r) {
    check($r->status === 403 && str_contains($r->body, '<h1>403</h1>'), "$name: {$r->status}");
}
check($post(['_csrf' => $token, 'title' => 'x'], ['Content-Type' => 'text/plain'])->status === 415, 'form media type');

// A token made with the Go derivation for a known cookie.
$pre = str_repeat('B', 43);
$nonce = str_repeat("\x01", 16);
$goToken = rtrim(strtr(base64_encode($nonce . hash_hmac('sha256', $nonce . hash('sha256', $pre, true), KEY, true)), '+/', '-_'), '=');
check($post(['_csrf' => $goToken, 'title' => 'go'], ['Cookie' => "__Host-seha_pre=$pre"])->status === 303, 'token format shared with Go');

// Assets.
$r = send($gw, 'GET', '/assets/site.css');
check($r->status === 200 && $r->body === "p{color:#111}\n" && $r->get('Content-Type') === 'text/css; charset=utf-8', 'asset');
foreach (['/assets/.env', '/assets/missing.css', '/assets/../seha.toml', '/assets/%2e%2e/seha.toml', '/assets/', '/assets/site.exe'] as $p) {
    check(send($gw, 'GET', $p)->status === 404, "asset $p refused");
}
check(send($gw, 'POST', '/assets/site.css')->status === 405, 'asset method');

// Page sessions, with an in-memory store.
final class MemPages implements Seha\Gateway\PageSessions
{
    /** @var array<string, string> value => subject */
    public array $s = [];

    public function verify(string $ip, string $email, string $password): string
    {
        if ($email !== 'ana@example.org' || $password !== 'right-password') {
            throw new Seha\Gateway\GatewayError('auth.invalid', 'Invalid credentials.');
        }
        return 'sub-ana';
    }

    public function open(string $subject): string
    {
        $v = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->s[$v] = $subject;
        return $v;
    }

    public function lookup(string $value): ?Seha\Gateway\Principal
    {
        return isset($this->s[$value]) ? new Seha\Gateway\Principal($this->s[$value], ['notes:read'], '', 0.0) : null;
    }

    public function close(string $value): void
    {
        unset($this->s[$value]);
    }
}
$sessRoutes = <<<'T'
[[route]]
id = "session.new"
method = "GET"
path = "/signin"
access = "public"
public_reason = "The sign-in form is public."
output = "schemas/empty.out.json"
view = "signin"

[[route]]
id = "session.create"
method = "POST"
path = "/signin"
access = "public"
public_reason = "Anyone may try to sign in."
input = "schemas/signin.in.json"
output = "schemas/empty.out.json"
view = "signin"
redirect = "/me"

[[route]]
id = "session.delete"
method = "POST"
path = "/signout"
access = "session"
input = "schemas/empty.in.json"
output = "schemas/empty.out.json"
view = "me"
redirect = "/"

[[route]]
id = "me.show"
method = "GET"
path = "/me"
access = "session"
output = "schemas/empty.out.json"
view = "me"

[[route]]
id = "admin.show"
method = "GET"
path = "/admin"
access = "scope"
scopes = ["notes:admin"]
output = "schemas/empty.out.json"
view = "me"

T;
$sessFiles = [
    'contract/routes.toml' => $health . $pages . $sessRoutes,
    'contract/schemas/signin.in.json' => '{"type":"object","additionalProperties":false,"required":["email","password"],"properties":{"email":{"type":"string","maxLength":254},"password":{"type":"string","maxLength":128,"x-seha-secret":true}}}',
    'contract/schemas/empty.in.json' => '{"type":"object","additionalProperties":false}',
    'app/views/signin.matcho' => "<form method=\"post\" action=\"/signin\"><input name=\"email\" value=\"{ form.values.email }\"><if form.errors.password><p>{ form.messages.password }</p></if></form>\n",
    'app/views/me.matcho' => "<p>{ user.id }<each s in user.scopes> { s }</each></p><form method=\"post\" action=\"/signout\"></form>\n",
    'app/views/errors/401.matcho' => "<p>sign in: { message }</p>\n",
];
try {
    boot($sessFiles)->check();
    check(false, 'session pages need page sessions');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'need page sessions'), 'session pages refused without sessions: ' . $e->getMessage());
}
$sg = boot($sessFiles);
$mem = new MemPages();
$sg->usePageKey(KEY);
$sg->usePageSessions($mem);
$sg->handle('session.new', static fn() => []);
$sg->handle('session.create', static function ($c) {
    $in = $c->input();
    $c->request()->signIn($in['email'], $in['password']);
    return [];
});
$sg->handle('session.delete', static function ($c) {
    $c->signOut();
    return [];
});
$sg->handle('me.show', static fn() => []);
$sg->handle('admin.show', static fn() => []);
$sg->check();
$r = send($sg, 'GET', '/me');
check($r->status === 401 && $r->body === "<p>sign in: Authentication required.</p>\n", '401 page: ' . $r->body);
$r = send($sg, 'GET', '/signin');
preg_match('/__Host-seha_pre=([^;]+)/', (string) $r->get('Set-Cookie'), $cm);
preg_match('/name="_csrf" value="([^"]+)"/', $r->body, $tm);
$preCookie = '__Host-seha_pre=' . $cm[1];
$form = static fn(string $path, array $f, string $cookie) => send($sg, 'POST', $path, http_build_query($f),
    ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => 'http://example.com', 'Cookie' => $cookie]);
$r = $form('/signin', ['_csrf' => $tm[1], 'email' => 'ana@example.org', 'password' => 'wrong'], $preCookie);
check($r->status === 422 && str_contains($r->body, '<p>Invalid email or password.</p>') && str_contains($r->body, 'value="ana@example.org"'), 'bad credentials: ' . $r->body);
$r = $form('/signin', ['_csrf' => $tm[1], 'email' => 'ana@example.org', 'password' => 'right-password'], $preCookie);
check($r->status === 303 && $r->get('Location') === '/me'
    && preg_match('/^__Host-seha_page=([A-Za-z0-9_-]{43}); Path=\/; HttpOnly; Secure; SameSite=Lax$/D', (string) $r->get('Set-Cookie'), $pm) === 1, 'sign in: ' . $r->status);
$pageCookie = '__Host-seha_page=' . ($pm[1] ?? '');
$r = send($sg, 'GET', '/me', '', ['Cookie' => "$preCookie; $pageCookie"]);
check($r->status === 200 && str_contains($r->body, '<p>sub-ana notes:read</p>') && $r->get('Set-Cookie') === null, 'session page: ' . $r->body);
preg_match('/name="_csrf" value="([^"]+)"/', $r->body, $sm);
check(send($sg, 'GET', '/admin', '', ['Cookie' => $pageCookie])->status === 403, 'scope page');
check($form('/signout', ['_csrf' => $tm[1]], "$preCookie; $pageCookie")->status === 403, 'pre-session token refused once signed in');
$r = $form('/signout', ['_csrf' => $sm[1] ?? ''], "$preCookie; $pageCookie");
check($r->status === 303 && $r->get('Set-Cookie') === '__Host-seha_page=; Path=/; Max-Age=0; HttpOnly; Secure; SameSite=Lax' && $mem->s === [], 'sign out');
check(send($sg, 'GET', '/me', '', ['Cookie' => $pageCookie])->status === 401, 'closed session');

// Boot refusals.
foreach ([
    'ui kind' => ['seha.toml' => "[project]\nname = \"demo\"\n[ui]\nkind = \"vue\"\n"],
    'missing view' => ['app/views/home.matcho' => null],
    'unknown field' => ['app/views/home.matcho' => "{ titel }\n"],
    'api prefix' => ['contract/routes.toml' => $health . str_replace('path = "/notes/new"', 'path = "/v1/new"', $pages)],
    'get redirect' => ['contract/routes.toml' => $health . str_replace("view = \"home\"\n", "view = \"home\"\nredirect = \"/\"\n", $pages)],
    'external redirect' => ['contract/routes.toml' => $health . str_replace('redirect = "/notes/{id}"', 'redirect = "//evil/{id}"', $pages)],
] as $name => $extra) {
    try {
        boot($extra);
        check(false, "$name: booted");
    } catch (RuntimeException) {
    }
}
try {
    boot()->check();
    check(false, 'forms without a key');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'signing key'), 'forms without a key: ' . $e->getMessage());
}

echo $fail === 0 ? "ok pages\n" : "pages: $fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
