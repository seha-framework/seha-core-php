<?php

declare(strict_types=1);

// Relations and named filters against the shared cases of spec/conformance/vein.

require __DIR__ . '/../src/autoload.php';

use Seha\Model\Models;
use Seha\Model\ModelError;
use Seha\Model\Repo;
use Seha\Unit\UnitError;

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

final class VeinRecorder
{
    /** @var list<array{sql: string, params: list<mixed>}> */
    public array $stmts = [];

    public function select(string $sql, array $params = []): array
    {
        $this->stmts[] = ['params' => array_values($params), 'sql' => $sql];
        return [];
    }
}

function numbered(string $sql): string
{
    $n = 0;
    return preg_replace_callback('/\?/', static function () use (&$n): string {
        return '$' . ++$n;
    }, $sql);
}

$dir = __DIR__ . '/../../../spec/conformance/vein';
$case = json_decode((string) file_get_contents("$dir/case.json"), true);
$key = hex2bin($case['key_hex']);
$models = Models::load($dir);
foreach (['postgres', 'sqlite', 'mysql'] as $dialect) {
    $want = json_decode((string) file_get_contents("$dir/expected/$dialect.json"), true);
    check(count($want) === count($case['ops']), "$dialect: case count");
    foreach ($case['ops'] as $i => $op) {
        $rec = new VeinRecorder();
        $r = new Repo($models, $op['model'], $rec, $key);
        $out = [];
        try {
            if ($op['op'] === 'load') {
                $rows = $op['rows'];
                $r->load($rows, $op['with']);
            } else {
                $o = $op['options'];
                $r->list($o['filter'] ?? [], $o['order'] ?? '', false, '', 0, $o['with'] ?? [], $o['seams'] ?? [], $o['args'] ?? []);
            }
        } catch (UnitError $e) {
            $out['error'] = $e->kind;
            if ($e->fields !== []) {
                $out['field'] = $e->fields[0]['path'] . ':' . $e->fields[0]['rule'];
            }
        }
        $out['statements'] = array_map(static fn($s) => ['params' => $s['params'],
            'sql' => $dialect === 'postgres' ? numbered($s['sql']) : $s['sql']], $rec->stmts);
        $exp = $want[$i];
        ksort($out);
        ksort($exp);
        check($out == $exp && json_encode($out) === json_encode($exp), "$dialect op $i: " . json_encode($out) . "\n   want " . json_encode($exp));
    }
}

// Declarations refused when the models load.
$base = "model = \"post\"\ntable = \"posts\"\nkey = \"serial\"\norder = [\"rank\"]\n\n[[field]]\nname = \"rank\"\ntype = \"int\"\nmin = 0\nmax = 9\nrequired = true\n\n[[field]]\nname = \"title\"\ntype = \"string\"\nlength = 40\nrequired = true\n\n[[field]]\nname = \"token\"\ntype = \"string\"\nlength = 40\nsecret = true\n";
$cases = [
    "[[seam]]\nname = \"s\"\nwhere = [{ field = \"rank\", like = \"1\" }]\n" => 'unknown operator',
    "[[seam]]\nname = \"s\"\nwhere = [{ field = \"rank\", eq = 1, ne = 2 }]\n" => 'exactly one operator',
    "[[seam]]\nname = \"s\"\nwhere = [{ field = \"token\", eq = \"x\" }]\n" => 'non-secret',
    "[[seam]]\nname = \"s\"\nwhere = [{ field = \"rank\", eq = 10 }]\n" => 'does not match',
    "[[seam]]\nname = \"s\"\nwhere = [{ field = \"rank\", eq = \"\$p\" }, { field = \"title\", eq = \"\$p\" }]\n" => 'two types',
    "[[seam]]\nname = \"s\"\nwhere = []\n" => 'must not be empty',
    "[[has]]\nname = \"rank\"\nmodel = \"post\"\nby = \"x\"\n" => 'invalid name',
    "[[has]]\nname = \"kids\"\nmodel = \"nope\"\nby = \"x\"\n" => 'unknown model',
    "[[has]]\nname = \"kids\"\nmodel = \"post\"\nby = \"title\"\n" => 'must be a ref field',
    "[[has]]\nname = \"kids\"\nmodel = \"post\"\nby = \"x\"\nlimit = 101\n" => 'between 1 and 100',
];
foreach ($cases as $extra => $want) {
    $root = sys_get_temp_dir() . '/seha-vein-' . getmypid() . '-' . md5($extra);
    @mkdir("$root/contract/models", 0o755, true);
    file_put_contents("$root/contract/models/post.toml", "$base\n$extra");
    try {
        Models::load($root);
        check(false, "accepted: $extra");
    } catch (ModelError $e) {
        check(str_contains($e->getMessage(), $want), "$want: " . $e->getMessage());
    }
}

// Derived schemas.
check(Models::parseRef('model:topic.list+board') === ['topic', 'list+board'], 'parseRef list+board');
check(Models::parseRef('model:topic+b+a') === null && Models::parseRef('model:topic.create+board') === null, 'parseRef refusals');
$s = $models->schema('board', 'list+topics');
$rel = $s['properties']->items['items']['properties']->topics;
check($rel['maxItems'] === 2 && $s['$id'] === 'model:board.list+topics', 'list+topics schema');
$q = $models->schema('topic', 'query+ranked');
check($q['required'] === ['min'] && isset($q['properties']->min), 'query+ranked schema');
foreach (['query+picked', '+nope'] as $k) {
    try {
        $models->schema('topic', $k);
        check(false, "$k accepted");
    } catch (ModelError) {
    }
}

if ($fail > 0) {
    exit(1);
}
$root = sys_get_temp_dir() . '/seha-cut-account-' . getmypid();
@mkdir("$root/contract", 0o777, true);
$now = DateTimeImmutable::createFromFormat('Ymd_His', '20261218_102121', new DateTimeZone('UTC'));
$files = \Seha\Tools\Cut::account($root, ['display_name:string:60:public'], $now);
check(file_get_contents("$root/{$files[0]}") === "# Columns added to the account; public = true lets a relation show them.\n\n[[field]]\nname = \"display_name\"\ntype = \"string\"\nlength = 60\npublic = true\n", 'cut account: toml');
check(file_get_contents("$root/{$files[1]}") === "# Generated by lode cut account from contract/account.toml.\nid          = \"20261218_102121_account_columns\"\ndescription = \"Account columns\"\nreversible  = true\n\n[[op]]\nadd_column = \"accounts\"\ncolumn = { name = \"display_name\", type = \"string\", length = 60, nullable = true }\n", 'cut account: stratum');
try {
    \Seha\Tools\Cut::account($root, ['email:string:60'], $now->modify('+1 second'));
    check(false, 'cut account: reserved name accepted');
} catch (Throwable) {
}
check(!is_dir("$root/data/strata/20261218_102122_account_columns"), 'cut account: undo');
exec('rm -rf ' . escapeshellarg($root));
echo "vein: ok\n";
