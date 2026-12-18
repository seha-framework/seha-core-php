<?php

declare(strict_types=1);

// Self-contained checks for the PHP gateway, served in-process on a copy of
// examples/forum (SEHA_ENV=test, SQLite in memory); exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

use Seha\Auth\Keys;
use Seha\Auth\Service;
use Seha\Data\Db;
use Seha\Data\Deposits;
use Seha\Data\Strata;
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

function copyTree(string $from, string $to): void
{
    mkdir($to, 0o755, true);
    foreach (scandir($from) ?: [] as $n) {
        if ($n === '.' || $n === '..') {
            continue;
        }
        is_dir("$from/$n") ? copyTree("$from/$n", "$to/$n") : copy("$from/$n", "$to/$n");
    }
}

$src = dirname(__DIR__, 3) . '/examples/forum';
$root = sys_get_temp_dir() . '/seha-gw-' . bin2hex(random_bytes(4));
foreach (['config', 'contract', 'data'] as $d) {
    copyTree("$src/$d", "$root/$d");
}
copy("$src/seha.toml", "$root/seha.toml");
mkdir("$root/var", 0o700);
Keys::rotate("$root/var/keys");

$gw = Gateway::boot($root, 'test', null, ':memory:');
$db = $gw->openDb();
Db::share($db);
$steps = Strata::load($db, $root)->lay();
check(count($steps) === 2, 'strata laid');
$set = Deposits::load($root);
$rows = $set->run($db, $set->order(['reference']), false, 7);
check(($rows['reference'] ?? 0) > 0, 'reference deposit');

$svc = new Service($gw, $db);
$svc->register();
$gw->handle('system.health', static fn() => ['status' => 'up']);
$gw->handle('forum.me', static fn($c) => ['name' => null, 'moderator' => $c->request()->hasScope('forum:moderate')]);
$catPage = null;
$gw->handle('forum.categories', static function ($c) {
    global $catPage;
    if ($catPage !== null) {
        $catPage($c);
    }
    return ['categories' => []];
});
// Output that breaks its schema must never reach the client.
$gw->handle('community.stats', static fn() => ['members' => 'many']);

$pw = 'motdepasse-solide-42';
$h = new Seha\Auth\Password(8192, 1, 1, 12, 128);
$db->exec('INSERT INTO accounts (id, email, password_hash, scopes, disabled) VALUES (?, ?, ?, ?, ?)',
    [Service::newId(microtime(true)), 'ana@example.org', $h->hash($pw), 'forum:moderate', false]);

function call(string $method, string $target, ?array $body = null, array $headers = []): array
{
    global $gw;
    $hs = [];
    foreach ($headers as $k => $v) {
        $hs[strtolower($k)] = [$v];
    }
    if ($body !== null) {
        $hs['content-type'] = ['application/json'];
    }
    $res = $gw->serve(new HttpRequest($method, $target, $hs, $body === null ? '' : json_encode($body === [] ? new stdClass() : $body), '127.0.0.1'));
    return [$res->status, json_decode($res->body, true), $res];
}

[$s, $b, $res] = call('GET', '/v1/health');
check($s === 200 && $b['data']['status'] === 'up', 'health');
check($res->get('X-Content-Type-Options') === 'nosniff' && $res->get('Cache-Control') === 'no-store', 'security headers');
check(preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $res->get('Seha-Trace')) === 1, 'trace header');

check(call('GET', '/v1/nope')[0] === 404, 'unknown route');
[$s, , $res] = call('DELETE', '/v1/health');
check($s === 405 && $res->get('Allow') === 'GET', 'method not allowed');
check(call('GET', '/v1/forum/me')[1]['error']['kind'] === 'auth.missing', 'session required');
check(call('GET', '/v1/forum/me', null, ['Authorization' => 'Bearer v4.public.AAAA'])[1]['error']['kind'] === 'auth.invalid', 'bad token');

[$s, $b] = call('POST', '/v1/auth/login', ['email' => 'ana@example.org', 'password' => 'mauvais-mot-de-passe']);
check($s === 401 && $b['error']['kind'] === 'auth.invalid', 'wrong password');
[$s, $b] = call('POST', '/v1/auth/login', ['email' => 'ana@example.org', 'password' => $pw, 'role' => 'admin']);
check($s === 422 && $b['error']['fields'][0]['path'] === '/role', 'unknown field refused');
[$s, $b] = call('POST', '/v1/auth/login', ['email' => 'ana@example.org', 'password' => $pw]);
check($s === 200 && isset($b['data']['access_token']), 'login');
$token = $b['data']['access_token'] ?? '';

[$s, $b] = call('GET', '/v1/forum/me', null, ['Authorization' => "Bearer $token"]);
check($s === 200 && $b['data']['moderator'] === true, 'session and scopes');
check(call('GET', '/v1/forum/topics?page=1&page=2')[1]['error']['kind'] === 'request.param_repeated', 'repeated query parameter');
check(call('GET', '/v1/forum/topics?page=0')[1]['error']['kind'] === 'input.invalid', 'query validated');
$catPage = static fn($c) => $c->request()->paginate('abc.def', 20);
[$s, $b] = call('GET', '/v1/forum/categories');
check($s === 200 && $b['meta']['page'] === ['limit' => 20, 'next' => 'abc.def'], 'page from the request');
$catPage = static fn($c) => $c->paginate('', 50);
check(call('GET', '/v1/forum/categories')[1]['meta']['page'] === ['limit' => 50], 'last page');
foreach ([['a', 0], ['a', 101], ['a b', 10], [str_repeat('a', 513), 10]] as [$n, $l]) {
    $catPage = static fn($c) => $c->paginate($n, $l);
    check(call('GET', '/v1/forum/categories')[0] === 500, "invalid page $l refused");
}
$catPage = null;
check(!isset(call('GET', '/v1/forum/categories')[1]['meta']['page']), 'no page by default');
[$s, $b] = call('GET', '/v1/community/stats');
check($s === 500 && !str_contains(json_encode($b), 'many'), 'output checked against its schema');

[$s, , $res] = call('OPTIONS', '/v1/forum/topics', null, ['Origin' => 'http://localhost:18800', 'Access-Control-Request-Method' => 'POST']);
check($s === 403 && $res->get('Access-Control-Allow-Origin') === null, 'origin outside the test allow-list');

check(call('POST', '/v1/auth/logout', [], ['Authorization' => "Bearer $token"])[0] === 200, 'logout');
check(call('GET', '/v1/forum/me', null, ['Authorization' => "Bearer $token"])[1]['error']['kind'] === 'auth.revoked', 'token revoked');

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($root);

echo $fail === 0 ? "ok gateway\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
