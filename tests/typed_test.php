<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Seha\Model\Models;
use Seha\Model\Typed;

$c = json_decode((string) file_get_contents(__DIR__ . '/../../../spec/conformance/typed/cases.json'), true, 32, JSON_THROW_ON_ERROR);
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL $what\n");
        $fail++;
    }
};
$root = rtrim((string) (getenv('TMPDIR') ?: sys_get_temp_dir()), '/') . '/seha-typed-' . bin2hex(random_bytes(6));
mkdir("$root/contract/models", 0o755, true);
file_put_contents("$root/seha.toml", "[project]\nname = \"demo\"\nlang = \"php\"\n");
file_put_contents("$root/contract/account.toml", $c['account']);
foreach ($c['models'] as $name => $body) {
    file_put_contents("$root/contract/models/$name.toml", $body);
}
$set = Models::load($root);
$php = ['string' => 'string', 'int' => 'int', 'bool' => 'bool', 'time' => 'DateTimeImmutable'];
foreach ($c['want'] as $name => $want) {
    $check(Typed::digest($root, $name) === $want['digest'], "$name digest");
    $check(Typed::shape($set, $name) === $want['shape'], "$name shape: " . json_encode(Typed::shape($set, $name)));
    $src = Typed::source($set, $name, $want['digest']);
    $check(Typed::sourceDigest($src) === $want['digest'], "$name digest line");
    $file = "$root/$name.gen.php";
    file_put_contents($file, $src);
    require $file;
    $r = new ReflectionClass('App\\Models\\' . $want['shape']['type']);
    $check($r->getConstant('TABLE') === $want['shape']['table'], "$name TABLE");
    $params = [];
    foreach ($r->getConstructor()->getParameters() as $p) {
        $params[$p->getName()] = $p;
    }
    $check(count($params) === count($want['shape']['fields']) + count($want['shape']['relations']), "$name field count");
    foreach ($want['shape']['relations'] as $rel) {
        $p = $params[$rel['name']] ?? null;
        $check($p !== null && $p->isOptional() && $p->getType()->allowsNull(), "$name.{$rel['name']} relation");
        $check($p === null || $p->getType()->getName() === ($rel['many'] ? 'array' : 'App\\Models\\' . $rel['type']), "$name.{$rel['name']} relation type");
    }
    foreach ($want['shape']['seams'] as $s) {
        $m = $r->getMethod('seam' . Typed::typeName($s['name']));
        $check(array_map(static fn($p) => $p->getName(), $m->getParameters()) === array_column($s['params'], 'name'), "$name seam {$s['name']}");
    }
    foreach ($want['shape']['fields'] as $f) {
        $p = $params[$f['name']] ?? null;
        if ($p === null) {
            $check(false, "$name.{$f['name']} missing");
            continue;
        }
        $t = $p->getType();
        $check($t instanceof ReflectionNamedType && $t->getName() === $php[$f['kind']] && $t->allowsNull() === $f['optional'],
            "$name.{$f['name']} type " . $t);
        $check($p->isOptional() === $f['optional'], "$name.{$f['name']} optional");
        $check(($p->getAttributes(SensitiveParameter::class) !== []) === $f['hidden'], "$name.{$f['name']} hidden");
        $check(in_array($f['name'], $r->getConstant('HIDDEN'), true) === $f['hidden'], "$name.{$f['name']} HIDDEN");
    }
}
$check(Typed::stale($root, $set) === ['app/models/author.php', 'app/models/blog_post.php'], 'stale before');
foreach (array_keys($set->models) as $name) {
    Typed::write($root, $set, $name);
}
$check(Typed::stale($root, $set) === [], 'stale after write');
file_put_contents("$root/contract/models/author.toml", "\n", FILE_APPEND);
$check(Typed::stale($root, $set) === ['app/models/author.php'], 'stale after edit');
exec('rm -rf ' . escapeshellarg($root));
if ($fail > 0) {
    exit(1);
}
echo "typed ok\n";
