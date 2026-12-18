<?php

declare(strict_types=1);

namespace Seha\Unit;

use Seha\Schema\Schema;

/**
 * SEHA unit protocol v1 server.
 * Serves operations to an authenticated gateway over a Unix socket.
 */
final class Server
{
    public const VERSION = 1;
    public const MAX_FRAME = 1 << 20;
    private const HANDSHAKE_SECONDS = 2.0;

    /** @var array<string, callable(Request): mixed> */
    private array $handlers = [];

    /** @var array<string, Schema> */
    private array $inputs = [];

    /** @var array<int, array{sock: resource, buf: string, state: string, nonce: string, since: float}> */
    private array $conns = [];

    private bool $running = true;

    public function __construct(private readonly string $token)
    {
        if (strlen($token) !== 32) {
            throw new \InvalidArgumentException('unit token must be 32 bytes');
        }
    }

    public static function tokenFromEnv(): string
    {
        $raw = getenv('SEHA_UNIT_TOKEN');
        if (!is_string($raw) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) {
            throw new \RuntimeException('SEHA_UNIT_TOKEN must be 32 bytes, base64url');
        }
        $b = base64_decode(strtr($raw, '-_', '+/') . '=', true);
        if ($b === false || strlen($b) !== 32) {
            throw new \RuntimeException('SEHA_UNIT_TOKEN must be 32 bytes, base64url');
        }
        return $b;
    }

    /**
     * The input is validated again here against $input, even though the
     * gateway already validated it.
     *
     * @param callable(Request): mixed $handler
     */
    public function handle(string $op, callable $handler, ?Schema $input = null): void
    {
        $this->handlers[$op] = $handler;
        if ($input !== null) {
            $this->inputs[$op] = $input;
        }
    }

    /**
     * Serves model:<m>.find|list|create|update|delete for the models of
     * contract/models/ that name this unit (unit = "..."): the repository of
     * another unit's controllers. Inputs are validated again here with the
     * derived schemas; list cursors are signed with the project's key ring.
     *
     * @return list<string> the models served
     */
    public function serveModels(string $root, ?string $unitName = null, ?\Seha\Data\Db $db = null): array
    {
        $name = $unitName ?? (string) getenv('SEHA_UNIT_NAME');
        $models = \Seha\Model\Models::load($root);
        $mine = [];
        foreach ($models->models as $m => $def) {
            if (($def['unit'] ?? '') === $name && $name !== '') {
                $mine[] = (string) $m;
            }
        }
        sort($mine, SORT_STRING);
        if ($mine === []) {
            return [];
        }
        $env = (string) getenv('SEHA_ENV');
        $cfg = \Seha\Gateway\Config::load($root, $env === '' ? 'local' : $env);
        $dir = (string) $cfg->get('tokens', 'key_dir');
        $key = \Seha\Auth\Keys::load(str_starts_with($dir, '/') ? $dir : "$root/$dir")->derive('page-cursor');
        $db ??= \Seha\Data\Db::fromEnv();
        foreach ($mine as $m) {
            $this->modelOps(new \Seha\Model\Repo($models, $m, $db, $key), $m,
                Schema::compile(json_decode(json_encode($models->schema($m, 'create')), false), ''),
                Schema::compile(json_decode(json_encode($models->schema($m, 'update')), false), ''));
        }
        return $mine;
    }

    private function modelOps(\Seha\Model\Repo $repo, string $model, Schema $create, Schema $update): void
    {
        $payload = static function (Request $r, array $keys): array {
            $p = $r->input;
            if (!is_array($p) || array_diff(array_keys($p), $keys) !== []) {
                throw new UnitError('request.malformed', 'invalid model operation');
            }
            return $p;
        };
        $checked = static function (Schema $s, mixed $v): array {
            $obj = json_decode(json_encode($v === [] || $v === null ? new \stdClass() : $v), false);
            [$clean, $errs] = $s->validate($obj);
            if ($errs !== null) {
                throw new UnitError('input.invalid', 'invalid input', $errs);
            }
            return (array) json_decode(json_encode($clean), true);
        };
        $id = static function (mixed $v): string|int {
            if (!is_string($v) && !is_int($v)) {
                throw new UnitError('request.malformed', 'invalid id');
            }
            return $v;
        };
        $prefix = "model:$model.";
        $this->handle($prefix . 'find', static fn(Request $r): array => $repo->find($id($payload($r, ['id'])['id'] ?? null)));
        $this->handle($prefix . 'list', static function (Request $r) use ($repo, $payload): array {
            $p = $payload($r, ['filter', 'order', 'desc', 'cursor', 'limit']);
            [$rows, $next] = $repo->list(is_array($p['filter'] ?? null) ? $p['filter'] : [], (string) ($p['order'] ?? ''),
                ($p['desc'] ?? false) === true, (string) ($p['cursor'] ?? ''), (int) ($p['limit'] ?? 0));
            return ['items' => $rows, 'next' => $next];
        });
        $this->handle($prefix . 'create', static function (Request $r) use ($repo, $payload, $checked, $create): array {
            $p = $payload($r, ['input', 'fixed']);
            return $repo->create($checked($create, $p['input'] ?? null), is_array($p['fixed'] ?? null) ? $p['fixed'] : []);
        });
        $this->handle($prefix . 'update', static function (Request $r) use ($repo, $payload, $checked, $update, $id): array {
            $p = $payload($r, ['id', 'input']);
            return $repo->update($id($p['id'] ?? null), $checked($update, $p['input'] ?? null));
        });
        $this->handle($prefix . 'delete', static fn(Request $r): array => $repo->delete($id($payload($r, ['id'])['id'] ?? null)));
    }

    /**
     * Registers every handler file of $dir (sorted by name). Each file returns
     * ['op' => string, 'handle' => callable, 'input' => 'schemas/x.json'|null];
     * input schemas are read from $contractDir only.
     */
    public function loadHandlers(string $dir, string $contractDir): void
    {
        $files = glob(rtrim($dir, '/') . '/*.php') ?: [];
        sort($files);
        $contract = realpath($contractDir);
        if ($contract === false) {
            throw new \RuntimeException("contract directory $contractDir not found");
        }
        foreach ($files as $file) {
            $h = (static fn(string $f): mixed => require $f)($file);
            $name = basename($file);
            if (!is_array($h) || !is_string($h['op'] ?? null) || !is_callable($h['handle'] ?? null)) {
                throw new \RuntimeException("$name: must return ['op' => string, 'handle' => callable]");
            }
            if (isset($this->handlers[$h['op']])) {
                throw new \RuntimeException("$name: operation {$h['op']} registered twice");
            }
            $schema = null;
            $in = $h['input'] ?? null;
            if ($in !== null) {
                if (!is_string($in) || preg_match('#^schemas/[a-z0-9_.-]+\.json$#', $in) !== 1) {
                    throw new \RuntimeException("$name: input must be schemas/<name>.json");
                }
                $path = realpath($contract . '/' . $in);
                if ($path === false || !str_starts_with($path, $contract . '/')) {
                    throw new \RuntimeException("$name: $in not found in the contract");
                }
                $doc = json_decode((string) file_get_contents($path), false, 64, JSON_THROW_ON_ERROR);
                $schema = Schema::compile($doc, '');
            }
            $this->handle($h['op'], $h['handle'], $schema);
        }
    }

    /** @return list<string> */
    public function operations(): array
    {
        $ops = array_keys($this->handlers);
        sort($ops);
        return $ops;
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /**: owner-only directory, 0600 socket. */
    public function serve(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new \RuntimeException("cannot create $dir");
        }
        clearstatcache();
        if (is_link($dir) || (fileperms($dir) & 0077) !== 0) {
            throw new \RuntimeException("$dir must be a directory with mode 0700");
        }
        if (file_exists($path)) {
            unlink($path);
        }
        $old = umask(0177);
        $srv = stream_socket_server('unix://' . $path, $errno, $errstr);
        umask($old);
        if ($srv === false) {
            throw new \RuntimeException("listen: $errstr");
        }
        chmod($path, 0600);
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, fn() => $this->stop());
            pcntl_signal(SIGTERM, fn() => $this->stop());
        }
        while ($this->running) {
            $read = [$srv];
            foreach ($this->conns as $c) {
                $read[] = $c['sock'];
            }
            $w = $e = null;
            $n = @stream_select($read, $w, $e, 0, 200000);
            $this->expireHandshakes();
            if ($n === false || $n === 0) {
                continue;
            }
            foreach ($read as $s) {
                if ($s === $srv) {
                    $this->accept($srv);
                } else {
                    $this->onReadable($s);
                }
            }
        }
        foreach ($this->conns as $c) {
            fclose($c['sock']);
        }
        fclose($srv);
        @unlink($path);
    }

    /** @param resource $srv */
    private function accept($srv): void
    {
        $s = @stream_socket_accept($srv, 0);
        if ($s === false) {
            return;
        }
        $nonce = random_bytes(32);
        $this->conns[(int) $s] = ['sock' => $s, 'buf' => '', 'state' => 'hello', 'nonce' => $nonce, 'since' => microtime(true)];
        $this->write($s, ['t' => 'challenge', 'v' => self::VERSION, 'nonce' => rtrim(strtr(base64_encode($nonce), '+/', '-_'), '=')]);
    }

    private function expireHandshakes(): void
    {
        $now = microtime(true);
        foreach ($this->conns as $id => $c) {
            if ($c['state'] === 'hello' && $now - $c['since'] > self::HANDSHAKE_SECONDS) {
                $this->drop($id);
            }
        }
    }

    private function drop(int $id): void
    {
        if (isset($this->conns[$id])) {
            fclose($this->conns[$id]['sock']);
            unset($this->conns[$id]);
        }
    }

    /** @param resource $s */
    private function onReadable($s): void
    {
        $id = (int) $s;
        $chunk = fread($s, 65536);
        if ($chunk === false || $chunk === '') {
            $this->drop($id);
            return;
        }
        $this->conns[$id]['buf'] .= $chunk;
        while (isset($this->conns[$id])) {
            $buf = $this->conns[$id]['buf'];
            if (strlen($buf) < 4) {
                return;
            }
            $len = unpack('N', substr($buf, 0, 4))[1];
            if ($len === 0 || $len > self::MAX_FRAME) {
                $this->drop($id);
                return;
            }
            if (strlen($buf) < 4 + $len) {
                return;
            }
            $this->conns[$id]['buf'] = substr($buf, 4 + $len);
            $raw = substr($buf, 4, $len);
            $msg = StrictJson::decode($raw);
            if (!is_array($msg) || !$this->onFrame($id, $msg, $raw)) {
                $this->drop($id);
                return;
            }
        }
    }

    /** @param array<string, mixed> $msg */
    private function onFrame(int $id, array $msg, string $raw): bool
    {
        $c = &$this->conns[$id];
        if ($c['state'] === 'hello') {
            $proof = $msg['proof'] ?? null;
            if (($msg['t'] ?? null) !== 'hello' || !is_string($proof)
                || !hash_equals($this->proof('gateway', $c['nonce']), $proof)) {
                return false;
            }
            $c['state'] = 'ready';
            return $this->write($c['sock'], ['t' => 'ready', 'proof' => $this->proof('unit', $c['nonce'])]);
        }
        if (($msg['t'] ?? null) === 'ops' && is_int($msg['id'] ?? null)) {
            return $this->write($c['sock'], ['t' => 'ops', 'id' => $msg['id'], 'ops' => $this->operations()]);
        }
        if (($msg['t'] ?? null) !== 'call' || !is_int($msg['id'] ?? null)) {
            return false;
        }
        return $this->write($c['sock'], $this->dispatch($msg, $raw));
    }

    private function proof(string $role, string $nonce): string
    {
        return hash_hmac('sha256', 'seha-unit/' . $role . $nonce, $this->token);
    }

    /**
     * @param array<string, mixed> $msg
     * @return array<string, mixed>
     */
    private function dispatch(array $msg, string $raw): array
    {
        $out = ['t' => 'result', 'id' => $msg['id'], 'ok' => false];
        $op = $msg['op'] ?? null;
        $h = is_string($op) ? ($this->handlers[$op] ?? null) : null;
        if ($h === null) {
            return $out + ['error' => ['kind' => 'resource.not_found', 'message' => 'unknown operation']];
        }
        $deadline = $msg['deadline_ms'] ?? 0;
        if (!is_int($deadline) || $deadline <= 0 || $deadline > 60000) {
            return $out + ['error' => ['kind' => 'request.malformed', 'message' => 'invalid deadline']];
        }
        if (isset($this->inputs[$op])) {
            $obj = json_decode($raw, false, StrictJson::MAX_DEPTH, JSON_BIGINT_AS_STRING);
            [$clean, $errs] = $this->inputs[$op]->validate($obj->input ?? null);
            if ($errs !== null) {
                return $out + ['error' => ['kind' => 'input.invalid', 'message' => 'invalid input', 'fields' => $errs]];
            }
            $msg['input'] = json_decode(json_encode($clean), true);
        }
        try {
            $req = Request::fromMessage($msg);
            $data = $h($req);
            // Contract outputs are objects at the root; PHP cannot tell an empty
            // list from an empty map, so an empty root array is sent as {}.
            if ($data === []) {
                $data = new \stdClass();
            }
            $res = ['t' => 'result', 'id' => $msg['id'], 'ok' => true, 'data' => $data];
            if ($req->listPage() !== null) {
                $res['page'] = $req->listPage();
            }
            return $res;
        } catch (UnitError $e) {
            $err = ['kind' => $e->kind, 'message' => $e->getMessage()];
            if ($e->fields !== []) {
                $err['fields'] = $e->fields;
            }
            return $out + ['error' => $err];
        } catch (\Throwable $e) {
            // Internal details stay in the unit's log, never in the response.
            error_log('seha unit: handler ' . $op . ' failed: ' . $e::class);
            return $out + ['error' => ['kind' => 'system.fault', 'message' => 'unit handler failed']];
        }
    }

    /**
     * @param resource $s
     * @param array<string, mixed> $msg
     */
    private function write($s, array $msg): bool
    {
        $json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false || strlen($json) > self::MAX_FRAME) {
            return false;
        }
        $frame = pack('N', strlen($json)) . $json;
        for ($off = 0; $off < strlen($frame);) {
            $n = @fwrite($s, substr($frame, $off));
            if ($n === false || $n === 0) {
                return false;
            }
            $off += $n;
        }
        return true;
    }
}
