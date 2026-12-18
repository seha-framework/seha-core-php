<?php

declare(strict_types=1);

// MySQL / MariaDB: URL checks always; live checks when SEHA_TEST_MYSQL_URL is set
// (for example mysql://root@127.0.0.1:3306/seha_test). Exits non-zero on failure.

require __DIR__ . '/../src/autoload.php';

use Seha\Data\Db;
use Seha\Data\Strata;

$failed = 0;
function check(bool $ok, string $what): void
{
    global $failed;
    if (!$ok) {
        $failed++;
        fwrite(STDERR, "FAIL $what\n");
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

[$dsn, $user, , $name] = Db::mysqlDsn('mysql://app:secret@db.local:3307/shop');
check($dsn === 'mysql:host=db.local;port=3307;charset=utf8mb4' && $user === 'app' && $name === 'shop', 'dsn');
[$dsn] = Db::mysqlDsn('mysql://root@localhost/shop?socket=/tmp/mysql.sock');
check($dsn === 'mysql:unix_socket=/tmp/mysql.sock;charset=utf8mb4', 'socket dsn');
check(throws(fn() => Db::mysqlDsn('mysql://root@localhost/shop?ssl=false')), 'unknown parameter refused');
check(throws(fn() => Db::mysqlDsn('mysql://root@localhost/Shop-1')), 'database name refused');
check(throws(fn() => Db::mysqlDsn('postgres://root@localhost/shop')), 'scheme refused');
check(throws(fn() => Db::createDatabase('postgres', 'postgres://x@y/z')), 'db:create on postgres refused');

$url = (string) getenv('SEHA_TEST_MYSQL_URL');
if ($url === '') {
    echo $failed === 0 ? "mysql: ok (live checks skipped: SEHA_TEST_MYSQL_URL unset)\n" : '';
    exit($failed === 0 ? 0 : 1);
}

Db::createDatabase('mysql', $url);
check(Db::createDatabase('mysql', $url) === false, 'db:create twice reports present');
$db = Db::connect('mysql', $url);
check(!$db->transactionalDdl() && $db->lockRows(), 'mysql capabilities');
$pdo = $db->raw();
foreach (['php_items', 'seha_strata'] as $t) {
    $pdo->exec("DROP TABLE IF EXISTS \"$t\"");
}

$root = sys_get_temp_dir() . '/seha-mysql-' . bin2hex(random_bytes(4));
mkdir("$root/data/strata/20261217_000000_items", 0o700, true);
file_put_contents("$root/data/strata/20261217_000000_items/strata.toml", <<<'TOML'
id = "20261217_000000_items"
reversible = true

[[op]]
create_table = "php_items"
columns = [
  { name = "id", type = "uuid", primary = true },
  { name = "title", type = "string", length = 120 },
  { name = "body", type = "text", nullable = true },
  { name = "qty", type = "integer", default = 0 },
  { name = "big", type = "bigint", nullable = true },
  { name = "done", type = "boolean", default = false },
  { name = "meta", type = "json", nullable = true },
  { name = "created_at", type = "timestamp", default = "now" },
]
TOML);

$e = Strata::load($db, $root);
$steps = $e->lay();
check(count($steps) === 1, 'lay');
$cols = [];
foreach ($pdo->query("SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'php_items'") as $r) {
    $cols[$r['COLUMN_NAME']] = $r['COLUMN_TYPE'];
}
check(($cols['id'] ?? '') === 'char(36)' && ($cols['title'] ?? '') === 'varchar(120)' && ($cols['created_at'] ?? '') === 'datetime(6)'
    && ($cols['body'] ?? '') === 'longtext' && ($cols['done'] ?? '') === 'tinyint(1)', 'column types ' . json_encode($cols));
$engine = $pdo->query("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'php_items'")->fetch();
check($engine['ENGINE'] === 'InnoDB' && $engine['TABLE_COLLATION'] === 'utf8mb4_bin', 'table options');

$items = $db->table('php_items', ['id', 'title', 'qty', 'done']);
$items->insert(['id' => '01a2840c-02e3-761a-8b72-510b64ce1610', 'title' => 'Abc', 'done' => true]);
check($items->where('title', 'abc')->count() === 0, 'binary collation: comparisons are exact');
check((bool) $items->where('title', 'Abc')->first()['done'] === true, 'boolean stored');
check(throws(fn() => $items->insert(['id' => '01a2840c-02e3-761a-8b72-510b64ce1611', 'title' => str_repeat('x', 121)])), 'strict mode refuses truncation');
check($e->databaseName() === Db::mysqlDsn($url)[3], 'database name');
check(Strata::load($db, $root)->status()[0]['applied'] !== null, 'history');

$lifted = Strata::load($db, $root)->lift();
check(count($lifted) === 1 && (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'php_items'")->fetchColumn() === 0, 'lift');

exec('rm -rf ' . escapeshellarg($root));
if ($failed === 0) {
    echo "mysql: ok\n";
}
exit($failed === 0 ? 0 : 1);
