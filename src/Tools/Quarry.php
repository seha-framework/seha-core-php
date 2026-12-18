<?php

declare(strict_types=1);

namespace Seha\Tools;

use PDO;
use Seha\Data\Db;
use Seha\I18n;

/**
 * Local database console started by `lode quarry`. php -S runs one request
 * per process, so the one-time link, the session and the CSRF token live in
 * an owner-only state file.
 */
final class Quarry
{
    public const COOKIE = 'seha_quarry';
    public const CSP = "default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";
    private const PAGE_SIZE = 50;
    private const SQL_ROWS = 500;
    private const TIMEOUT_S = 15;
    private const READ_VERBS = ['select', 'show', 'explain', 'describe', 'values'];

    private PDO $pdo;
    private string $driver;

    /** @param array{link: string, session: string, csrf: string, port: int, database: string} $state */
    public function __construct(private readonly Db $db, private array $state, private readonly string $statePath)
    {
        $this->pdo = $db->raw();
        $this->driver = $db->driver;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            match ($this->driver) {
                'mysql' => $this->pdo->exec('SET SESSION max_execution_time = ' . (self::TIMEOUT_S * 1000)),
                'postgres' => $this->pdo->exec('SET statement_timeout = ' . (self::TIMEOUT_S * 1000)),
                default => null,
            };
        } catch (\PDOException) {
            $this->pdo->exec('SET SESSION max_statement_time = ' . self::TIMEOUT_S);
        }
    }

    public static function random(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function isSecret(string $name): bool
    {
        return preg_match('/(^|_)(password|passwd|hash|secret|token|key)(_|$)/', $name) === 1;
    }

    private static function validIdent(string $n): bool
    {
        return preg_match('/^[a-z_][a-z0-9_]*$/D', $n) === 1 && strlen($n) <= 63;
    }

    private static function same(string $a, string $b): bool
    {
        return $a !== '' && hash_equals($b, $a);
    }

    private static function e(mixed $v): string
    {
        return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&#34;', '&#39;'], (string) $v);
    }

    private static function t(string $s): string
    {
        return I18n::t($s);
    }

    // ── Database ────────────────────────────────────────────────────────

    private function quote(string $n): string
    {
        return '"' . $n . '"';
    }

    /** @return array{0: list<string>, 1: list<list<mixed>>, 2: int} */
    private function query(string $sql, array $params = []): array
    {
        try {
            if ($params === []) {
                $st = $this->pdo->query($sql);
            } else {
                $st = $this->pdo->prepare($sql);
                $st->execute(array_values($params));
            }
            $cols = [];
            $rows = [];
            $n = $st->columnCount();
            if ($n > 0) {
                for ($i = 0; $i < $n; $i++) {
                    $cols[] = (string) ($st->getColumnMeta($i)['name'] ?? '');
                }
                $rows = $st->fetchAll(PDO::FETCH_NUM);
            }
            return [$cols, $rows, $st->rowCount()];
        } catch (\PDOException $e) {
            throw new QuarryError(trim($e->getMessage()));
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        $q = match ($this->driver) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            'postgres' => "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY 1",
            'mysql' => "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY 1",
            default => throw new QuarryError("quarry does not support {$this->driver}"),
        };
        $out = [];
        foreach ($this->query($q)[1] as $r) {
            if (self::validIdent((string) $r[0])) {
                $out[] = (string) $r[0];
            }
        }
        return $out;
    }

    /** @return array{name: string, columns: list<array<string, mixed>>, rows: int, readOnly: bool} */
    private function describe(string $name): array
    {
        if (!self::validIdent($name)) {
            throw new QuarryError('invalid table name');
        }
        $cols = [];
        $col = static fn(string $n, string $type, bool $null, string $def, bool $pk, string $pg = ''): array =>
            ['name' => $n, 'type' => $type, 'nullable' => $null, 'default' => $def, 'primary' => $pk, 'pgType' => $pg,
                'secret' => self::isSecret($n)];
        if ($this->driver === 'sqlite') {
            foreach ($this->query('PRAGMA table_info(' . $this->quote($name) . ')')[1] as $r) {
                $cols[] = $col((string) $r[1], (string) $r[2], (int) $r[3] === 0, (string) ($r[4] ?? ''), (int) $r[5] > 0);
            }
        } elseif ($this->driver === 'postgres') {
            $sql = "SELECT c.column_name, c.data_type, c.udt_name, c.is_nullable, COALESCE(c.column_default, ''),
                EXISTS (SELECT 1 FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage k
                ON tc.constraint_name = k.constraint_name AND tc.table_schema = k.table_schema AND tc.table_name = k.table_name
                WHERE tc.constraint_type = 'PRIMARY KEY' AND tc.table_schema = c.table_schema AND tc.table_name = c.table_name AND k.column_name = c.column_name)
                FROM information_schema.columns c WHERE c.table_schema = current_schema() AND c.table_name = ? ORDER BY c.ordinal_position";
            foreach ($this->query($sql, [$name])[1] as $r) {
                $cols[] = $col((string) $r[0], (string) $r[1], $r[3] === 'YES', (string) $r[4], (bool) $r[5], (string) $r[2]);
            }
        } elseif ($this->driver === 'mysql') {
            $sql = "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COALESCE(COLUMN_DEFAULT, ''), COLUMN_KEY
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
            foreach ($this->query($sql, [$name])[1] as $r) {
                $cols[] = $col((string) $r[0], (string) $r[1], $r[2] === 'YES', (string) $r[3], $r[4] === 'PRI');
            }
        } else {
            throw new QuarryError("quarry does not support {$this->driver}");
        }
        if ($cols === []) {
            throw new QuarryError('unknown table');
        }
        foreach ($cols as $c) {
            if (!self::validIdent($c['name'])) {
                throw new QuarryError("table $name: column names outside [a-z_][a-z0-9_]* are not supported");
            }
        }
        $rows = (int) $this->query('SELECT COUNT(*) FROM ' . $this->quote($name))[1][0][0];
        return ['name' => $name, 'columns' => $cols, 'rows' => $rows, 'readOnly' => str_starts_with($name, 'seha_')];
    }

    private static function pk(array $t): string
    {
        $keys = array_values(array_filter($t['columns'], static fn($c) => $c['primary']));
        return count($keys) === 1 ? $keys[0]['name'] : '';
    }

    private static function col(array $t, string $name): ?array
    {
        foreach ($t['columns'] as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        return null;
    }

    private static function hasSecrets(array $t): bool
    {
        foreach ($t['columns'] as $c) {
            if ($c['secret']) {
                return true;
            }
        }
        return false;
    }

    private function param(array $c): string
    {
        if ($this->driver !== 'postgres') {
            return '?';
        }
        if (preg_match('/^_?[a-z][a-z0-9_]{0,62}$/D', $c['pgType']) !== 1) {
            throw new QuarryError("column {$c['name']}: unsupported type");
        }
        return 'CAST(? AS ' . $c['pgType'] . ')';
    }

    private function keyExpr(string $col): string
    {
        return $this->driver === 'postgres' ? 'CAST(' . $this->quote($col) . ' AS text) = ?' : $this->quote($col) . ' = ?';
    }

    private function textCast(string $col): string
    {
        return $this->driver === 'mysql' ? 'CAST(' . $this->quote($col) . ' AS CHAR)' : 'CAST(' . $this->quote($col) . ' AS TEXT)';
    }

    /** The name shown in the header. */
    public static function databaseName(Db $db): string
    {
        try {
            return match ($db->driver) {
                'postgres' => (string) $db->raw()->query('SELECT current_database()')->fetchColumn(),
                'mysql' => (string) $db->raw()->query('SELECT DATABASE()')->fetchColumn(),
                default => $db->path !== '' ? $db->path : $db->driver,
            };
        } catch (\PDOException) {
            return $db->driver;
        }
    }

    /** @return array{0: string, 1: bool} */
    private static function display(mixed $v, int $limit): array
    {
        if ($v === null) {
            return ['', true];
        }
        if (is_bool($v)) {
            $s = $v ? '1' : '0';
        } elseif (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
            $s = '0x' . bin2hex($v);
        } else {
            $s = (string) $v;
        }
        if ($limit > 0 && mb_strlen($s) > $limit) {
            $s = mb_substr($s, 0, $limit) . '…';
        }
        return [$s, false];
    }

    private static function single(string $q): string
    {
        $q = trim($q);
        if (str_ends_with($q, ';')) {
            $q = trim(substr($q, 0, -1));
        }
        $quote = '';
        for ($i = 0, $n = strlen($q); $i < $n; $i++) {
            $c = $q[$i];
            if ($quote !== '') {
                if ($c === $quote) {
                    $quote = '';
                }
            } elseif ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif ($c === ';') {
                throw new QuarryError(self::t('One statement at a time.'));
            }
        }
        if ($q === '') {
            throw new QuarryError(self::t('Write a statement.'));
        }
        return $q;
    }

    private static function verb(string $q): string
    {
        $f = preg_split('/\s+/', trim($q)) ?: [];
        return strtolower(ltrim($f[0] ?? '', '('));
    }

    // ── HTTP ────────────────────────────────────────────────────────────

    private function headers(int $status, string $type): void
    {
        header_remove('X-Powered-By');
        http_response_code($status);
        header('Content-Security-Policy: ' . self::CSP);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Type: $type");
    }

    private function error(int $status, string $msg): void
    {
        $this->headers($status, 'text/plain; charset=utf-8');
        echo $msg, "\n";
    }

    private function redirect(string $to): void
    {
        $this->headers(303, 'text/plain; charset=utf-8');
        header("Location: $to");
    }

    private function log(string $msg): void
    {
        file_put_contents('php://stderr', $msg);
    }

    /** Serves the current request (php -S router). */
    public function handle(string $method, string $uri, array $server, string $body): void
    {
        $u = parse_url($uri);
        $path = rawurldecode((string) ($u['path'] ?? '/'));
        parse_str((string) ($u['query'] ?? ''), $query);
        $q = static fn(string $k): string => is_string($query[$k] ?? null) ? $query[$k] : '';
        $port = $this->state['port'];
        $host = (string) ($server['HTTP_HOST'] ?? '');
        if ($host !== "127.0.0.1:$port" && $host !== "localhost:$port") {
            $this->error(403, self::t('Host refused.'));
            return;
        }
        if ($q('k') !== '' && $path === '/' && $method === 'GET') {
            if (!$this->consumeLink($q('k'))) {
                $this->error(403, self::t('This link was already used. Restart lode quarry for a new one.'));
                return;
            }
            $this->redirect('/');
            header('Set-Cookie: ' . self::COOKIE . '=' . $this->state['session'] . '; Path=/; HttpOnly; SameSite=Strict');
            return;
        }
        $cookie = '';
        foreach (explode(';', (string) ($server['HTTP_COOKIE'] ?? '')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === self::COOKIE) {
                $cookie = $v;
                break;
            }
        }
        if (!self::same($cookie, $this->state['session'])) {
            $this->error(403, self::t('Open the link printed by lode quarry.'));
            return;
        }
        $form = [];
        if ($method === 'POST') {
            $o = (string) ($server['HTTP_ORIGIN'] ?? '');
            $site = (string) ($server['HTTP_SEC_FETCH_SITE'] ?? '');
            if (($o !== '' && $o !== "http://127.0.0.1:$port") || ($site !== '' && $site !== 'same-origin')) {
                $this->error(403, self::t('Origin refused.'));
                return;
            }
            if (strlen($body) > 4 << 20) {
                $this->error(413, 'request body too large');
                return;
            }
            parse_str($body, $form);
            if (!self::same(is_string($form['_csrf'] ?? null) ? $form['_csrf'] : '', $this->state['csrf'])) {
                $this->error(403, self::t('Form expired. Reload the page.'));
                return;
            }
        }
        $f = static fn(string $k): string => is_string($form[$k] ?? null) ? $form[$k] : '';
        if ($path === '/' && $method === 'GET') {
            $this->home();
        } elseif ($path === '/quarry.css' && $method === 'GET') {
            $this->headers(200, 'text/css; charset=utf-8');
            readfile(dirname(__DIR__, 2) . '/quarry/quarry.css');
        } elseif ($path === '/sql') {
            $method === 'GET' ? $this->sqlForm() : $this->sqlRun($f);
        } elseif (preg_match('#^/t/([^/]+)(/structure|/edit|/delete)?$#D', $path, $m) === 1) {
            $name = $m[1];
            $part = $m[2] ?? '';
            match (true) {
                $part === '' && $method === 'GET' => $this->browse($name, $q),
                $part === '/structure' && $method === 'GET' => $this->structure($name),
                $part === '/edit' => $method === 'GET' ? $this->editForm($name, $q) : $this->save($name, $f),
                $part === '/delete' => $method === 'GET' ? $this->deleteForm($name, $q) : $this->delete($name, $f),
                default => $this->error(405, 'Method Not Allowed'),
            };
        } else {
            $this->error(404, '404 page not found');
        }
    }

    private function consumeLink(string $k): bool
    {
        $fh = fopen($this->statePath, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return false;
        }
        try {
            $state = json_decode((string) stream_get_contents($fh), true);
            if (!is_array($state) || !self::same($k, (string) ($state['link'] ?? ''))) {
                return false;
            }
            $state['link'] = '';
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($state));
            fflush($fh);
            return true;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    // ── Pages ───────────────────────────────────────────────────────────

    private function render(array $v, string $body): void
    {
        $e = self::e(...);
        $tables = $v['tables'] ?? null;
        if ($tables === null) {
            try {
                $tables = $this->tables();
            } catch (QuarryError) {
                $tables = [];
            }
        }
        $current = $v['current'] ?? '';
        $nav = '';
        foreach ($tables as $n) {
            $nav .= '<a class="mono ' . ($current === $n ? 'on' : '') . '" href="/t/' . $e($n) . '">' . $e($n) . '</a>';
        }
        $err = (string) ($v['error'] ?? '');
        $notice = (string) ($v['notice'] ?? '');
        $this->headers($err !== '' ? 422 : 200, 'text/html; charset=utf-8');
        echo '<!doctype html>' . "\n" . '<html lang="' . $e(I18n::locale()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . "\n<title>" . $e($v['title']) . ' · quarry</title><link rel="stylesheet" href="/quarry.css"></head>'
            . "\n" . '<body><header><a class="brand" href="/">lode quarry</a><span class="mono">' . $e($this->driver) . '</span><span class="mono">'
            . $e($this->state['database']) . '</span><span class="local">' . $e(self::t('local only')) . '</span></header>'
            . "\n" . '<div class="frame"><nav><a href="/sql" class="' . ($current === '/sql' ? 'on' : '') . '">' . $e(self::t('SQL console')) . '</a><h2>'
            . $e(self::t('Tables')) . "</h2>\n" . $nav . "</nav>\n<main><h1>" . $e($v['title']) . '</h1>'
            . ($notice !== '' ? '<p class="notice">' . $e($notice) . '</p>' : '')
            . ($err !== '' ? '<p class="error mono">' . $e($err) . '</p>' : '') . $body . '</main></div></body></html>';
    }

    private static function tabs(array $t): string
    {
        $e = self::e(...);
        $tag = '';
        if ($t['readOnly']) {
            $tag = '<span class="tag">' . $e(self::t('read-only')) . '</span>';
        } elseif (self::pk($t) === '') {
            $tag = '<span class="tag">' . $e(self::t('no single primary key: read-only')) . '</span>';
        }
        return '<p class="tabs"><a href="/t/' . $e($t['name']) . '">' . $e(self::t('Data')) . '</a><a href="/t/' . $e($t['name'])
            . '/structure">' . $e(self::t('Structure')) . '</a>' . $tag . '</p>';
    }

    private static function cell(array $c): string
    {
        return '<td class="mono">' . ($c[1] ? '<span class="null">NULL</span>' : self::e($c[0])) . '</td>';
    }

    private function table(string $name): ?array
    {
        try {
            if (in_array($name, $this->tables(), true)) {
                return $this->describe($name);
            }
        } catch (QuarryError) {
        }
        $this->error(404, self::t('Unknown table.'));
        return null;
    }

    private function editable(array $t): bool
    {
        if ($t['readOnly']) {
            $this->error(403, self::t('SEHA tables are read-only here.'));
            return false;
        }
        if (self::pk($t) === '') {
            $this->error(403, self::t('Editing needs a single-column primary key.'));
            return false;
        }
        return true;
    }

    private function home(): void
    {
        $e = self::e(...);
        $list = [];
        $err = '';
        try {
            foreach ($this->tables() as $n) {
                $list[] = $this->describe($n);
            }
        } catch (QuarryError $x) {
            $err = $x->getMessage();
        }
        $rows = '';
        foreach ($list as $t) {
            $rows .= '<tr><td class="mono"><a href="/t/' . $e($t['name']) . '">' . $e($t['name']) . '</a></td><td class="num mono">' . $t['rows']
                . '</td><td class="num mono">' . count($t['columns']) . '</td><td>'
                . ($t['readOnly'] ? '<span class="tag">' . $e(self::t('read-only')) . '</span>' : '') . '</td></tr>';
        }
        $this->render(['title' => self::t('Tables'), 'tables' => array_column($list, 'name'), 'error' => $err],
            '<table><thead><tr><th>' . $e(self::t('Table')) . '</th><th class="num">' . $e(self::t('Rows')) . '</th><th>'
            . $e(self::t('Columns')) . "</th><th></th></tr></thead><tbody>\n$rows\n</tbody></table>");
    }

    private function browse(string $name, \Closure $q): void
    {
        $t = $this->table($name);
        if ($t === null) {
            return;
        }
        $e = self::e(...);
        $page = 1;
        $dir = 'asc';
        $sort = '';
        $filterCol = '';
        $needle = '';
        $rows = [];
        $keys = [];
        $matched = 0;
        $pages = 1;
        $prev = $next = '';
        $cols = array_values(array_filter($t['columns'], static fn($c) => !$c['secret']));
        $err = '';
        try {
            $p = filter_var($q('page'), FILTER_VALIDATE_INT);
            if ($p !== false && $p > 1 && $p < 1_000_000) {
                $page = $p;
            }
            if ($q('dir') === 'desc') {
                $dir = 'desc';
            }
            $sc = self::col($t, $q('sort'));
            if ($sc !== null && !$sc['secret']) {
                $sort = $sc['name'];
            }
            $pk = self::pk($t);
            $where = '';
            $args = [];
            $fc = self::col($t, $q('col'));
            if ($fc !== null && !$fc['secret'] && $q('q') !== '') {
                [$filterCol, $needle] = [$fc['name'], $q('q')];
                $esc = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle);
                $where = ' WHERE ' . $this->textCast($fc['name']) . " LIKE ? ESCAPE '!'";
                $args[] = "%$esc%";
            }
            $matched = (int) $this->query('SELECT COUNT(*) FROM ' . $this->quote($t['name']) . $where, $args)[1][0][0];
            $pages = max(1, intdiv($matched + self::PAGE_SIZE - 1, self::PAGE_SIZE));
            $order = '';
            if ($sort !== '') {
                $order = ' ORDER BY ' . $this->quote($sort) . ' ' . strtoupper($dir);
                if ($pk !== '' && $pk !== $sort) {
                    $order .= ', ' . $this->quote($pk);
                }
            } elseif ($pk !== '') {
                $order = ' ORDER BY ' . $this->quote($pk);
            }
            $keyAt = -1;
            foreach ($cols as $i => $c) {
                if ($c['name'] === $pk) {
                    $keyAt = $i;
                }
            }
            if ($cols !== []) {
                $sel = implode(', ', array_map(fn($c) => $this->quote($c['name']), $cols));
                $raw = $this->query('SELECT ' . $sel . ' FROM ' . $this->quote($t['name']) . $where . $order
                    . sprintf(' LIMIT %d OFFSET %d', self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE), $args)[1];
                foreach ($raw as $r) {
                    $rows[] = array_map(static fn($v) => self::display($v, 80), $r);
                }
                if ($keyAt >= 0) {
                    $keys = array_map(static fn($r) => $r[$keyAt][0], $rows);
                }
            }
            $link = static function (int $p) use ($sort, $dir, $needle, $filterCol): string {
                $u = ['page' => (string) $p];
                if ($sort !== '') {
                    $u['sort'] = $sort;
                    $u['dir'] = $dir;
                }
                if ($needle !== '') {
                    $u['col'] = $filterCol;
                    $u['q'] = $needle;
                }
                ksort($u);
                return '?' . http_build_query($u, '', '&', PHP_QUERY_RFC3986);
            };
            if ($page > 1) {
                $prev = $link($page - 1);
            }
            if ($page < $pages) {
                $next = $link($page + 1);
            }
        } catch (QuarryError $x) {
            $err = $x->getMessage();
        }
        $editable = !$t['readOnly'] && self::pk($t) !== '';
        $opts = '';
        foreach ($cols as $c) {
            $opts .= '<option value="' . $e($c['name']) . '" ' . ($filterCol === $c['name'] ? 'selected' : '') . '>' . $e($c['name']) . '</option>';
        }
        $out = self::tabs($t) . "\n" . '<form class="bar" method="get"><label>' . $e(self::t('Filter')) . ' <select name="col">' . $opts . "</select></label>\n"
            . '<input name="q" value="' . $e($needle) . '" placeholder="' . $e(self::t('contains')) . '">'
            . ($sort !== '' ? '<input type="hidden" name="sort" value="' . $e($sort) . '"><input type="hidden" name="dir" value="' . $e($dir) . '">' : '')
            . "\n<button>" . $e(self::t('Apply')) . '</button>'
            . ($needle !== '' ? '<a href="/t/' . $e($t['name']) . '">' . $e(self::t('Clear')) . '</a>' : '')
            . "\n" . '<span class="grow"></span><span class="mute mono">' . $matched . ' ' . $e(self::t('rows')) . '</span>'
            . ($editable ? '<a class="primary" href="/t/' . $e($t['name']) . '/edit">' . $e(self::t('New row')) . '</a>' : '') . "</form>\n";
        if ($rows !== []) {
            $heads = '';
            foreach ($cols as $c) {
                $qs = ['sort' => $c['name'], 'dir' => $sort === $c['name'] && $dir === 'asc' ? 'desc' : 'asc'];
                if ($needle !== '') {
                    $qs['col'] = $filterCol;
                    $qs['q'] = $needle;
                }
                $arrow = $sort === $c['name'] ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
                $heads .= '<th><a href="?' . $e(http_build_query($qs, '', '&', PHP_QUERY_RFC3986)) . '">' . $e($c['name']) . $arrow . '</a></th>';
            }
            $body = '';
            foreach ($rows as $i => $row) {
                $body .= '<tr>' . ($editable ? '<td><a href="/t/' . $e($t['name']) . '/edit?' . $e(http_build_query(['pk' => $keys[$i]], '', '&', PHP_QUERY_RFC3986)) . '">' . $e(self::t('Edit')) . '</a></td>' : '')
                    . implode('', array_map(self::cell(...), $row)) . '</tr>';
            }
            $out .= '<div class="scroll"><table><thead><tr>' . ($editable ? '<th></th>' : '') . $heads . "</tr></thead><tbody>\n" . $body . "\n</tbody></table></div>\n"
                . '<p class="pager">' . ($prev !== '' ? '<a href="' . $e($prev) . '">' . $e(self::t('Previous')) . '</a>' : '')
                . '<span class="mono">' . $page . ' / ' . $pages . '</span>'
                . ($next !== '' ? '<a href="' . $e($next) . '">' . $e(self::t('Next')) . '</a>' : '') . "</p>\n";
        } else {
            $out .= '<p class="mute">' . $e(self::t('No rows.')) . '</p>';
        }
        if (self::hasSecrets($t)) {
            $out .= '<p class="mute">' . $e(self::t('Secret columns are hidden.')) . '</p>';
        }
        $this->render(['title' => $name, 'current' => $name, 'error' => $err], $out);
    }

    private function structure(string $name): void
    {
        $t = $this->table($name);
        if ($t === null) {
            return;
        }
        $e = self::e(...);
        $rows = '';
        foreach ($t['columns'] as $c) {
            $rows .= '<tr><td class="mono">' . $e($c['name']) . '</td><td class="mono">' . $e($c['type']) . '</td><td>'
                . $e(self::t($c['nullable'] ? 'yes' : 'no')) . '</td><td class="mono">' . $e($c['default']) . '</td><td>'
                . ($c['primary'] ? '<span class="tag">PK</span>' : '') . '</td><td>'
                . ($c['secret'] ? '<span class="tag">' . $e(self::t('hidden')) . '</span>' : '') . '</td></tr>';
        }
        $this->render(['title' => $t['name'], 'current' => $t['name']], self::tabs($t) . '<table><thead><tr><th>' . $e(self::t('Column'))
            . '</th><th>' . $e(self::t('Type')) . '</th><th>' . $e(self::t('Null')) . '</th><th>' . $e(self::t('Default')) . '</th><th>'
            . $e(self::t('Key')) . "</th><th></th></tr></thead><tbody>\n$rows\n</tbody></table>");
    }

    /** @return list<array{col: array, value: string, null: bool}> */
    private function loadRow(array $t, string $key): array
    {
        $cols = array_values(array_filter($t['columns'], static fn($c) => !$c['secret']));
        $rows = $this->query('SELECT ' . implode(', ', array_map(fn($c) => $this->quote($c['name']), $cols)) . ' FROM '
            . $this->quote($t['name']) . ' WHERE ' . $this->keyExpr(self::pk($t)), [$key])[1];
        if (count($rows) !== 1) {
            throw new QuarryError(self::t('Row not found.'));
        }
        $out = [];
        foreach ($cols as $i => $c) {
            $out[] = ['col' => $c, 'value' => self::display($rows[0][$i], 0)[0], 'null' => $rows[0][$i] === null];
        }
        return $out;
    }

    private function editPage(array $t, string $key, bool $new, array $fields): string
    {
        $e = self::e(...);
        $out = self::tabs($t) . '<form method="post" class="edit"><input type="hidden" name="_csrf" value="' . $e($this->state['csrf'])
            . '"><input type="hidden" name="pk" value="' . $e($key) . "\">\n";
        foreach ($fields as $f) {
            $c = $f['col'];
            $out .= '<div class="row"><label class="mono" for="v_' . $e($c['name']) . '">' . $e($c['name']) . '</label><span class="mute mono">' . $e($c['type']) . "</span>\n";
            if (!$new && $c['primary']) {
                $out .= '<span class="mono">' . $e($f['value']) . '</span>';
            } else {
                $out .= '<textarea id="v_' . $e($c['name']) . '" name="v_' . $e($c['name']) . "\" rows=\"1\">\n" . $e($f['value']) . '</textarea>';
                if ($c['nullable']) {
                    $out .= '<label class="nul"><input type="checkbox" name="null_' . $e($c['name']) . '" value="1" ' . ($f['null'] ? 'checked' : '') . '> NULL</label>';
                }
            }
            $out .= "\n";
            if (!$new) {
                $out .= '<input type="hidden" name="o_' . $e($c['name']) . '" value="' . $e($f['value']) . '">';
                if ($f['null']) {
                    $out .= '<input type="hidden" name="onull_' . $e($c['name']) . '" value="1">';
                }
            }
            $out .= '</div>';
        }
        $out .= "\n" . '<div class="actions"><button class="primary">' . $e(self::t('Save')) . '</button>'
            . ($new ? '' : '<a class="danger" href="/t/' . $e($t['name']) . '/delete?' . $e(http_build_query(['pk' => $key], '', '&', PHP_QUERY_RFC3986)) . '">' . $e(self::t('Delete')) . '</a>')
            . '<a href="/t/' . $e($t['name']) . '">' . $e(self::t('Cancel')) . "</a></div></form>\n";
        if ($new) {
            $out .= '<p class="mute">' . $e(self::t('Empty fields take the column default.')) . '</p>';
        }
        if (self::hasSecrets($t)) {
            $out .= '<p class="mute">' . $e(self::t('Secret columns are hidden.')) . '</p>';
        }
        return $out;
    }

    private function editForm(string $name, \Closure $q): void
    {
        $t = $this->table($name);
        if ($t === null || !$this->editable($t)) {
            return;
        }
        $key = $q('pk');
        $fields = [];
        $err = '';
        if ($key === '') {
            foreach ($t['columns'] as $c) {
                if (!$c['secret']) {
                    $fields[] = ['col' => $c, 'value' => '', 'null' => false];
                }
            }
        } else {
            try {
                $fields = $this->loadRow($t, $key);
            } catch (QuarryError $x) {
                $err = $x->getMessage();
            }
        }
        $this->render(['title' => $name, 'current' => $name, 'error' => $err, 'notice' => $q('saved') === '1' ? self::t('Saved.') : ''],
            $this->editPage($t, $key, $key === '', $fields));
    }

    private function save(string $name, \Closure $f): void
    {
        $t = $this->table($name);
        if ($t === null || !$this->editable($t)) {
            return;
        }
        $key = $f('pk');
        $new = $key === '';
        $pk = self::pk($t);
        $fields = [];
        $cols = $vals = $args = [];
        try {
            foreach ($t['columns'] as $c) {
                if ($c['secret']) {
                    continue;
                }
                $fl = ['col' => $c, 'value' => $f('v_' . $c['name']), 'null' => $f('null_' . $c['name']) === '1'];
                $fields[] = $fl;
                if ($new) {
                    if (!$fl['null'] && $fl['value'] === '') {
                        continue;
                    }
                } else {
                    if ($c['name'] === $pk) {
                        continue;
                    }
                    $wasNull = $f('onull_' . $c['name']) === '1';
                    if ($fl['null'] === $wasNull && ($fl['null'] || $fl['value'] === $f('o_' . $c['name']))) {
                        continue;
                    }
                }
                $vals[] = $this->param($c);
                $cols[] = $this->quote($c['name']);
                $args[] = $fl['null'] ? null : $fl['value'];
            }
            if ($new) {
                if ($cols === []) {
                    throw new QuarryError(self::t('Fill at least one field.'));
                }
                $this->query('INSERT INTO ' . $this->quote($t['name']) . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')', $args);
                $this->log(sprintf(self::t("quarry: row added to %s\n"), $t['name']));
                $k = $f('v_' . $pk);
                $target = $k !== '' ? '/t/' . $t['name'] . '/edit?' . http_build_query(['pk' => $k, 'saved' => '1'], '', '&', PHP_QUERY_RFC3986) : '/t/' . $t['name'];
            } else {
                $target = '/t/' . $t['name'] . '/edit?' . http_build_query(['pk' => $key, 'saved' => '1'], '', '&', PHP_QUERY_RFC3986);
                if ($cols !== []) {
                    $sets = [];
                    foreach ($cols as $i => $c) {
                        $sets[] = $c . ' = ' . $vals[$i];
                    }
                    $args[] = $key;
                    $n = $this->query('UPDATE ' . $this->quote($t['name']) . ' SET ' . implode(', ', $sets) . ' WHERE ' . $this->keyExpr($pk), $args)[2];
                    if ($n > 1) {
                        throw new QuarryError('more than one row updated');
                    }
                    $this->log(sprintf(self::t("quarry: row %s updated in %s\n"), $key, $t['name']));
                }
            }
        } catch (QuarryError $x) {
            $this->render(['title' => $name, 'current' => $name, 'error' => $x->getMessage()], $this->editPage($t, $key, $new, $fields));
            return;
        }
        $this->redirect($target);
    }

    private function deleteForm(string $name, \Closure $q): void
    {
        $t = $this->table($name);
        if ($t === null || !$this->editable($t)) {
            return;
        }
        $e = self::e(...);
        $key = $q('pk');
        $fields = [];
        $err = '';
        try {
            $fields = $this->loadRow($t, $key);
        } catch (QuarryError $x) {
            $err = $x->getMessage();
        }
        $rows = '';
        foreach ($fields as $fl) {
            $rows .= '<tr><td class="mono">' . $e($fl['col']['name']) . '</td><td class="mono">' . ($fl['null'] ? 'NULL' : $e($fl['value'])) . '</td></tr>';
        }
        $this->render(['title' => $name, 'current' => $name, 'error' => $err], self::tabs($t) . '<p>' . $e(self::t('Delete this row? This cannot be undone.'))
            . '</p><table><tbody>' . $rows . "</tbody></table>\n" . '<form method="post" class="actions"><input type="hidden" name="_csrf" value="'
            . $e($this->state['csrf']) . '"><input type="hidden" name="pk" value="' . $e($key) . '"><button class="danger">' . $e(self::t('Delete'))
            . '</button><a href="/t/' . $e($t['name']) . '/edit?' . $e(http_build_query(['pk' => $key], '', '&', PHP_QUERY_RFC3986)) . '">' . $e(self::t('Cancel')) . '</a></form>');
    }

    private function delete(string $name, \Closure $f): void
    {
        $t = $this->table($name);
        if ($t === null || !$this->editable($t)) {
            return;
        }
        try {
            $n = $this->query('DELETE FROM ' . $this->quote($t['name']) . ' WHERE ' . $this->keyExpr(self::pk($t)), [$f('pk')])[2];
            if ($n === 0) {
                throw new QuarryError(self::t('Row not found.'));
            }
            $this->log(sprintf(self::t("quarry: row %s deleted from %s\n"), $f('pk'), $t['name']));
        } catch (QuarryError $x) {
            $this->render(['title' => $name, 'current' => $name, 'error' => $x->getMessage()], '<p><a href="/">' . self::e(self::t('Tables')) . '</a></p>');
            return;
        }
        $this->redirect('/t/' . $t['name']);
    }

    private function sqlPage(string $query, bool $write, array $cols, array $rows, bool $more, int $affected, bool $ran, string $took): string
    {
        $e = self::e(...);
        $out = '<form method="post" class="sql"><input type="hidden" name="_csrf" value="' . $e($this->state['csrf'])
            . "\"><textarea name=\"q\" rows=\"6\" class=\"mono\" spellcheck=\"false\">\n" . $e($query) . "</textarea>\n"
            . '<div class="actions"><button class="primary">' . $e(self::t('Run')) . '</button><label><input type="checkbox" name="write" value="1" '
            . ($write ? 'checked' : '') . '> ' . $e(self::t('I confirm this statement can change data')) . "</label></div></form>\n";
        if ($ran) {
            $out .= '<p class="mute mono">' . $e($took) . ($cols === [] ? ' · ' . $affected . ' ' . $e(self::t('rows affected')) : '') . "</p>\n";
        }
        if ($cols !== []) {
            $out .= '<div class="scroll"><table><thead><tr>' . implode('', array_map(static fn($c) => '<th class="mono">' . self::e($c) . '</th>', $cols))
                . '</tr></thead><tbody>' . implode('', array_map(static fn($r) => '<tr>' . implode('', array_map(self::cell(...), $r)) . '</tr>', $rows))
                . '</tbody></table></div>';
            if ($more) {
                $out .= '<p class="mute">' . $e(sprintf(self::t('First %d rows shown.'), self::SQL_ROWS)) . '</p>';
            }
        }
        return $out;
    }

    private function sqlForm(): void
    {
        $this->render(['title' => 'SQL', 'current' => '/sql'], $this->sqlPage('', false, [], [], false, 0, false, ''));
    }

    private function sqlRun(\Closure $f): void
    {
        $query = $f('q');
        $write = $f('write') === '1';
        $cols = $rows = [];
        $more = $ran = false;
        $affected = 0;
        $took = '';
        $err = '';
        try {
            $q = self::single($query);
            $read = in_array(self::verb($q), self::READ_VERBS, true);
            if (!$read && !$write) {
                throw new QuarryError(self::t('This statement can change data: tick the confirmation box.'));
            }
            $start = microtime(true);
            try {
                [$c, $r, $n] = $this->query($q);
                if ($read) {
                    $cols = $c;
                    $more = count($r) > self::SQL_ROWS;
                    foreach (array_slice($r, 0, self::SQL_ROWS) as $row) {
                        $rows[] = array_map(static fn($v) => self::display($v, 500), $row);
                    }
                } else {
                    $affected = max($n, 0);
                    $this->log(sprintf(self::t("quarry: SQL statement run (%s)\n"), self::verb($q)));
                }
                $ran = true;
            } finally {
                $took = (int) round((microtime(true) - $start) * 1000) . 'ms';
            }
        } catch (QuarryError $x) {
            $err = $x->getMessage();
        }
        $this->render(['title' => 'SQL', 'current' => '/sql', 'error' => $err], $this->sqlPage($query, $write, $cols, $rows, $more, $affected, $ran, $took));
    }
}
