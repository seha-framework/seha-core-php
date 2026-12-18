<?php

declare(strict_types=1);

// Self-contained checks for the PHP schema validator; exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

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
function rules(?array $errs): string
{
    return $errs === null ? 'ok' : implode(',', array_map(fn($e) => $e['path'] . ':' . $e['rule'], $errs));
}

$s = Schema::compile(json_decode('{"type":"object","additionalProperties":false,"required":["title"],
  "properties":{"title":{"type":"string","minLength":1,"maxLength":5},
  "id":{"type":"string","format":"uuid"},"n":{"type":"integer","minimum":1,"maximum":10},
  "tags":{"type":"array","items":{"type":"string","enum":["a","b"]},"maxItems":2}}}'), '');

$cases = [
    '{"title":"abc"}' => 'ok',
    '{"title":"abc","role":"admin"}' => '/role:unknown_field',
    '{}' => '/title:required',
    '{"title":"abcdef"}' => '/title:maxLength',
    '{"title":"a\u0001"}' => '/title:control_char',
    '{"title":"a","id":"not-a-uuid"}' => '/id:format',
    '{"title":"a","n":0}' => '/n:minimum',
    '{"title":"a","n":1.5}' => '/n:type',
    '{"title":"a","n":9007199254740993}' => '/n:range',
    '{"title":"a","tags":["a","c"]}' => '/tags/1:enum',
    '{"title":"a","tags":["a","b","a"]}' => '/tags:maxItems',
    '{"title":123}' => '/title:type',
    '[]' => ':type',
];
foreach ($cases as $json => $want) {
    [, $errs] = $s->validate(json_decode($json, false, 64, JSON_BIGINT_AS_STRING) ?? json_decode($json));
    check(rules($errs) === $want, "$json: got " . rules($errs) . ", want $want");
}

[$out] = $s->validate(json_decode('{"title":"é"}'));
check($out->title === "\u{e9}", 'NFC normalization');

foreach ([
    '{"type":"string"}' => 'strings require maxLength',
    '{"type":"object","properties":{}}' => 'additionalProperties',
    '{"type":"array","items":{"type":"null"}}' => 'maxItems',
    '{"type":"string","maxLength":3,"oneOf":[]}' => 'unknown keyword',
    '{"maxLength":3}' => 'type is required',
] as $doc => $msg) {
    try {
        Schema::compile(json_decode($doc), '');
        check(false, "compiled: $doc");
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), $msg), "$doc: " . $e->getMessage());
    }
}

echo $fail === 0 ? "ok schema\n" : "$fail failure(s)\n";
exit($fail === 0 ? 0 : 1);
