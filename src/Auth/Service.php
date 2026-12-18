<?php

declare(strict_types=1);

namespace Seha\Auth;

use Seha\Data\Db;
use Seha\Gateway\Authenticator;
use Seha\Gateway\Call;
use Seha\Gateway\Gateway;
use Seha\Gateway\GatewayError;
use Seha\Gateway\HttpRequest;
use Seha\Gateway\PageSessions;
use Seha\Gateway\Principal;

/**
 * Sessions: PASETO v4.public access tokens, rotating refresh tokens with reuse
 * detection, revocation, CSRF for cookie transport, login lockout. Tables,
 * token format and hashes are the Go core's: both cores serve the same accounts.
 */
final class Service implements Authenticator, PageSessions
{
    public const REFRESH_COOKIE = '__Host-seha_rt';
    private const MAX_TOKEN = 4096;
    private const MAX_FOOTER = 256;
    private const REFRESH_PREFIX = 'seha_rt_';
    private const MAX_REFRESH = 64;
    private const CSRF_NONCE = 16;

    private readonly Keys $keys;
    public readonly Password $hasher;
    private readonly string $refreshKey;
    private readonly string $csrfKey;
    private readonly string $pageSessionKey;

    public function __construct(private readonly Gateway $gw, private readonly Db $db)
    {
        $cfg = $gw->config;
        $dir = (string) $cfg->get('tokens', 'key_dir');
        $this->keys = Keys::load(str_starts_with($dir, '/') ? $dir : $gw->root . '/' . $dir);
        $this->hasher = new Password(
            (int) $cfg->get('password', 'memory_kib'), (int) $cfg->get('password', 'iterations'),
            (int) $cfg->get('password', 'parallelism'), (int) $cfg->get('password', 'min_length'),
            (int) $cfg->get('password', 'max_length'),
        );
        $this->refreshKey = $this->keys->derive('refresh');
        $this->csrfKey = $this->keys->derive('csrf');
        $this->pageSessionKey = $this->keys->derive('page-session');
    }

    /** Routes this service serves when the contract declares them. */
    public const ROUTES = ['auth.login', 'auth.refresh', 'auth.logout', 'auth.logout_all', 'auth.register'];

    /** Attaches the auth.* handlers declared by the contract. */
    /** The key that signs list cursors. */
    public function cursorKey(): string
    {
        return $this->keys->derive('page-cursor');
    }

    public function register(): void
    {
        $this->gw->useAuthenticator($this);
        $this->gw->usePageKey($this->keys->derive('page-csrf'));
        $this->gw->usePageSessions($this);
        $handlers = [
            'auth.login' => $this->login(...), 'auth.refresh' => $this->refresh(...),
            'auth.logout' => $this->logout(...), 'auth.logout_all' => $this->logoutAll(...),
            'auth.register' => $this->registerAccount(...),
        ];
        foreach ($this->gw->contract->routes as $r) {
            if (isset($handlers[$r->handler])) {
                $this->gw->handle($r->handler, $handlers[$r->handler]);
                unset($handlers[$r->handler]);
            }
        }
    }

    // ── time ────────────────────────────────────────────────────────────────

    /** Same text as the Go core's time.Time.String() for UTC, so both cores compare rows alike. */
    private function dbTime(float $t): string
    {
        if ($this->db->driver === 'postgres') {
            return gmdate('Y-m-d H:i:s', (int) floor($t)) . sprintf('.%06d', (int) round(fmod($t, 1) * 1e6) % 1000000) . '+00:00';
        }
        if ($this->db->driver === 'mysql') {
            return gmdate('Y-m-d H:i:s', (int) floor($t)) . sprintf('.%06d', (int) round(fmod($t, 1) * 1e6) % 1000000);
        }
        $frac = rtrim(sprintf('%06d', (int) round(fmod($t, 1) * 1e6) % 1000000), '0');
        return gmdate('Y-m-d H:i:s', (int) floor($t)) . ($frac !== '' ? ".$frac" : '') . ' +0000 UTC';
    }

    private static function parseTime(string $s): ?float
    {
        if (preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})[ T]([0-9]{2}:[0-9]{2}:[0-9]{2})(\.[0-9]{1,9})?(?: ?(Z|[+-][0-9]{2}(?::?[0-9]{2})?)(?: UTC)?)?$/D', $s, $m) !== 1) {
            return null;
        }
        $zone = ($m[4] ?? '') === '' || $m[4] === 'Z' ? '+00:00' : $m[4];
        if (strlen($zone) === 3) {
            $zone .= ':00';
        }
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:sP', "{$m[1]} {$m[2]}$zone");
        return $d === false ? null : $d->getTimestamp() + (float) ('0' . ($m[3] ?? ''));
    }

    private static function rfc3339(float $t): string
    {
        $frac = rtrim(sprintf('%06d', (int) round(fmod($t, 1) * 1e6) % 1000000), '0');
        return gmdate('Y-m-d\TH:i:s', (int) floor($t)) . ($frac !== '' ? ".$frac" : '') . 'Z';
    }

    private static function randomToken(int $n): string
    {
        return Paseto::b64(random_bytes($n));
    }

    // ── access tokens ───────────────────────────────────────────────────────

    private function implicit(): string
    {
        return 'seha:' . $this->gw->config->get('tokens', 'audience');
    }

    /** @param list<string> $scopes */
    public function issueAccess(string $sub, array $scopes): string
    {
        $cfg = $this->gw->config;
        $now = $this->gw->now();
        $exp = $now + (float) $cfg->get('tokens', 'access_ttl');
        $msg = json_encode([
            'iss' => $cfg->get('tokens', 'issuer'), 'aud' => $cfg->get('tokens', 'audience'), 'sub' => $sub,
            'iat' => self::rfc3339($now), 'nbf' => self::rfc3339($now), 'exp' => self::rfc3339($exp),
            'jti' => self::randomToken(16), 'scp' => array_values($scopes),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$kid, $sk] = $this->keys->active();
        return Paseto::sign($sk, $msg, json_encode(['kid' => $kid], JSON_THROW_ON_ERROR), $this->implicit());
    }

    public function authenticate(HttpRequest $req): Principal
    {
        $h = $req->headerValues('authorization');
        if ($h === []) {
            throw new GatewayError('auth.missing');
        }
        if (count($h) > 1 || preg_match('/^bearer (\S+)$/Di', $h[0], $m) !== 1) {
            throw new GatewayError('auth.invalid');
        }
        return $this->verifyAccess($m[1]);
    }

    public function verifyAccess(string $token): Principal
    {
        $invalid = new GatewayError('auth.invalid');
        if (strlen($token) > self::MAX_TOKEN) {
            throw $invalid;
        }
        $fraw = Paseto::footer($token, self::MAX_FOOTER);
        $f = $fraw === null ? null : self::strictObject($fraw, ['kid']);
        if ($f === null || !is_string($f['kid'] ?? null)) {
            throw $invalid;
        }
        $pk = $this->keys->publicKey($f['kid']);
        $msg = $pk === null ? null : Paseto::verify($pk, $token, $this->implicit());
        $c = $msg === null ? null : self::strictObject($msg, ['iss', 'aud', 'sub', 'iat', 'nbf', 'exp', 'jti', 'scp']);
        $cfg = $this->gw->config;
        if ($c === null || ($c['iss'] ?? null) !== $cfg->get('tokens', 'issuer') || ($c['aud'] ?? null) !== $cfg->get('tokens', 'audience')
            || !is_string($c['sub'] ?? null) || $c['sub'] === '' || !is_string($c['jti'] ?? null) || $c['jti'] === ''
            || !is_array($c['scp'] ?? []) || array_filter($c['scp'] ?? [], 'is_string') !== ($c['scp'] ?? [])) {
            throw $invalid;
        }
        $iat = is_string($c['iat'] ?? null) ? self::parseRfc3339($c['iat']) : null;
        $nbf = is_string($c['nbf'] ?? null) ? self::parseRfc3339($c['nbf']) : null;
        $exp = is_string($c['exp'] ?? null) ? self::parseRfc3339($c['exp']) : null;
        if ($iat === null || $nbf === null || $exp === null) {
            throw $invalid;
        }
        $now = $this->gw->now();
        $skew = (float) $cfg->get('tokens', 'clock_skew', 0.0);
        if ($iat > $now + $skew || $nbf > $now + $skew || $exp - $iat > 3600) {
            throw $invalid;
        }
        if (!($now - $skew < $exp)) {
            throw new GatewayError('auth.expired');
        }
        try {
            $revoked = $this->revoked($c['jti'], $c['sub'], $iat);
        } catch (\Throwable $e) {
            throw new GatewayError('system.unavailable', '', [], 0, $e);
        }
        if ($revoked) {
            throw new GatewayError('auth.revoked');
        }
        return new Principal($c['sub'], array_values($c['scp'] ?? []), $c['jti'], $exp);
    }

    private static function parseRfc3339(string $s): ?float
    {
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?(Z|[+-][0-9]{2}:[0-9]{2})$/D', $s) !== 1) {
            return null;
        }
        return self::parseTime($s);
    }

    /**
     * Decodes a JSON object whose keys are all in $allowed (unknown fields refused).
     *
     * @param list<string> $allowed
     * @return array<string, mixed>|null
     */
    private static function strictObject(string $json, array $allowed): ?array
    {
        $v = \Seha\Unit\StrictJson::decode($json);
        if (!is_array($v) || ($v !== [] && array_is_list($v)) || array_diff(array_keys($v), $allowed) !== []) {
            return null;
        }
        return $v;
    }

    private function revoked(string $jti, string $sub, float $iat): bool
    {
        $row = $this->db->first('SELECT "until" FROM seha_revoked_tokens WHERE jti = ?', [$jti]);
        if ($row !== null && (self::parseTime((string) $row['until']) ?? INF) > microtime(true)) {
            return true;
        }
        $row = $this->db->first('SELECT revoked_before FROM seha_revoked_subjects WHERE subject = ?', [$sub]);
        return $row !== null && $iat < (self::parseTime((string) $row['revoked_before']) ?? INF);
    }

    // ── accounts ────────────────────────────────────────────────────────────

    /** @return array{id: string, email: string, hash: string, scopes: list<string>, disabled: bool}|null */
    private function account(string $col, string $value): ?array
    {
        $sql = $col === 'email'
            ? 'SELECT id, email, password_hash, scopes, disabled FROM accounts WHERE email = ?'
            : 'SELECT id, email, password_hash, scopes, disabled FROM accounts WHERE id = ?';
        $r = $this->db->first($sql, [$value]);
        if ($r === null) {
            return null;
        }
        $scopes = trim((string) ($r['scopes'] ?? ''));
        return ['id' => (string) $r['id'], 'email' => (string) $r['email'], 'hash' => (string) $r['password_hash'],
            'scopes' => $scopes === '' ? [] : array_values(array_filter(explode(' ', $scopes))), 'disabled' => (bool) $r['disabled']];
    }

    /** @param list<string> $scopes */
    public function createAccount(string $email, string $password, array $scopes = []): string
    {
        $id = self::newId($this->gw->now());
        $this->db->exec('INSERT INTO accounts (id, email, password_hash, scopes, disabled) VALUES (?, ?, ?, ?, ?)',
            [$id, strtolower($email), $this->hasher->hash($password), implode(' ', $scopes), false]);
        return $id;
    }

    public static function newId(float $now): string
    {
        $ms = (int) floor($now * 1000);
        $b = '';
        for ($i = 5; $i >= 0; $i--) {
            $b .= chr(($ms >> (8 * $i)) & 0xff);
        }
        $b .= random_bytes(10);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x70);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    // ── handlers ────────────────────────────────────────────────────────────

    private function rateCheck(string $key): void
    {
        $rate = $this->gw->config->get('rate', 'auth_account');
        if ($rate === null) {
            return;
        }
        $d = $this->gw->state->hit($key, $rate, $this->gw->now());
        if (!$d['allowed']) {
            throw new GatewayError('rate.exceeded', '', [], $d['retry']);
        }
    }

    /**
     * Checks an email and a password with the per-account quota, the lockout
     * and the constant-time path of a missing account.
     *
     * @return array{id: string, email: string, hash: string, scopes: list<string>, disabled: bool}
     */
    private function checkCredentials(string $ip, string $email, string $pw): array
    {
        $now = $this->gw->now();
        $email = strtolower($email);
        $this->rateCheck("account|$email");
        $lockKey = "$email|$ip";
        if (($w = $this->gw->state->lockWait($lockKey, $now)) > 0) {
            throw new GatewayError('rate.exceeded', '', [], $w);
        }
        $acct = $this->account('email', $email);
        if ($acct === null || $acct['disabled']) {
            $this->hasher->dummy($pw);
            $this->gw->state->lockFail($lockKey, $now);
            throw new GatewayError('auth.invalid', 'Invalid credentials.');
        }
        [$ok, $rehash] = $this->hasher->verify($acct['hash'], $pw);
        if (!$ok) {
            $this->gw->state->lockFail($lockKey, $now);
            throw new GatewayError('auth.invalid', 'Invalid credentials.');
        }
        $this->gw->state->lockReset($lockKey);
        if ($rehash && $this->hasher->checkPolicy($pw)) {
            try {
                $this->db->exec('UPDATE accounts SET password_hash = ? WHERE id = ?', [$this->hasher->hash($pw), $acct['id']]);
            } catch (\Throwable) {
            }
        }
        return $acct;
    }

    private function login(Call $c): array
    {
        $in = $c->input();
        $transport = (string) ($in['transport'] ?? '') ?: 'cookie';
        $now = $this->gw->now();
        $acct = $this->checkCredentials($c->clientIp, (string) ($in['email'] ?? ''), (string) ($in['password'] ?? ''));
        $family = self::randomToken(16);
        return $this->issue($c, $acct, $family, $transport, $now + (float) $this->gw->config->get('tokens', 'refresh_ttl_absolute'));
    }

    /** @param array{id: string, scopes: list<string>} $acct */
    private function issue(Call $c, array $acct, string $family, string $transport, float $familyExp): array
    {
        $access = $this->issueAccess($acct['id'], $acct['scopes']);
        $now = $this->gw->now();
        $rt = self::REFRESH_PREFIX . self::randomToken(32);
        $exp = min($now + (float) $this->gw->config->get('tokens', 'refresh_ttl_sliding'), $familyExp);
        $this->db->exec('INSERT INTO seha_refresh (hash, family, subject, transport, expires_at, family_expires_at, used, revoked) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->hashRefresh($rt), $family, $acct['id'], $transport, $this->dbTime($exp), $this->dbTime($familyExp), false, false]);
        $out = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => (int) $this->gw->config->get('tokens', 'access_ttl')];
        if ($transport === 'cookie') {
            $c->setCookie(self::cookie($rt, (int) floor($exp - $now)));
            $out['csrf_token'] = $this->csrfToken($rt);
        } else {
            $out['refresh_token'] = $rt;
        }
        return $out;
    }

    private static function cookie(string $value, int $maxAge): string
    {
        return self::REFRESH_COOKIE . '=' . $value . '; Path=/; Max-Age=' . ($value === '' ? 0 : $maxAge)
            . ($value === '' ? '; Expires=Thu, 01 Jan 1970 00:00:00 GMT' : '') . '; HttpOnly; Secure; SameSite=Strict';
    }

    private function hashRefresh(string $tok): string
    {
        return hash_hmac('sha256', $tok, $this->refreshKey);
    }

    private static function validRefresh(string $t): bool
    {
        return strlen($t) <= self::MAX_REFRESH && str_starts_with($t, self::REFRESH_PREFIX);
    }

    /** @return array{0: string, 1: string} token, transport */
    private static function presented(Call $c, string $body): array
    {
        $cookie = $c->http->cookie(self::REFRESH_COOKIE);
        if ($cookie !== null && $body !== '') {
            throw new GatewayError('request.malformed', 'A single refresh token is expected.');
        }
        if ($cookie !== null) {
            return [$cookie, 'cookie'];
        }
        return $body !== '' ? [$body, 'body'] : ['', ''];
    }

    /**
     * Marks a refresh token used. Returns [record, outcome]; outcome is '' on success,
     * or unknown, revoked, reused, expired.
     *
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    private function consume(string $hash): array
    {
        $now = $this->gw->now();
        [$rec, $outcome] = $this->db->transaction(function (Db $db) use ($hash, $now): array {
            $sql = 'SELECT family, subject, transport, expires_at, family_expires_at, used, revoked FROM seha_refresh WHERE hash = ?'
                . ($db->lockRows() ? ' FOR UPDATE' : '');
            $r = $db->first($sql, [$hash]);
            if ($r === null) {
                return [null, 'unknown'];
            }
            if ((bool) $r['revoked']) {
                return [$r, 'revoked'];
            }
            if ((bool) $r['used']) {
                $db->exec('UPDATE seha_refresh SET revoked = ? WHERE family = ?', [true, $r['family']]);
                return [$r, 'reused'];
            }
            $exp = self::parseTime((string) $r['expires_at']) ?? 0.0;
            $fexp = self::parseTime((string) $r['family_expires_at']) ?? 0.0;
            if (!($now < $exp) || !($now < $fexp)) {
                return [$r, 'expired'];
            }
            $db->exec('UPDATE seha_refresh SET used = ? WHERE hash = ?', [true, $hash]);
            return [$r, ''];
        });
        if ($outcome === '') {
            try {
                $this->db->exec('DELETE FROM seha_refresh WHERE family_expires_at < ?', [$this->dbTime($now)]);
            } catch (\Throwable) {
            }
        }
        return [$rec, $outcome];
    }

    private function refresh(Call $c): array
    {
        [$rt, $transport] = self::presented($c, (string) ($c->input()['refresh_token'] ?? ''));
        if ($rt === '') {
            throw new GatewayError('auth.missing');
        }
        if (!self::validRefresh($rt)) {
            throw new GatewayError('auth.invalid');
        }
        [$rec, $outcome] = $this->consume($this->hashRefresh($rt));
        switch ($outcome) {
            case 'reused':
                $this->revokeSubject((string) $rec['subject']);
                throw new GatewayError('auth.revoked');
            case 'revoked':
                throw new GatewayError('auth.revoked');
            case 'expired':
                throw new GatewayError('auth.expired');
            case 'unknown':
                throw new GatewayError('auth.invalid');
        }
        if ($rec['transport'] !== $transport) {
            $this->db->exec('UPDATE seha_refresh SET revoked = ? WHERE family = ?', [true, $rec['family']]);
            throw new GatewayError('auth.invalid');
        }
        $acct = $this->account('id', (string) $rec['subject']);
        if ($acct === null || $acct['disabled']) {
            $this->db->exec('UPDATE seha_refresh SET revoked = ? WHERE family = ?', [true, $rec['family']]);
            throw new GatewayError('auth.revoked');
        }
        return $this->issue($c, $acct, (string) $rec['family'], (string) $rec['transport'],
            self::parseTime((string) $rec['family_expires_at']) ?? $this->gw->now());
    }

    private function revokeSubject(string $sub): void
    {
        $sql = $this->db->driver === 'mysql'
            ? 'INSERT INTO seha_revoked_subjects (subject, revoked_before) VALUES (?, ?) ON DUPLICATE KEY UPDATE revoked_before = VALUES(revoked_before)'
            : 'INSERT INTO seha_revoked_subjects (subject, revoked_before) VALUES (?, ?) ON CONFLICT (subject) DO UPDATE SET revoked_before = excluded.revoked_before';
        $this->db->exec($sql, [$sub, $this->dbTime($this->gw->now())]);
    }

    private function logout(Call $c): array
    {
        $p = $c->principal;
        $sql = $this->db->driver === 'mysql'
            ? 'INSERT INTO seha_revoked_tokens (jti, "until") VALUES (?, ?) ON DUPLICATE KEY UPDATE "until" = VALUES("until")'
            : 'INSERT INTO seha_revoked_tokens (jti, until) VALUES (?, ?) ON CONFLICT (jti) DO UPDATE SET until = excluded.until';
        $this->db->exec($sql, [$p->tokenId, $this->dbTime($p->expiresAt)]);
        [$rt, $transport] = self::presented($c, (string) ($c->input()['refresh_token'] ?? ''));
        if ($rt !== '' && self::validRefresh($rt)) {
            [$rec, $outcome] = $this->consume($this->hashRefresh($rt));
            if ($outcome !== 'unknown' && $rec !== null && $rec['subject'] === $p->subject) {
                $this->db->exec('UPDATE seha_refresh SET revoked = ? WHERE family = ?', [true, $rec['family']]);
            }
        }
        if ($transport === 'cookie') {
            $c->setCookie(self::cookie('', 0));
        }
        return ['revoked' => true];
    }

    private function logoutAll(Call $c): array
    {
        $sub = $c->principal->subject;
        $this->revokeSubject($sub);
        $this->db->exec('UPDATE seha_refresh SET revoked = ? WHERE subject = ?', [true, $sub]);
        if ($this->gw->hasPages()) {
            $this->db->exec('DELETE FROM seha_page_sessions WHERE subject = ?', [$sub]);
        }
        if ($c->http->cookie(self::REFRESH_COOKIE) !== null) {
            $c->setCookie(self::cookie('', 0));
        }
        return ['revoked' => true];
    }

    // ── page sessions ───────────────────────────────────────────────────────

    private function hashPage(string $value): string
    {
        return hash_hmac('sha256', $value, $this->pageSessionKey);
    }

    public function verify(string $ip, string $email, string $password): string
    {
        return $this->checkCredentials($ip, $email, $password)['id'];
    }

    public function open(string $subject): string
    {
        $now = $this->gw->now();
        $value = self::randomToken(32);
        $abs = $now + (float) $this->gw->config->get('tokens', 'refresh_ttl_absolute');
        $exp = min($now + (float) $this->gw->config->get('tokens', 'refresh_ttl_sliding'), $abs);
        $this->db->exec('INSERT INTO seha_page_sessions (hash, subject, expires_at, absolute_expires_at) VALUES (?, ?, ?, ?)',
            [$this->hashPage($value), $subject, $this->dbTime($exp), $this->dbTime($abs)]);
        return $value;
    }

    public function lookup(string $value): ?Principal
    {
        if (strlen($value) !== 43 || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            return null;
        }
        $hash = $this->hashPage($value);
        $r = $this->db->first('SELECT subject, expires_at, absolute_expires_at FROM seha_page_sessions WHERE hash = ?', [$hash]);
        if ($r === null) {
            return null;
        }
        $now = $this->gw->now();
        $exp = self::parseTime((string) $r['expires_at']) ?? 0.0;
        $abs = self::parseTime((string) $r['absolute_expires_at']) ?? 0.0;
        if ($now >= $exp || $now >= $abs) {
            $this->deletePage($hash);
            return null;
        }
        $acct = $this->account('id', (string) $r['subject']);
        if ($acct === null || $acct['disabled']) {
            $this->deletePage($hash);
            return null;
        }
        $sliding = (float) $this->gw->config->get('tokens', 'refresh_ttl_sliding');
        if ($exp - $now < $sliding / 2) {
            $this->db->exec('UPDATE seha_page_sessions SET expires_at = ? WHERE hash = ?', [$this->dbTime(min($now + $sliding, $abs)), $hash]);
        }
        return new Principal($acct['id'], $acct['scopes'], '', $abs);
    }

    public function close(string $value): void
    {
        $this->deletePage($this->hashPage($value));
    }

    private function deletePage(string $hash): void
    {
        $this->db->exec('DELETE FROM seha_page_sessions WHERE hash = ?', [$hash]);
        $this->db->exec('DELETE FROM seha_page_sessions WHERE absolute_expires_at < ?', [$this->dbTime($this->gw->now())]);
    }

    /** Always answers "accepted": the response never tells whether the address exists. */
    private function registerAccount(Call $c): array
    {
        $in = $c->input();
        $email = strtolower((string) ($in['email'] ?? ''));
        $pw = (string) ($in['password'] ?? '');
        $this->rateCheck("register|$email");
        if (!$this->hasher->checkPolicy($pw)) {
            throw new GatewayError('input.invalid', '', [['path' => '/password', 'rule' => 'password_policy']]);
        }
        $hash = $this->hasher->hash($pw);
        if ($this->account('email', $email) === null) {
            try {
                $this->db->exec('INSERT INTO accounts (id, email, password_hash, scopes, disabled) VALUES (?, ?, ?, ?, ?)',
                    [self::newId($this->gw->now()), $email, $hash, '', false]);
            } catch (\Throwable $e) {
                if ($this->account('email', $email) === null) {
                    throw $e;
                }
            }
        }
        return ['accepted' => true];
    }

    // ── CSRF ────────────────────────────────────────────────────────────────

    private function csrfToken(string $refresh): string
    {
        $nonce = random_bytes(self::CSRF_NONCE);
        return Paseto::b64($nonce . $this->csrfMac($nonce, $refresh));
    }

    private function csrfMac(string $nonce, string $refresh): string
    {
        return hash_hmac('sha256', $nonce . hash('sha256', $refresh, true), $this->csrfKey, true);
    }

    public function checkCsrf(HttpRequest $req, string $routeId): void
    {
        $ck = $req->cookie(self::REFRESH_COOKIE);
        if ($ck === null) {
            return;
        }
        $deny = new GatewayError('csrf.invalid');
        $origin = $req->header('origin');
        if ($origin === '' || !isset($this->gw->config->origins[$origin])) {
            throw $deny;
        }
        $site = $req->header('sec-fetch-site');
        if ($site !== '' && !in_array($site, ['same-origin', 'same-site', 'none'], true)) {
            throw $deny;
        }
        if ($routeId === 'auth.login' || $routeId === 'auth.refresh') {
            return;
        }
        $raw = Paseto::unb64($req->header('seha-csrf'));
        if ($raw === null || strlen($raw) !== self::CSRF_NONCE + 32
            || !hash_equals($this->csrfMac(substr($raw, 0, self::CSRF_NONCE), $ck), substr($raw, self::CSRF_NONCE))) {
            throw $deny;
        }
    }
}
