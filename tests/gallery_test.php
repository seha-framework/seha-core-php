<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Seha\Gateway\Contract;
use Seha\I18n;
use Seha\Tools\Cut;

$c = json_decode((string) file_get_contents(__DIR__ . '/../../../spec/conformance/gallery/cases.json'), true, 32, JSON_THROW_ON_ERROR);
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL $what\n");
        $fail++;
    }
};
I18n::setLocale('en');
$root = rtrim((string) (getenv('TMPDIR') ?: sys_get_temp_dir()), '/') . '/seha-gallery-' . bin2hex(random_bytes(6));
mkdir("$root/contract/models", 0o755, true);
mkdir("$root/app/handlers", 0o755, true);
file_put_contents("$root/seha.toml", "[project]\nname = \"demo\"\n[ui]\nkind = \"matcho\"\n");
file_put_contents("$root/contract/routes.toml", '');
foreach ($c['models'] as $name => $body) {
    file_put_contents("$root/contract/models/$name.toml", $body);
}
foreach ($c['order'] as $name) {
    Cut::gallery($root, $name);
}
foreach ([$c['order'][0], 'ghost'] as $bad) {
    try {
        Cut::gallery($root, $bad);
        $check(false, "gallery $bad accepted");
    } catch (\RuntimeException) {
    }
}

$got = [];
foreach (Contract::load($root)->routes as $r) {
    if (!str_starts_with($r->id, 'gallery.') && !str_starts_with($r->id, 'gallery_')) {
        continue;
    }
    $g = ['id' => $r->id, 'method' => $r->method, 'path' => $r->path, 'access' => $r->access];
    if ($r->scopes !== []) {
        $g['scopes'] = $r->scopes;
    }
    if ($r->view !== '') {
        $g['view'] = $r->view;
    }
    if ($r->redirect !== '') {
        $g['redirect'] = $r->redirect;
    }
    $got[] = $g;
}
usort($got, static fn(array $a, array $b): int => strcmp($a['id'], $b['id']));
$check($got === $c['routes'], 'routes: ' . json_encode($got, JSON_UNESCAPED_SLASHES));

$files = [];
foreach (['app/views', 'public'] as $top) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$top", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (preg_match('/\.(matcho|css)$/', $f->getFilename()) === 1) {
            $files[substr($f->getPathname(), strlen($root) + 1)] = (string) file_get_contents($f->getPathname());
        }
    }
}
foreach (glob("$root/contract/schemas/gallery.*.json") as $p) {
    $files['contract/schemas/' . basename($p)] = (string) file_get_contents($p);
}
ksort($files);
$want = $c['files'];
ksort($want);
$check(array_keys($files) === array_keys($want), 'files: ' . implode(', ', array_keys($files)));
foreach ($want as $rel => $body) {
    $check(($files[$rel] ?? null) === $body, "$rel:\n" . ($files[$rel] ?? '(missing)'));
}
foreach (['gallery.sign_in', 'gallery.sign_in_send', 'gallery.home', 'gallery.sign_out'] as $id) {
    $h = require "$root/app/handlers/$id.php";
    $check(($h['op'] ?? '') === $id && is_callable($h['handle'] ?? null), "handler $id");
}
exec('rm -rf ' . escapeshellarg($root));
if ($fail > 0) {
    exit(1);
}
echo "gallery ok\n";
