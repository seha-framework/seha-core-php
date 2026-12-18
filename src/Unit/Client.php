<?php

declare(strict_types=1);

namespace Seha\Unit;

use Seha\I18n;

/**
 * Calls the operations of another unit through its socket, after the mutual
 * handshake (the caller takes the gateway's side).
 */
final class Client
{
    private int $next = 0;

    public function __construct(private readonly string $path, private readonly string $token)
    {
        if (strlen($token) !== 32) {
            throw new \InvalidArgumentException('unit token must be 32 bytes');
        }
    }

    private static function proof(string $token, string $role, string $nonce): string
    {
        return hash_hmac('sha256', "seha-unit/$role" . $nonce, $token);
    }

    /** @param resource $s */
    private static function recv($s, int $n): string
    {
        $b = '';
        while (strlen($b) < $n) {
            $chunk = fread($s, $n - strlen($b));
            if ($chunk === false || $chunk === '') {
                throw new \RuntimeException('unit closed the connection');
            }
            $b .= $chunk;
        }
        return $b;
    }

    /** @param resource $s @return array<string, mixed> */
    private static function read($s): array
    {
        $n = unpack('N', self::recv($s, 4))[1];
        if ($n > 1 << 20) {
            throw new \RuntimeException('frame too large');
        }
        $v = json_decode(self::recv($s, $n), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($v)) {
            throw new \RuntimeException('frame is not an object');
        }
        return $v;
    }

    /** @param resource $s @param array<string, mixed> $msg */
    private static function send($s, array $msg): void
    {
        $body = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        fwrite($s, pack('N', strlen($body)) . $body);
    }

    /**
     * Returns the data of the operation; a refused call throws UnitError
     * (system.unavailable when the unit cannot be reached).
     */
    /**
     * An authenticated connection.
     *
     * @return resource
     * @throws \RuntimeException|\JsonException
     */
    private function connect()
    {
        $s = @stream_socket_client('unix://' . $this->path, $errno, $errstr, 2.0);
        if ($s === false) {
            throw new \RuntimeException('unit unreachable');
        }
        try {
            stream_set_timeout($s, 2);
            $ch = self::read($s);
            $nonce = base64_decode(strtr((string) ($ch['nonce'] ?? ''), '-_', '+/') . '=', true);
            if (($ch['t'] ?? '') !== 'challenge' || ($ch['v'] ?? 0) !== 1 || $nonce === false || strlen($nonce) !== 32) {
                throw new \RuntimeException('bad challenge');
            }
            self::send($s, ['t' => 'hello', 'proof' => self::proof($this->token, 'gateway', $nonce)]);
            $ready = self::read($s);
            if (($ready['t'] ?? '') !== 'ready' || !hash_equals(self::proof($this->token, 'unit', $nonce), (string) ($ready['proof'] ?? ''))) {
                throw new \RuntimeException('bad proof');
            }
            return $s;
        } catch (\Throwable $e) {
            fclose($s);
            throw $e;
        }
    }

    /**
     * The operations the unit serves.
     *
     * @return list<string>
     * @throws \RuntimeException|\JsonException when the unit cannot tell
     */
    public function operations(): array
    {
        $s = $this->connect();
        try {
            $id = ++$this->next;
            self::send($s, ['t' => 'ops', 'id' => $id]);
            $res = self::read($s);
            if (($res['t'] ?? '') !== 'ops' || ($res['id'] ?? null) !== $id || !is_array($res['ops'] ?? null)) {
                throw new \RuntimeException('unit protocol violation');
            }
            return array_values(array_filter($res['ops'], 'is_string'));
        } finally {
            fclose($s);
        }
    }

    /**
     * Asks every unit serving one of $models (other than $me) for its
     * operations, waiting up to $wait seconds for it to answer. Returns the
     * errors: an unreachable unit, or one missing a route given to it or an
     * operation of its models.
     *
     * @param array<string, array<string, mixed>> $models
     * @param array<string, string> $routes route id => owning unit
     * @return list<string>
     */
    public static function checkUnits(string $root, array $models, string $me, float $wait = 10.0, array $routes = []): array
    {
        $want = [];
        foreach ($routes as $id => $owner) {
            if ($owner !== '' && $owner !== $me) {
                $want[$owner][] = (string) $id;
            }
        }
        ksort($models);
        foreach ($models as $name => $m) {
            $owner = (string) ($m['unit'] ?? '');
            if ($owner !== '' && $owner !== $me) {
                foreach (['find', 'list', 'create', 'update', 'delete'] as $op) {
                    $want[$owner][] = "model:$name.$op";
                }
            }
        }
        if ($want === []) {
            return [];
        }
        ksort($want);
        $token = Server::tokenFromEnv();
        $errs = [];
        foreach ($want as $owner => $ops) {
            $cl = new self("$root/var/run/$owner.sock", $token);
            $deadline = microtime(true) + $wait;
            $served = null;
            $last = '-';
            while ($served === null) {
                try {
                    $served = $cl->operations();
                } catch (\RuntimeException | \JsonException $e) {
                    $last = $e->getMessage();
                    if (microtime(true) > $deadline) {
                        break;
                    }
                    usleep(100000);
                }
            }
            if ($served === null) {
                $errs[] = I18n::f('unit %s is unreachable: %v', $owner, $last);
                continue;
            }
            $missing = array_values(array_diff($ops, $served));
            if ($missing !== []) {
                $errs[] = I18n::f('unit %s does not serve %s', $owner, implode(', ', $missing));
            }
        }
        return $errs;
    }

    /**
     * Returns the data of the operation; a refused call throws UnitError
     * (system.unavailable when the unit cannot be reached).
     */
    public function call(string $op, mixed $input = null, float $timeout = 10.0): mixed
    {
        return $this->request($op, '', null, [], [], $input, $timeout)['data'] ?? null;
    }

    /**
     * Sends one call and returns the result message (data, page); a refused
     * call throws UnitError (system.unavailable when the unit cannot be reached).
     *
     * @param array{sub: string, scopes: list<string>, exp: string}|null $principal
     */
    public function request(string $op, string $trace, ?array $principal, array $params, array $query, mixed $input,
        float $timeout): array
    {
        try {
            $s = $this->connect();
        } catch (\RuntimeException | \JsonException) {
            throw new UnitError('system.unavailable', 'unit unreachable');
        }
        try {
            stream_set_timeout($s, (int) ceil($timeout));
            $id = ++$this->next;
            self::send($s, ['t' => 'call', 'id' => $id, 'op' => $op, 'trace' => $trace, 'deadline_ms' => (int) ($timeout * 1000),
                'principal' => $principal, 'params' => (object) $params, 'query' => (object) $query,
                'input' => $input ?? new \stdClass()]);
            $res = self::read($s);
            if (($res['t'] ?? '') !== 'result' || ($res['id'] ?? null) !== $id) {
                throw new \RuntimeException('unit protocol violation');
            }
        } catch (\RuntimeException | \JsonException) {
            throw new UnitError('system.unavailable', 'unit unreachable');
        } finally {
            fclose($s);
        }
        if (($res['ok'] ?? false) !== true) {
            $e = is_array($res['error'] ?? null) ? $res['error'] : [];
            throw new UnitError((string) ($e['kind'] ?? 'system.fault'), '', is_array($e['fields'] ?? null) ? $e['fields'] : []);
        }
        return $res;
    }
}
