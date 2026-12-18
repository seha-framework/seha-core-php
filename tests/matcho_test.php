<?php

declare(strict_types=1);

// Runs the view cases shared by every core (spec/conformance/views); exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

use Seha\Matcho\MatchoError;
use Seha\Matcho\Set;
use Seha\Schema\Schema;
use Seha\Unit\StrictJson;

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

function runCase(string $dir): ?string
{
    $meta = json_decode((string) file_get_contents("$dir/case.json"), true, 8, JSON_THROW_ON_ERROR);
    $fails = $meta['fails'] ?? '';
    try {
        $set = Set::load("$dir/views", \Seha\Model\Models::load($dir));
    } catch (MatchoError $e) {
        return $fails === 'compile' ? null : 'compile: ' . $e->getMessage();
    }
    if ($fails === 'compile') {
        return 'compiled, want a refusal';
    }
    $load = static fn(?string $name): ?Schema => ($name ?? '') === '' ? null : Schema::fromFile("$dir/$name");
    if (($meta['output'] ?? '') !== '' || ($meta['input'] ?? '') !== '') {
        try {
            $set->check($meta['view'], [['output' => $load($meta['output'] ?? null), 'input' => $load($meta['input'] ?? null)]]);
            if ($fails === 'check') {
                return 'check passed, want a refusal';
            }
        } catch (MatchoError $e) {
            return $fails === 'check' ? null : 'check: ' . $e->getMessage();
        }
    }
    [$ok, $data] = StrictJson::decodeObjects((string) file_get_contents("$dir/data.json"), 64);
    if (!$ok || !$data instanceof stdClass) {
        return 'data.json';
    }
    try {
        $got = $set->render($meta['view'], $data, $meta['csrf']);
    } catch (MatchoError $e) {
        return $fails === 'render' ? null : 'render: ' . $e->getMessage();
    }
    if ($fails === 'render') {
        return "rendered, want an error:\n$got";
    }
    $want = (string) file_get_contents("$dir/expected.html");
    return $got === $want ? null : "got:\n$got\nwant:\n$want";
}

$root = dirname(__DIR__, 3) . '/spec/conformance/views';
$cases = array_values(array_filter(scandir($root) ?: [], static fn($n) => $n[0] !== '.' && is_dir("$root/$n")));
check($cases !== [], 'cases found');
foreach ($cases as $c) {
    $err = runCase("$root/$c");
    check($err === null, "$c: $err");
}

// Numbers as Go's encoding/json writes them.
foreach ([[1.5, '1.5'], [1e21, '1e+21'], [1e20, '100000000000000000000'], [1e-7, '1e-7'], [0.000001, '0.000001'],
    [-2.5e-9, '-2.5e-9'], [123456789.125, '123456789.125'], [0.1 + 0.2, '0.30000000000000004'], [3.0, '3'],
    [-0.0, '-0'], [1.7976931348623157e308, '1.7976931348623157e+308'], [5e-324, '5e-324']] as [$f, $want]) {
    check(Set::formatFloat($f) === $want, "formatFloat($want): " . Set::formatFloat($f));
}

// A view file larger than 256 KiB and a symbolic link are refused.
$tmp = sys_get_temp_dir() . '/seha-matcho-' . bin2hex(random_bytes(4));
mkdir("$tmp/views/parts", 0o755, true);
file_put_contents("$tmp/views/page.matcho", str_repeat('a', (256 << 10) + 1));
try {
    Set::load("$tmp/views");
    check(false, 'large file refused');
} catch (MatchoError) {
}
file_put_contents("$tmp/views/page.matcho", '<p>x</p>');
symlink("$tmp/views/page.matcho", "$tmp/views/parts/link.matcho");
try {
    Set::load("$tmp/views");
    check(false, 'symbolic link refused');
} catch (MatchoError) {
}
unlink("$tmp/views/parts/link.matcho");
check(Set::load("$tmp/views")->render('page', [], '') === '<p>x</p>', 'plain page');
check(!Set::compile(['page' => '<p>x</p>'])->forms('page') && Set::compile(['page' => '<form method="post"></form>'])->forms('page'), 'forms');
unlink("$tmp/views/page.matcho");
rmdir("$tmp/views/parts");
rmdir("$tmp/views");
rmdir($tmp);

echo $fail === 0 ? "matcho: ok (" . count($cases) . " shared cases)\n" : "matcho: $fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
