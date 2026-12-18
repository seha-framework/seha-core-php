<?php

declare(strict_types=1);

// Unit used by the Go conformance suite (cores/go/unit/conformance_test.go).

require __DIR__ . '/../src/autoload.php';

use Seha\Schema\Schema;
use Seha\Unit\Request;
use Seha\Unit\Server;
use Seha\Unit\UnitError;

$unit = new Server(Server::tokenFromEnv());
$unit->handle('notes.show', fn(Request $r): array => ['id' => $r->params['id'] ?? '', 'sub' => $r->subject]);
$unit->handle('notes.fail', function (Request $r): never {
    throw new UnitError('resource.not_found', 'no note');
});
$unit->handle('notes.bug', function (Request $r): never {
    throw new RuntimeException('db password=hunter2');
});
$unit->handle('notes.create', fn(Request $r): array => ['title' => $r->input['title']], Schema::compile(json_decode(
    '{"type":"object","additionalProperties":false,"required":["title"],"properties":{"title":{"type":"string","maxLength":5}}}'
), ''));
$unit->handle('notes.slow', function (Request $r): int {
    usleep(300000);
    return 1;
});
$unit->handle('notes.empty', fn(Request $r): array => []);
$unit->handle('notes.paged', function (Request $r): array {
    $r->paginate('abc.def', 10);
    return ['items' => []];
});
$unit->serve((string) getenv('SEHA_UNIT_SOCKET'));
