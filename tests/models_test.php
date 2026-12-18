<?php

declare(strict_types=1);

// The model layer against the shared cases of spec/conformance/models; exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

use Seha\Model\ModelError;
use Seha\Model\Models;
use Seha\Schema\Schema;

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

$base = __DIR__ . '/../../../spec/conformance/models';
$n = 0;
foreach (scandir($base) ?: [] as $name) {
    $dir = "$base/$name";
    if ($name[0] === '.' || !is_dir($dir)) {
        continue;
    }
    $n++;
    $case = json_decode((string) file_get_contents("$dir/case.json"), true);
    try {
        $set = Models::load($dir);
    } catch (ModelError $e) {
        check(($case['refused'] ?? false) === true, "$name: refused: " . $e->getMessage());
        continue;
    }
    check(($case['refused'] ?? false) !== true, "$name: accepted");
    if (($case['refused'] ?? false) === true) {
        continue;
    }
    $got = [];
    $names = array_keys($set->models);
    sort($names, SORT_STRING);
    foreach ($names as $m) {
        foreach (Models::KINDS as $kind) {
            $json = Models::canonical($set->schema($m, $kind));
            Schema::compile(json_decode($json, false), '');
            $got[str_replace(':', '.', Models::ref($m, $kind)) . '.json'] = $json;
        }
        $got["stratum.$m.toml"] = $set->stratumToml($m, '20261217_000000_create_' . $set->models[$m]['table']);
    }
    $files = array_values(array_filter(scandir("$dir/expected") ?: [], static fn($f) => $f[0] !== '.'));
    check(count($files) === count($got), "$name: file count");
    foreach ($got as $f => $body) {
        $want = @file_get_contents("$dir/expected/$f");
        check($want === $body, "$name/$f:\n got $body\nwant $want");
    }
}
check($n > 0, 'no case');
foreach (['model:post' => true, 'model:post.create' => true, 'model:post.other' => false, 'model:' => false,
    'schemas/x.json' => false, 'model:Post' => false] as $ref => $ok) {
    check((Models::parseRef($ref) !== null) === $ok, "parseRef $ref");
}
$rbase = __DIR__ . '/../../../spec/conformance/resources';
$rn = 0;
foreach (scandir($rbase) ?: [] as $name) {
    $dir = "$rbase/$name";
    if ($name[0] === '.' || !is_dir($dir)) {
        continue;
    }
    $rn++;
    $case = json_decode((string) file_get_contents("$dir/case.json"), true);
    try {
        $c = \Seha\Gateway\Contract::load($dir);
    } catch (\RuntimeException $e) {
        check(($case['refused'] ?? false) === true, "resources/$name: refused: " . $e->getMessage());
        continue;
    }
    check(($case['refused'] ?? false) !== true, "resources/$name: accepted");
    if (($case['refused'] ?? false) === true) {
        continue;
    }
    $emit = new \Seha\Tools\Emit($dir, $c);
    check($emit->openapi('conformance', '1.0.0') === file_get_contents("$dir/expected/openapi.json"), "resources/$name: openapi.json");
    check($emit->typescript() === file_get_contents("$dir/expected/client.d.ts"), "resources/$name: client.d.ts");
    check(routeTable($c) === file_get_contents("$dir/expected/routes.json"), "resources/$name: routes.json");
}
/** Shared listing of the expanded routes: contract order, empty members left out, keys sorted. */
function routeTable(\Seha\Gateway\Contract $c): string
{
    $rows = [];
    foreach ($c->routes as $r) {
        $row = ['id' => $r->id, 'method' => $r->method, 'path' => $r->path, 'access' => $r->access, 'status' => $r->status];
        foreach (['query' => $r->queryFile, 'input' => $r->inputFile, 'output' => $r->outputFile, 'view' => $r->view, 'redirect' => $r->redirect] as $k => $v) {
            if ($v !== null && $v !== '') {
                $row[$k] = $v;
            }
        }
        if ($r->scopes !== []) {
            $row['scopes'] = array_values($r->scopes);
        }
        if ($r->params !== []) {
            $p = $r->params;
            ksort($p, SORT_STRING);
            $row['params'] = $p;
        }
        ksort($row, SORT_STRING);
        $rows[] = $row;
    }
    return json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}
check($rn > 0, 'no resource case');

// Model and strata agreement: spec/conformance/agree.
$an = 0;
$agreeBase = dirname(__DIR__, 3) . '/spec/conformance/agree';
foreach (scandir($agreeBase) ?: [] as $name) {
    $dir = "$agreeBase/$name";
    if ($name[0] === '.' || !is_dir($dir)) {
        continue;
    }
    $an++;
    $laid = \Seha\Data\Strata::load(\Seha\Data\Db::connect('sqlite', 'sqlite::memory:'), $dir)->strata;
    $got = array_map(static function (array $d): array {
        unset($d['table']);
        return $d;
    }, \Seha\Model\Models::load($dir)->disagreements($laid));
    check($got === json_decode((string) file_get_contents("$dir/expected.json"), true), "agree/$name: " . json_encode($got));
}
check($an > 0, 'no agree case');
echo $fail === 0 ? "ok models ($n cases), resources ($rn cases), agree ($an cases)\n" : "$fail failures\n";
exit($fail === 0 ? 0 : 1);
