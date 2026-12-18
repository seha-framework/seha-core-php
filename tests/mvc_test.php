<?php

declare(strict_types=1);

// Controllers: default actions, a written action and the start refusals.

require __DIR__ . '/../src/autoload.php';

use Seha\Data\Strata;
use Seha\Gateway\Controllers;
use Seha\Gateway\Gateway;
use Seha\Gateway\HttpRequest;
use Seha\Model\Models;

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
    @mkdir($to, 0o755, true);
    foreach (scandir($from) ?: [] as $n) {
        if ($n === '.' || $n === '..') {
            continue;
        }
        is_dir("$from/$n") ? copyTree("$from/$n", "$to/$n") : copy("$from/$n", "$to/$n");
    }
}

const NOTE = <<<'TOML'
model = "note"
timestamps = true
order = ["rank"]
filter = ["rank"]

[[field]]
name = "title"
type = "string"
length = 80
required = true

[[field]]
name = "rank"
type = "int"
min = 0
max = 9
default = 0

TOML;

const RESOURCE = <<<'TOML'

[[resource]]
name = "notes"
model = "note"
path = "/v1/notes"
access = "public"
public_reason = "Notes are public in this test."
public_write_reason = "Anyone may write notes in this test."
actions = ["index", "show", "create", "update", "delete"]

TOML;

/** @param array<string, string> $controllers */
function boot(array $controllers, string $extraModel = '', string $actions = '', string $unitLang = ''): Gateway
{
    $src = dirname(__DIR__, 3) . '/examples/forum';
    $root = sys_get_temp_dir() . '/seha-mvc-' . bin2hex(random_bytes(4));
    foreach (['config', 'contract', 'data'] as $d) {
        copyTree("$src/$d", "$root/$d");
    }
    copy("$src/seha.toml", "$root/seha.toml");
    mkdir("$root/var", 0o700);
    @mkdir("$root/contract/models", 0o755, true);
    file_put_contents("$root/contract/models/note.toml", $unitLang === '' ? NOTE . $extraModel
        : str_replace('timestamps = true', "timestamps = true\nunit = \"data\"", NOTE) . $extraModel);
    if ($unitLang !== '') {
        file_put_contents("$root/seha.toml", "\n[[unit]]\nname = \"web\"\nlang = \"php\"\ngateway = true\n\n[[unit]]\nname = \"data\"\nlang = \"$unitLang\"\n", FILE_APPEND);
        \Seha\Auth\Keys::rotate("$root/var/keys");
    }
    $GLOBALS['lastRoot'] = $root;
    $res = $actions === '' ? RESOURCE : str_replace('["index", "show", "create", "update", "delete"]', $actions, RESOURCE);
    file_put_contents("$root/contract/routes.toml", $res, FILE_APPEND);
    $sid = '29991231_000000_create_notes';
    mkdir("$root/data/strata/$sid", 0o755, true);
    file_put_contents("$root/data/strata/$sid/strata.toml", Models::load($root)->stratumToml('note', $sid));
    mkdir("$root/app/controllers", 0o755, true);
    foreach ($controllers as $n => $body) {
        file_put_contents("$root/app/controllers/$n.php", $body);
    }
    $gw = Gateway::boot($root, 'test', null, ':memory:');
    $db = $gw->openDb();
    Strata::load($db, $root)->lay();
    Controllers::mount($gw, "$root/app/controllers", str_repeat('k', 32), static fn() => $db);
    return $gw;
}

function errors(Gateway $gw): string
{
    try {
        $gw->check();
        return '';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function call(Gateway $gw, string $method, string $target, ?array $body = null): array
{
    $hs = $body === null ? [] : ['content-type' => ['application/json']];
    $res = $gw->serve(new HttpRequest($method, $target, $hs, $body === null ? '' : json_encode($body), '127.0.0.1'));
    return [$res->status, json_decode($res->body, true)];
}

$gw = boot(['notes' => "<?php\nreturn [];\n"]);
check(!str_contains(errors($gw), 'notes'), 'default controller accepted: ' . errors($gw));
$ids = [];
foreach (['a', 'b', 'c'] as $i => $t) {
    [$s, $b] = call($gw, 'POST', '/v1/notes', ['title' => $t, 'rank' => $i]);
    check($s === 201, "create $t: $s " . json_encode($b));
    $ids[] = $b['data']['id'] ?? '';
}
[$s, $b] = call($gw, 'GET', '/v1/notes?limit=2&order=rank');
check($s === 200 && count($b['data']['items']) === 2 && $b['meta']['page']['limit'] === 2, 'index: ' . json_encode($b));
[$s, $b] = call($gw, 'GET', '/v1/notes?limit=2&order=rank&cursor=' . ($b['meta']['page']['next'] ?? ''));
check(array_column($b['data']['items'], 'title') === ['c'] && $b['meta']['page'] === ['limit' => 2], 'second page: ' . json_encode($b));
[, $b] = call($gw, 'GET', '/v1/notes?rank=1');
check(array_column($b['data']['items'], 'title') === ['b'], 'filter: ' . json_encode($b));
check(call($gw, 'GET', "/v1/notes/$ids[1]")[1]['data']['title'] === 'b', 'show');
check(call($gw, 'PATCH', "/v1/notes/$ids[1]", ['title' => 'B'])[1]['data']['title'] === 'B', 'update');
check(call($gw, 'DELETE', "/v1/notes/$ids[1]")[1]['data'] === ['id' => $ids[1]], 'delete');
check(call($gw, 'GET', "/v1/notes/$ids[1]")[0] === 404, 'deleted');
[$s, $b] = call($gw, 'GET', '/v1/notes?order=title');
check($s === 422 && $b['error']['fields'] === [['path' => '/order', 'rule' => 'enum']], 'order refused: ' . json_encode($b));

$gw = boot(['notes' => "<?php\nreturn ['show' => static fn(\$r) => ['id' => \$r->params['id'], 'title' => 'written', 'rank' => 0,"
    . " 'created_at' => '2026-12-17T00:00:00Z', 'updated_at' => '2026-12-17T00:00:00Z']];\n"]);
check((call($gw, 'GET', '/v1/notes/0193a000-0000-7000-8000-000000000001')[1]['data']['title'] ?? '') === 'written', 'written action');

check(str_contains(errors(boot([])), 'no controller'), 'missing controller');
check(str_contains(errors(boot(['notes' => "<?php\nreturn [];\n", 'ghosts' => "<?php\nreturn [];\n"])), 'ghosts'), 'unknown controller');
check(str_contains(errors(boot(['notes' => "<?php\nreturn [];\n"], "\n[[field]]\nname = \"token\"\ntype = \"string\"\nlength = 40\nsecret = true\n")), 'token'), 'secret field');
check(str_contains(errors(boot(['notes' => "<?php\nreturn ['delete' => static fn() => []];\n"], '', '["index"]')), 'not declared'), 'undeclared action');

// lode cut controller: views identical to the Go core's, and the cut itself.
$cutDir = dirname(__DIR__, 3) . '/spec/conformance/cut';
$post = Models::load($cutDir)->models['post'];
foreach (\Seha\Tools\Cut::ACTIONS as $a) {
    check(\Seha\Tools\Cut::pageView('posts', '/posts', $post, $a, \Seha\Tools\Cut::ACTIONS) === file_get_contents("$cutDir/expected/$a.matcho"), "view $a as in Go");
}
$root = sys_get_temp_dir() . '/seha-cut-' . bin2hex(random_bytes(4));
$src = dirname(__DIR__, 3) . '/examples/forum';
foreach (['config', 'contract', 'data'] as $d) {
    copyTree("$src/$d", "$root/$d");
}
file_put_contents("$root/seha.toml", str_replace('kind = "none"', 'kind = "matcho"', (string) file_get_contents("$src/seha.toml")));
@mkdir("$root/contract/models", 0o755, true);
file_put_contents("$root/contract/models/note.toml", NOTE);
$before = file_get_contents("$root/contract/routes.toml");
try {
    \Seha\Tools\Cut::controller($root, ['name' => 'ghosts']);
    check(false, 'unknown model accepted');
} catch (\Throwable) {
}
check(file_get_contents("$root/contract/routes.toml") === $before, 'refused cut left changes');
$files = \Seha\Tools\Cut::controller($root, ['name' => 'pages', 'model' => 'note', 'page' => true, 'path' => '/notes',
    'access' => 'public', 'reason' => 'Public note pages.', 'write_reason' => 'Anyone may write a note.']);
check(array_slice($files, 0, 2) === ['contract/routes.toml', 'app/controllers/pages.php'] && in_array('app/views/pages/show.matcho', $files, true), 'cut files: ' . implode(',', $files));
check(is_array(require "$root/app/controllers/pages.php"), 'controller returns an array');

$case = json_decode((string) file_get_contents("$cutDir/case.json"), true);
$mroot = sys_get_temp_dir() . '/seha-cutm-' . bin2hex(random_bytes(4));
mkdir($mroot);
$mfiles = \Seha\Tools\Cut::model($mroot, $case['model'], $case['fields'], new DateTimeImmutable('2026-12-17T01:02:03Z'));
check(file_get_contents("$mroot/{$mfiles[0]}") === file_get_contents("$cutDir/expected/article.toml"), 'model file as in Go');
check(file_get_contents("$mroot/{$mfiles[1]}") === file_get_contents("$cutDir/expected/strata.toml"), 'stratum as in Go');
try {
    \Seha\Tools\Cut::model($mroot, 'article', ['title:string:10']);
    check(false, 'second model accepted');
} catch (\Throwable) {
}

// A model served by this unit: model:<m>.* operations.
$uroot = sys_get_temp_dir() . '/seha-unitm-' . bin2hex(random_bytes(4));
foreach (['config', 'contract', 'data'] as $d) {
    copyTree("$src/$d", "$uroot/$d");
}
copy("$src/seha.toml", "$uroot/seha.toml");
@mkdir("$uroot/contract/models", 0o755, true);
file_put_contents("$uroot/contract/models/note.toml", str_replace('timestamps = true', "timestamps = true\nunit = \"data\"", NOTE));
$sid = '29991231_000000_create_notes';
@mkdir("$uroot/data/strata/$sid", 0o755, true);
file_put_contents("$uroot/data/strata/$sid/strata.toml", Models::load($uroot)->stratumToml('note', $sid));
\Seha\Auth\Keys::rotate("$uroot/var/keys");
$udb = \Seha\Data\Db::connect('sqlite', 'sqlite::memory:');
Strata::load($udb, $uroot)->lay();
putenv('SEHA_ENV=test');
$srv = new \Seha\Unit\Server(str_repeat('t', 32));
check($srv->serveModels($uroot, 'data', $udb) === ['note'], 'models served');
check($srv->serveModels($uroot, 'other', $udb) === [], 'no model for another unit');
$hs = (new ReflectionProperty($srv, 'handlers'))->getValue($srv);
$op = static fn(string $o, array $in) => $hs["model:note.$o"](\Seha\Unit\Request::fromMessage(['op' => $o, 'input' => $in]));
$row = $op('create', ['input' => ['title' => 'a', 'rank' => 2], 'fixed' => []]);
check($row['title'] === 'a' && $row['rank'] === 2, 'create: ' . json_encode($row));
try {
    $op('create', ['input' => ['title' => 'a', 'rank' => 99], 'fixed' => []]);
    check(false, 'rank 99 accepted');
} catch (\Seha\Unit\UnitError $e) {
    check($e->kind === 'input.invalid' && $e->fields[0]['path'] === '/rank', 'invalid input: ' . json_encode($e->fields));
}
$op('create', ['input' => ['title' => 'b'], 'fixed' => []]);
$page = $op('list', ['filter' => [], 'order' => 'rank', 'desc' => false, 'cursor' => '', 'limit' => 1]);
check(count($page['items']) === 1 && $page['next'] !== '', 'list page');
check($op('find', ['id' => $row['id']])['title'] === 'a', 'find');
check($op('update', ['id' => $row['id'], 'input' => ['title' => 'A']])['title'] === 'A', 'update');
check($op('delete', ['id' => $row['id']]) === ['id' => $row['id']], 'delete');

// A PHP controller gives the same answers whether its model is served here
// or by a Python or PHP unit.
function scenario(Gateway $gw): array
{
    $vol = '/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}|\d{4}-\d\d-\d\dT[0-9:.]+Z|"trace":"[0-9A-Z]{26}"|"next":"[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+"/';
    $out = [];
    $add = static function (array $r) use (&$out, $vol): array {
        $out[] = $r[0] . ' ' . preg_replace($vol, '~', json_encode($r[1], JSON_UNESCAPED_SLASHES));
        return $r;
    };
    $ids = [];
    foreach (['a', 'b', 'c'] as $i => $t) {
        $ids[] = $add(call($gw, 'POST', '/v1/notes', ['title' => $t, 'rank' => $i]))[1]['data']['id'] ?? '';
    }
    $next = $add(call($gw, 'GET', '/v1/notes?limit=2&order=rank'))[1]['meta']['page']['next'] ?? '';
    $add(call($gw, 'GET', "/v1/notes?limit=2&order=rank&cursor=$next"));
    $add(call($gw, 'GET', '/v1/notes?order=title'));
    $add(call($gw, 'GET', '/v1/notes?rank=1'));
    $add(call($gw, 'POST', '/v1/notes', ['title' => 'x', 'rank' => 12]));
    $add(call($gw, 'GET', "/v1/notes/$ids[1]"));
    $add(call($gw, 'PATCH', "/v1/notes/$ids[1]", ['title' => 'B']));
    $add(call($gw, 'DELETE', "/v1/notes/$ids[1]"));
    $add(call($gw, 'GET', "/v1/notes/$ids[1]"));
    return $out;
}

$want = scenario(boot(['notes' => "<?php\nreturn [];\n"]));
$cores = dirname(__DIR__, 2);
$mains = [
    'python' => [['python3', '-I'], "import os, sys\nsys.path.insert(0, sys.argv[1])\nfrom seha.unit import Server, token_from_env\n"
        . "u = Server(token_from_env())\nu.serve_models(sys.argv[2], 'data')\nu.serve(os.environ['SEHA_UNIT_SOCKET'])\n", 'py'],
    'php' => [[PHP_BINARY], "<?php\nrequire \$argv[1] . '/src/autoload.php';\n\$u = new Seha\\Unit\\Server(Seha\\Unit\\Server::tokenFromEnv());\n"
        . "\$u->serveModels(\$argv[2], 'data');\n\$u->serve((string) getenv('SEHA_UNIT_SOCKET'));\n", 'php'],
];
foreach ($mains as $lang => [$cmd, $main, $ext]) {
    $gw = boot(['notes' => "<?php\nreturn [];\n"], '', '', $lang);
    $root = $GLOBALS['lastRoot'];
    $dbfile = "$root/unit.db";
    Strata::load(\Seha\Data\Db::connect('sqlite', "sqlite:$dbfile"), $root)->lay();
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    putenv("SEHA_UNIT_TOKEN=$token");
    $sock = "$root/var/run/data.sock";
    @mkdir(dirname($sock), 0o700, true);
    file_put_contents("$root/main.$ext", $main);
    $env = array_merge(getenv(), ['SEHA_UNIT_SOCKET' => $sock, 'SEHA_ENV' => 'test', 'SEHA_DB_DRIVER' => 'sqlite', 'SEHA_DB_URL' => "sqlite:$dbfile"]);
    $p = proc_open(array_merge($cmd, ["$root/main.$ext", "$cores/$lang", $root]), [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $root, $env);
    for ($i = 0; $i < 200 && !file_exists($sock); $i++) {
        usleep(25000);
    }
    $got = scenario($gw);
    proc_terminate($p);
    check($got === $want, "model served by a $lang unit: " . json_encode(array_values(array_diff($got, $want))));
    $titles = array_column(\Seha\Data\Db::connect('sqlite', "sqlite:$dbfile")->select('SELECT "title" FROM "notes" ORDER BY "title"'), 'title');
    check($titles === ['a', 'c'], "rows in the $lang unit: " . json_encode($titles));
}

echo $fail === 0 ? "ok mvc\n" : "$fail failures\n";
exit($fail === 0 ? 0 : 1);
