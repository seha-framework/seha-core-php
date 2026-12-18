<?php

declare(strict_types=1);

// contract:emit, cut and assay on a copy of examples/forum; exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

use Seha\Gateway\Contract;
use Seha\Tools\Assay;
use Seha\Tools\Cut;
use Seha\Tools\Emit;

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
        if ($n !== '.' && $n !== '..') {
            is_dir("$from/$n") ? copyTree("$from/$n", "$to/$n") : copy("$from/$n", "$to/$n");
        }
    }
}

function removeTree(string $dir): void
{
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

$src = dirname(__DIR__, 3) . '/examples/forum';
$root = sys_get_temp_dir() . '/seha-tools-' . bin2hex(random_bytes(4));
foreach (['config', 'contract', 'data'] as $d) {
    copyTree("$src/$d", "$root/$d");
}
copy("$src/seha.toml", "$root/seha.toml");

// The emitted files of the example are written by the Go core.
$e = new Emit($root, Contract::load($root));
$m = Seha\Gateway\Toml::file("$root/seha.toml");
check($e->openapi($m['project']['name'], $m['project']['version'] ?? '0.1.0') === file_get_contents("$src/contract/emitted/openapi.json"), 'openapi.json identical to the Go output');
check($e->typescript() === file_get_contents("$src/contract/emitted/client.d.ts"), 'client.d.ts identical to the Go output');

$before = file_get_contents("$root/contract/routes.toml");
$files = Cut::route($root, ['id' => 'notes.create', 'method' => 'post', 'path' => '/v1/notes', 'access' => 'session']);
check(in_array('app/handlers/notes.create.php', $files, true) && isset(Contract::load($root)->routes['notes.create']), 'cut route');
$h = require "$root/app/handlers/notes.create.php";
check($h['op'] === 'notes.create' && $h['input'] === 'schemas/notes.create.in.json', 'cut handler shape');
$after = file_get_contents("$root/contract/routes.toml");
try {
    Cut::route($root, ['id' => 'notes.read', 'method' => 'GET', 'path' => '/v1/notes/{id}', 'access' => 'public', 'reason' => 'court']);
    check(false, 'invalid route refused');
} catch (RuntimeException) {
}
check(file_get_contents("$root/contract/routes.toml") === $after && !file_exists("$root/contract/schemas/notes.read.out.json"), 'failed cut undone');
check($before !== $after, 'routes.toml extended');

file_put_contents("$root/app/handlers/leak.php", "<?php\n\$db->query(\"SELECT * FROM t WHERE id = \$id\");\n\$api_key = 'Zk3p9QwX7tLm2Rv8';\n");
$f = Assay::run($root);
$has = static fn(string $c, string $file) => array_filter($f, static fn($x) => $x['control'] === $c && $x['file'] === $file) !== [];
check($has('sql', 'app/handlers/leak.php'), 'assay: raw SQL');
check($has('secrets', 'app/handlers/leak.php'), 'assay: secret in clear');
check(!$has('routes', 'contract/routes.toml'), 'assay: contract ok');

removeTree($root);
echo $fail === 0 ? "ok tools\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
