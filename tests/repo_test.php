<?php

declare(strict_types=1);

// The repository against the shared cases of spec/conformance/repo, then on SQLite.

require __DIR__ . '/../src/autoload.php';

use Seha\Data\Db;
use Seha\Data\Strata;
use Seha\Model\Models;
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

final class Recorder
{
    /** @var list<array{sql: string, params: list<mixed>}> */
    public array $stmts = [];

    public function select(string $sql, array $params = []): array
    {
        $this->stmts[] = ['sql' => $sql, 'params' => array_values($params)];
        return [];
    }

    public function exec(string $sql, array $params = []): int
    {
        $this->stmts[] = ['sql' => $sql, 'params' => array_values($params)];
        return 1;
    }

    public function insertId(string $sql, array $params = []): int
    {
        $this->stmts[] = ['sql' => $sql, 'params' => array_values($params)];
        return 7;
    }
}

function numbered(string $sql): string
{
    $n = 0;
    return preg_replace_callback('/\?/', static function () use (&$n): string {
        return '$' . ++$n;
    }, $sql);
}

$dir = __DIR__ . '/../../../spec/conformance/repo';
$case = json_decode((string) file_get_contents("$dir/case.json"), true);
$key = hex2bin($case['key_hex']);
$models = Models::load($dir);
foreach (['postgres', 'sqlite'] as $dialect) {
    $want = json_decode((string) file_get_contents("$dir/expected/$dialect.json"), true);
    check(count($want) === count($case['ops']), "$dialect: case count");
    foreach ($case['ops'] as $i => $op) {
        $rec = new Recorder();
        $r = new Repo($models, $op['model'], $rec, $key);
        if (($op['now'] ?? '') !== '') {
            $t = Repo::parseTime($op['now']);
            $r->now = static fn() => $t;
        }
        if (is_string($op['id'] ?? null)) {
            $id = $op['id'];
            $r->newId = static fn() => $id;
        }
        $out = [];
        try {
            switch ($op['op']) {
                case 'find':
                    $r->find($op['id']);
                    break;
                case 'list':
                    $o = $op['options'];
                    $cur = $o['raw_cursor'] ?? '';
                    if (isset($o['cursor'])) {
                        $cur = $out['cursor'] = $r->sign($o['cursor']);
                    }
                    $r->list($o['filter'] ?? [], $o['order'] ?? '', $o['desc'] ?? false, $cur, $o['limit'] ?? 0);
                    break;
                case 'create':
                    $r->create($op['input'], $op['fixed'] ?? []);
                    break;
                case 'update':
                    $r->update($op['id'], $op['input']);
                    break;
                default:
                    $r->delete($op['id']);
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
        foreach ($exp['statements'] as &$s) {
            ksort($s);
        }
        unset($s);
        check($out == $exp && json_encode($out) === json_encode($exp), "$dialect op $i: " . json_encode($out));
    }
}

// SQLite round trip.
$root = sys_get_temp_dir() . '/seha-repo-' . getmypid();
@mkdir("$root/contract/models", 0o755, true);
foreach (['board', 'topic'] as $n) {
    copy("$dir/contract/models/$n.toml", "$root/contract/models/$n.toml");
}
$set = Models::load($root);
foreach (['board', 'topic'] as $i => $n) {
    $sid = "20261217_00000{$i}_create_" . $set->models[$n]['table'];
    @mkdir("$root/data/strata/$sid", 0o755, true);
    file_put_contents("$root/data/strata/$sid/strata.toml", $set->stratumToml($n, $sid));
}
$db = Db::connect('sqlite', "sqlite:$root/t.db");
Strata::load($db, $root)->lay();
$boards = new Repo($set, 'board', $db, str_repeat('k', 32));
$topics = new Repo($set, 'topic', $db, str_repeat('k', 32));
check($boards->create(['name' => 'News']) === ['id' => 1, 'name' => 'News'], 'serial create');
try {
    $boards->create(['name' => 'News']);
    check(false, 'duplicate accepted');
} catch (UnitError $e) {
    check($e->kind === 'resource.conflict', 'duplicate: ' . $e->kind);
}
try {
    $topics->create(['title' => 'x'], ['board_id' => 99]);
    check(false, 'missing board accepted');
} catch (UnitError $e) {
    check($e->kind === 'input.invalid', 'missing board: ' . $e->kind);
}
$base = new DateTimeImmutable('2026-12-17T09:00:00Z');
$ids = [];
foreach (str_split('abcde') as $i => $title) {
    $t = $base->modify('+' . (100 * $i) . ' milliseconds');
    $topics->now = static fn() => $t;
    $row = $topics->create(['title' => $title, 'rank' => $i % 2], ['board_id' => 1]);
    $ids[] = $row['id'];
}
check($row['open'] === true && $row['created_at'] === '2026-12-17T09:00:00.4Z', 'defaults and timestamps: ' . json_encode($row));
$seen = [];
$cur = '';
do {
    [$rows, $cur] = $topics->list(['board_id' => 1], 'rank', false, $cur, 2);
    foreach ($rows as $x) {
        $seen[] = $x['title'];
    }
} while ($cur !== '');
check($seen === ['a', 'c', 'e', 'b', 'd'], 'pages by rank: ' . implode(',', $seen));
[$rows, $cur] = $topics->list([], 'created_at', true, '', 2);
check(array_column($rows, 'title') === ['e', 'd'], 'newest first');
[$rows] = $topics->list([], 'created_at', true, $cur, 2);
check(array_column($rows, 'title') === ['c', 'b'], 'second page');
$t = $base->modify('+1 hour');
$topics->now = static fn() => $t;
check($topics->update($ids[0], ['title' => 'A'])['updated_at'] === '2026-12-17T10:00:00Z', 'update');
check($topics->delete($ids[0]) === ['id' => $ids[0]], 'delete');
try {
    $topics->find($ids[0]);
    check(false, 'deleted row found');
} catch (UnitError $e) {
    check($e->kind === 'resource.not_found', 'not found');
}
$boards->delete(1);
check($topics->list()[0] === [], 'cascade');
array_map('unlink', glob("$root/t.db*") ?: []);

echo $fail === 0 ? "ok repo\n" : "$fail failures\n";
exit($fail === 0 ? 0 : 1);
