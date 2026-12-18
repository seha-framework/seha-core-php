<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Seha\Data\Db;
use Seha\Data\Strata;
use Seha\Haul\Cron;
use Seha\Haul\HaulError;
use Seha\Haul\InvalidInput;
use Seha\Haul\Queue;
use Seha\Haul\Scheduler;
use Seha\Haul\Set;
use Seha\Haul\Worker;

$spec = __DIR__ . '/../../../spec/conformance/haul';
$c = json_decode((string) file_get_contents("$spec/cases.json"), true, 32, JSON_THROW_ON_ERROR);
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL $what\n");
        $fail++;
    }
};
$tmp = rtrim((string) (getenv('TMPDIR') ?: sys_get_temp_dir()), '/');
$project = static function (string $jobs, string $shifts = '') use ($spec, $tmp): string {
    $root = $tmp . '/seha-haul-' . bin2hex(random_bytes(6));
    mkdir("$root/contract/jobs", 0o755, true);
    copy("$spec/mail.json", "$root/contract/jobs/mail.json");
    file_put_contents("$root/contract/jobs.toml", $jobs);
    if ($shifts !== '') {
        file_put_contents("$root/contract/shift.toml", $shifts);
    }
    $id = '20261217_120000_create_haul';
    mkdir("$root/data/strata/$id", 0o755, true);
    file_put_contents("$root/data/strata/$id/strata.toml", "id = \"$id\"\n" . Queue::STRATUM);
    return $root;
};
$refused = static function (callable $fn): bool {
    try {
        $fn();
    } catch (HaulError) {
        return true;
    }
    return false;
};
$ts = static fn(string $s): float => (float) (new DateTimeImmutable($s))->getTimestamp();

foreach ($c['bad_jobs'] as $name => $body) {
    $check($refused(fn() => Set::load($project($body))), "job $name accepted");
}
foreach ($c['bad_shifts'] as $name => $body) {
    $check($refused(fn() => Set::load($project($c['jobs'], $body))), "shift $name accepted");
}
$set = Set::load($project($c['jobs'], $c['good_shift']));
$j = $set->jobs['mail.welcome'];
$check([$j->queue, $j->attempts, $j->backoff, $j->timeout] == [$c['job']['queue'], $c['job']['attempts'], (float) $c['job']['backoff_s'], (float) $c['job']['timeout_s']], 'job defaults');
foreach ($c['bad_cron'] as $b) {
    $check($refused(fn() => new Cron($b)), "cron $b accepted");
}
foreach ($c['next'] as $n) {
    $got = (new Cron($n['every']))->next(Set::zone($n['zone']), $ts($n['from']));
    $utc = gmdate('Y-m-d\TH:i:s\Z', $got->getTimestamp());
    $check($utc === $n['next'] && Cron::label($got) === $n['label'], "{$n['every']} {$n['zone']}: $utc " . Cron::label($got));
}
foreach ([[0, '0s'], [0.003, '3ms'], [1.5, '1.5s'], [60, '1m0s'], [3600, '1h0m0s'], [3725, '1h2m5s'], [0.0000015, '1.5µs']] as [$s, $want]) {
    $check(Set::goDuration((float) $s) === $want, "duration $s");
}

// Queue on SQLite.
$root = $project($c['jobs'], "[[shift]]\nname = \"mail.digest\"\nevery = \"*/10 * * * *\"\nzone = \"UTC\"\njob = \"mail.welcome\"\ninput = { to = \"digest@b.c\" }\n");
$db = Db::connect('sqlite', "sqlite:$root/h.sqlite");
Strata::load($db, $root)->lay('', false);
$clock = $ts('2026-12-17T10:00:00Z');
$q = new Queue($db, Set::load($root), static function () use (&$clock): float {
    return $clock;
});
$log = fopen('php://memory', 'w+');
$logged = static function () use ($log): string {
    rewind($log);
    return (string) stream_get_contents($log);
};
$status = static fn(): array => array_map(static fn($r) => [$r['status'], (int) $r['attempts']], $db->select('SELECT "status", "attempts" FROM "seha_haul"'));
$worker = static function (callable $fn) use ($q, $log): Worker {
    $w = new Worker($q, [], $log);
    $w->handle('mail.welcome', $fn);
    return $w;
};
$check((static function () use ($q) {
    try {
        $q->send('mail.welcome', ['to' => 'nope']);
    } catch (InvalidInput) {
        return true;
    }
    return false;
})(), 'invalid input refused');
$check($refused(fn() => $q->send('mail.nope', ['to' => 'a@b.c'])), 'unknown job refused');
$seen = [];
$w = $worker(function (array $in) use (&$seen): void {
    $seen[] = $in;
});
$q->send('mail.welcome', ['to' => 'a@b.c', 'n' => 2]);
$q->send('mail.welcome', ['to' => 'later@b.c'], 120);
$check($w->runOnce() === 1 && $seen === [['n' => 2, 'to' => 'a@b.c']], 'due job runs');
$clock += 121;
$check($w->runOnce() === 1 && $status() === [], 'delayed job runs later');
$w = $worker(static function (): void {
    throw new RuntimeException('smtp down');
});
$q->send('mail.welcome', ['to' => 'a@b.c']);
$w->runOnce();
$check($status() === [['ready', 1]] && str_contains($logged(), 'retry in 1m0s: smtp down'), 'retry with backoff');
$clock += 59;
$check($w->runOnce() === 0, 'not before backoff');
$clock += 2;
$w->runOnce();
$check($status() === [['failed', 2]] && count($q->failed()) === 1, 'failed after attempts');
$check($q->retry() === 1 && $status() === [['ready', 0]], 'retry all');
$db->exec('DELETE FROM "seha_haul"');
$check($refused(fn() => (new Worker($q, [], $log))->runOnce()), 'no handler refused');
try {
    $db->transaction(function (Db $tx) use ($q): void {
        $q->send('mail.welcome', ['to' => 'a@b.c'], 0.0, $tx);
        throw new RuntimeException('rollback');
    });
} catch (RuntimeException) {
}
$check($status() === [], 'job rolled back with its transaction');
$q->send('mail.welcome', ['to' => 'a@b.c']);
$w = $worker(static fn() => null);
$check(count($w->claim(1)) === 1, 'claim');
$clock += 36;
$w->reap();
$check($status() === [['ready', 1]], 'reap stopped worker');
$db->exec('DELETE FROM "seha_haul"');
$a = new Scheduler($q, $log);
$b = new Scheduler($q, $log);
$check($a->tick() + $b->tick() === 0, 'first tick sends nothing');
$clock += 600;
$check($a->tick() + $b->tick() === 1 && $status() === [['ready', 0]], 'slot sent once');
$check(str_contains($logged(), 'shift: mail.digest sent mail.welcome for 2026-12-17 10:10 UTC'), 'shift log');

echo $fail === 0 ? "haul: ok\n" : '';
exit($fail === 0 ? 0 : 1);
