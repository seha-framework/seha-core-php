<?php

declare(strict_types=1);

// Checks for the data layer, handler loading and log masking; exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

use Seha\Data\Db;
use Seha\Log\Logger;
use Seha\Unit\Server;

$fail = 0;
function check(bool $ok, string $what): void
{
    global $fail;
    if (!$ok) {
        $fail++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}
function throws(callable $fn): bool
{
    try {
        $fn();
    } catch (\Throwable) {
        return true;
    }
    return false;
}

$db = Db::connect('sqlite', 'sqlite::memory:');
$db->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, title TEXT NOT NULL, owner TEXT)');
$notes = $db->table('notes', ['id', 'title', 'owner']);

check($notes->insert(['title' => "Robert'); DROP TABLE notes;--", 'owner' => 'a']) === 1, 'insert');
$notes->insert(['title' => 'b', 'owner' => 'a']);
$notes->insert(['title' => 'c', 'owner' => 'z']);
check($notes->count() === 3, 'count');
check($notes->where('owner', 'a')->count() === 2, 'where');
check($notes->first()['title'] === "Robert'); DROP TABLE notes;--", 'value stored as data');
check(count($notes->where('id', [1, 3], 'in')->get()) === 2, 'in');
check($notes->orderBy('id', 'desc')->first()['title'] === 'c', 'order');
check($notes->where('owner', 'z')->update(['title' => 'C']) === 1, 'update');
check($db->first('SELECT title FROM notes WHERE id = ?', [3])['title'] === 'C', 'raw select with param');

check(throws(fn() => $notes->update(['title' => 'x'])), 'update without where refused');
check(throws(fn() => $notes->delete()), 'delete without where refused');
check(throws(fn() => $notes->where('secret', 1)->get()), 'undeclared column refused');
check(throws(fn() => $notes->orderBy('id; drop')), 'bad identifier refused');
check(throws(fn() => $notes->where('id', 1, 'like')), 'operator refused');
check(throws(fn() => $notes->where('id', [], 'in')), 'empty IN refused');
check(throws(fn() => $notes->limit(5000)), 'limit bound');
check(throws(fn() => $db->select("SELECT * FROM notes WHERE title = 'b'")), 'quoted literal refused');
check(throws(fn() => $db->select('SELECT 1; DROP TABLE notes')), 'second statement refused');
check(throws(fn() => $db->select('SELECT 1 -- x')), 'comment refused');
check(throws(fn() => $db->select('SELECT ?', [[1]])), 'array parameter refused');

// Transactions and savepoints.
check(throws(fn() => $db->transaction(function (Db $d) use ($notes) {
    $notes->insert(['title' => 'tx']);
    throw new RuntimeException('boom');
})), 'transaction rethrows');
check($notes->where('title', 'tx')->count() === 0, 'rollback');
$db->transaction(function (Db $d) use ($notes) {
    $notes->insert(['title' => 'outer']);
    try {
        $d->transaction(function () use ($notes) {
            $notes->insert(['title' => 'inner']);
            throw new RuntimeException('inner');
        });
    } catch (RuntimeException) {
    }
});
check($notes->where('title', 'outer')->count() === 1 && $notes->where('title', 'inner')->count() === 0, 'savepoint');
check($notes->where('id', 1)->delete() === 1, 'delete');

// Handler files.
$tmp = sys_get_temp_dir() . '/seha-php-' . bin2hex(random_bytes(4));
mkdir("$tmp/handlers", 0700, true);
mkdir("$tmp/contract/schemas", 0700, true);
file_put_contents("$tmp/contract/schemas/notes.create.in.json", '{"type":"object","additionalProperties":false,"properties":{"title":{"type":"string","maxLength":5}}}');
file_put_contents("$tmp/handlers/notes.create.php", "<?php return ['op' => 'notes.create', 'input' => 'schemas/notes.create.in.json', 'handle' => fn(\$r) => []];");
file_put_contents("$tmp/handlers/notes.list.php", "<?php return ['op' => 'notes.list', 'input' => null, 'handle' => fn(\$r) => []];");
$srv = new Server(str_repeat('k', 32));
$srv->loadHandlers("$tmp/handlers", "$tmp/contract");
check($srv->operations() === ['notes.create', 'notes.list'], 'handlers loaded');
file_put_contents("$tmp/handlers/z.php", "<?php return ['op' => 'x.y', 'input' => 'schemas/../../etc.json', 'handle' => fn(\$r) => []];");
check(throws(fn() => (new Server(str_repeat('k', 32)))->loadHandlers("$tmp/handlers", "$tmp/contract")), 'schema path escape refused');
file_put_contents("$tmp/handlers/z.php", "<?php return ['op' => 'notes.list', 'handle' => fn(\$r) => []];");
check(throws(fn() => (new Server(str_repeat('k', 32)))->loadHandlers("$tmp/handlers", "$tmp/contract")), 'duplicate op refused');
array_map('unlink', glob("$tmp/handlers/*") ?: []);
unlink("$tmp/contract/schemas/notes.create.in.json");
rmdir("$tmp/contract/schemas");
rmdir("$tmp/contract");
rmdir("$tmp/handlers");
rmdir($tmp);

// Log masking.
$mem = fopen('php://memory', 'w+');
(new Logger('info', $mem))->info('login', ['email' => 'a@b', 'password' => 'hunter2', 'nested' => ['api_key' => 'k', 'n' => 1]]);
rewind($mem);
$line = stream_get_contents($mem);
check(!str_contains($line, 'hunter2') && !str_contains($line, '"k"') && str_contains($line, 'a@b'), 'log masking: ' . $line);

if ($fail > 0) {
    fwrite(STDERR, "$fail failure(s)\n");
    exit(1);
}
echo "data_test: ok\n";
