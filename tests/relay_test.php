<?php

declare(strict_types=1);

// Shared delegation cases (spec/conformance/routes): PHP gateway, Python unit.

require __DIR__ . '/../src/autoload.php';

use Seha\Gateway\Gateway;
use Seha\Gateway\HttpRequest;
use Seha\Unit\Client;

if (trim((string) shell_exec('command -v python3')) === '') {
    echo "relay: skipped (python3 missing)\n";
    exit(0);
}
$spec = __DIR__ . '/../../../spec/conformance/routes';
$cs = json_decode((string) file_get_contents("$spec/cases.json"), true, 32, JSON_THROW_ON_ERROR);
$fail = 0;
$err = static function (string $m) use (&$fail): void {
    fwrite(STDERR, "relay: $m\n");
    $fail++;
};

function copyTree(string $src, string $dst): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $f) {
        $to = $dst . substr($f->getPathname(), strlen($src));
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0o755, true);
        }
        copy($f->getPathname(), $to);
    }
}

foreach (['', $cs['missing_check']['extra_route']] as $extra) {
    $root = sys_get_temp_dir() . '/r' . bin2hex(random_bytes(4));
    copyTree("$spec/project", $root);
    file_put_contents("$root/contract/routes.toml", $extra, FILE_APPEND);
    mkdir("$root/var/run", 0o700, true);
    $sock = "$root/var/run/{$cs['unit']}.sock";
    putenv('SEHA_UNIT_TOKEN=' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    $env = array_merge(getenv(), ['SEHA_UNIT_SOCKET' => $sock]);
    $p = proc_open(['python3', '-I', __DIR__ . '/../../python/tests/conformance_unit.py'], [], $pipes, null, $env);
    try {
        $gw = Gateway::boot($root, 'test');
        $gw->check();
        $errs = Client::checkUnits($root, [], 'web', 10.0, $gw->routeOwners());
        if ($extra !== '') {
            if (!str_contains(implode("\n", $errs), $cs['missing_check']['error_contains'])) {
                $err('missing operation not refused: ' . implode('; ', $errs));
            }
            continue;
        }
        if ($errs !== []) {
            $err(implode('; ', $errs));
            continue;
        }
        foreach ($cs['cases'] as $c) {
            $body = array_key_exists('body', $c) ? json_encode($c['body']) : '';
            $res = $gw->serve(new HttpRequest($c['method'], $c['path'], ['content-type' => ['application/json']], $body, '127.0.0.1'));
            $out = json_decode($res->body, true);
            if ($res->status !== $c['status']) {
                $err("{$c['name']}: status {$res->status} {$res->body}");
                continue;
            }
            if (array_key_exists('data', $c) && json_encode($out['data'] ?? null) !== json_encode($c['data'])) {
                $err("{$c['name']}: data {$res->body}");
            }
            if (isset($c['kind']) && ($out['error']['kind'] ?? '') !== $c['kind']) {
                $err("{$c['name']}: {$res->body}");
            }
            if (isset($c['page']) && json_encode($out['meta']['page'] ?? null) !== json_encode($c['page'])) {
                $err("{$c['name']}: page {$res->body}");
            }
            if (isset($c['absent']) && str_contains($res->body, $c['absent'])) {
                $err("{$c['name']}: leaked {$c['absent']}");
            }
        }
    } finally {
        proc_terminate($p);
        proc_close($p);
        exec('rm -rf ' . escapeshellarg($root));
    }
}
echo $fail === 0 ? "relay: ok\n" : '';
exit($fail === 0 ? 0 : 1);
