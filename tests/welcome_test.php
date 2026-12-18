<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Seha\Gateway\Welcome;

$cases = glob(__DIR__ . '/../../../spec/conformance/welcome/*', GLOB_ONLYDIR) ?: [];
if ($cases === []) {
    fwrite(STDERR, "no welcome case\n");
    exit(1);
}
$fail = 0;
foreach ($cases as $dir) {
    $c = json_decode((string) file_get_contents("$dir/case.json"), true, 16, JSON_THROW_ON_ERROR);
    $got = Welcome::page($c['accept_language'], $c['project'], $c['addr'], $c['core'], $c['core_id'],
        $c['min_length'], $c['login'], $c['signup'], $c['routes']);
    if ($got !== file_get_contents("$dir/expected.html")) {
        fwrite(STDERR, basename($dir) . ": page differs\n");
        $fail++;
    }
    if (Welcome::csp() !== $c['csp']) {
        fwrite(STDERR, basename($dir) . ": csp differs\n");
        $fail++;
    }
}
echo $fail === 0 ? "welcome: ok (" . count($cases) . " cases)\n" : '';
exit($fail === 0 ? 0 : 1);
