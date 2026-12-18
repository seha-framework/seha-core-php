<?php

declare(strict_types=1);

/*
 * lode for PHP projects. The project's ./lode script runs:
 *   php vendor/seha/core/bin/lode.php <command> [options]
 * from the project root.
 */

use Seha\Auth\Keys;
use Seha\Config\Vault;
use Seha\Auth\Password;
use Seha\Data\Deposits;
use Seha\Data\Strata;
use Seha\Gateway\Config;
use Seha\Gateway\Contract;
use Seha\Gateway\Gateway;
use Seha\I18n;

require dirname(__DIR__) . '/src/autoload.php';

const LODE_VERSION = '0.1.1';

/**
 * Starts the units of seha.toml other than this gateway (PHP, Python, or Go and Rust once built), each
 * on its owner-only socket with a fresh shared token; they stop with lode.
 */
function startUnits(string $cmd, string $root, \Seha\Gateway\Gateway $gw): void
{
    [, $me] = \Seha\Gateway\Controllers::units($root);
    $m = \Seha\Gateway\Toml::file("$root/seha.toml");
    $others = array_values(array_filter(is_array($m['unit'] ?? null) ? $m['unit'] : [],
        static fn($u) => is_array($u) && ($u['name'] ?? '') !== $me && ($u['gateway'] ?? false) !== true));
    if ($others === []) {
        return;
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    putenv("SEHA_UNIT_TOKEN=$token");
    [$driver, $url, $timeout] = $gw->dbSettings();
    $run = "$root/var/run";
    if (!is_dir($run)) {
        mkdir($run, 0o700, true);
    }
    chmod($run, 0o700);
    $procs = [];
    foreach ($others as $u) {
        $name = (string) $u['name'];
        $dir = "$root/units/$name";
        $lang = (string) ($u['lang'] ?? '');
        $cwd = $dir;
        $argv = match ($lang) {
            'python' => ['python3', '-I', "$dir/main.py"],
            'php' => [PHP_BINARY, "$dir/main.php"],
            'go', 'rust' => [buildUnit($cmd, $root, $name, $lang)],
            default => fail($cmd, sprintf(I18n::t('unit %s: lode run does not start %s units'), $name, $lang)),
        };
        if ($lang === 'go' || $lang === 'rust') {
            $cwd = $root;
        }
        $sock = "$run/$name.sock";
        $env = array_merge(getenv(), ['SEHA_UNIT_TOKEN' => $token, 'SEHA_UNIT_SOCKET' => $sock, 'SEHA_UNIT_NAME' => $name,
            'SEHA_ENV' => env(), 'SEHA_DB_DRIVER' => $driver, 'SEHA_DB_URL' => $url, 'SEHA_DB_TIMEOUT_MS' => (string) $timeout]);
        $p = proc_open($argv, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $cwd, $env);
        if ($p === false) {
            fail($cmd, sprintf(I18n::t('unit %s did not start'), $name));
        }
        $procs[] = [$name, $sock, $p];
    }
    register_shutdown_function(static function () use ($procs): void {
        foreach ($procs as [, , $p]) {
            proc_terminate($p);
        }
    });
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $sig) {
            pcntl_signal($sig, static fn() => exit(0));
        }
    }
    $deadline = microtime(true) + 10;
    foreach ($procs as [$name, $sock, $p]) {
        while (!file_exists($sock)) {
            if (!proc_get_status($p)['running'] || microtime(true) > $deadline) {
                fail($cmd, sprintf(I18n::t('unit %s did not start'), $name));
            }
            usleep(50000);
        }
    }
}

/**
 * Builds the Go or Rust unit of units/<name>/ and returns its binary, so the
 * unit starts without the toolchain checking the build again.
 */
function buildUnit(string $cmd, string $root, string $name, string $lang): string
{
    $dir = "$root/units/$name";
    $failed = static fn() => fail($cmd, sprintf(I18n::t('unit %s: build failed'), $name));
    if ($lang === 'go') {
        $exe = "$root/var/run/$name.bin";
        $p = proc_open(['go', 'build', '-o', $exe, '.'], [1 => STDOUT, 2 => STDERR], $pipes, $dir);
        if ($p === false || proc_close($p) !== 0) {
            $failed();
        }
        return $exe;
    }
    $p = proc_open(['cargo', 'build', '--quiet', '--message-format=json-render-diagnostics', '--manifest-path', "$dir/Cargo.toml"],
        [1 => ['pipe', 'w'], 2 => STDERR], $pipes, $root);
    if ($p === false) {
        $failed();
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($p) !== 0) {
        $failed();
    }
    $exe = '';
    foreach (explode("\n", $out) as $line) {
        $m = json_decode($line, true);
        if (is_array($m) && ($m['reason'] ?? '') === 'compiler-artifact' && is_string($m['executable'] ?? null)) {
            $exe = $m['executable'];
        }
    }
    return $exe !== '' ? $exe : $failed();
}

/** @return list<int> the direct children of a process, read from ps. */
function childPids(int $pid): array
{
    $out = [];
    $p = @proc_open(['ps', '-A', '-o', 'pid=,ppid='], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($p === false) {
        return $out;
    }
    foreach (explode("\n", (string) stream_get_contents($pipes[1])) as $line) {
        $f = preg_split('/\s+/', trim($line));
        if (count($f) === 2 && (int) $f[1] === $pid) {
            $out[] = (int) $f[0];
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    return $out;
}

/**
 * Aligns rows the way Go's tabwriter does (three spaces between columns).
 *
 * @param list<list<string>> $rows
 */
function columns(array $rows): string
{
    $w = [];
    foreach ($rows as $r) {
        foreach ($r as $i => $c) {
            $w[$i] = max($w[$i] ?? 0, mb_strlen($c));
        }
    }
    $lines = [];
    foreach ($rows as $r) {
        $line = '';
        foreach ($r as $i => $c) {
            $line .= $i < count($r) - 1 ? $c . str_repeat(' ', $w[$i] - mb_strlen($c) + 3) : $c;
        }
        $lines[] = $line;
    }
    return implode("\n", $lines);
}

function out(string $s): void
{
    fwrite(STDOUT, $s . "\n");
}

function fail(string $cmd, string $msg): never
{
    fwrite(STDERR, ($cmd === '' ? I18n::t('lode: ') : sprintf(I18n::t('lode %s: '), $cmd)) . $msg . "\n");
    exit(1);
}

/** @return array{0: array<string, string|true>, 1: list<string>} options, positional arguments */
function options(array $args, array $withValue): array
{
    $opts = [];
    $pos = [];
    for ($i = 0; $i < count($args); $i++) {
        $a = $args[$i];
        if (!str_starts_with($a, '--')) {
            $pos[] = $a;
            continue;
        }
        $name = substr($a, 2);
        if (str_contains($name, '=')) {
            [$name, $v] = explode('=', $name, 2);
            $opts[$name] = $v;
        } elseif (in_array($name, $withValue, true)) {
            if (!isset($args[$i + 1])) {
                throw new InvalidArgumentException("--$name needs a value");
            }
            $opts[$name] = $args[++$i];
        } else {
            $opts[$name] = true;
        }
    }
    return [$opts, $pos];
}

function env(): string
{
    $e = (string) getenv('SEHA_ENV');
    return $e !== '' ? $e : 'local';
}

function gateway(string $root): Gateway
{
    return Gateway::boot($root, env(), null, ':memory:');
}

function readSecret(string $prompt): string
{
    fwrite(STDERR, $prompt);
    $tty = stream_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo 2>/dev/null');
        fwrite(STDERR, "\n");
    }
    return rtrim((string) $line, "\r\n");
}

function usage(): void
{
    out(I18n::t(<<<TXT
    lode — project commands (PHP core)

      run [--port N] [--host IP]      local server (php -S, several processes)
      routes                          routes, access and rates
      keys:rotate                     new signing key
      account:new --email E [--scopes a:b,c:d]   account (password read without echo)
      db:create                       create the database when missing (MySQL; refused in prod)
      quarry [--port N]               database console on 127.0.0.1 (refused in prod)
      strata:new NAME                 new stratum in data/strata/
      strata:lay [--to ID] [--dry-run] [--accept-non-atomic]   apply migrations
      strata:sql ID                   generated SQL of a stratum
      strata:core                     state of the migrations
      strata:lift [--steps N | --batch] [--dry-run]   undo migrations
      deposit [NAME...] [--seed N]    run the seeders
      contract:check                  check contract, configuration and handlers
      contract:emit [--openapi] [--ts] [--check]   contract/emitted/openapi.json and client.d.ts
      cut route ID --method M --path /v1/... --access public|session|scope
                [--scopes a:b,c:d] [--reason "..."] [--rate 10/min/ip] [--status 201]
      cut handler ID                  handler of an existing route
      cut gallery MODEL               administration pages of a model (matcho views)
      assay [--offline] [--strict]    project audit
      sift [--all]                    empty var/cache (and var/tmp)
      vault:seal NAME [--remove]      secret read without echo, encrypted in config/vault.sealed
      vault:open [NAME]               secret names, or the value of one secret
      vault:rotate                    new vault key, secrets re-encrypted
      haul [--once]                   run the jobs of contract/jobs.toml (worker)
      haul:failed                     failed jobs
      haul:retry <id> | --all         put failed jobs back in the queue
      haul:stratum                    stratum that creates the job tables
      shift                           send the jobs of contract/shift.toml when due
      shift:list                      scheduled tasks and their next slot
      version
    TXT));
}

function projectRoot(): string
{
    $dir = getcwd() ?: '.';
    while (!is_file("$dir/seha.toml")) {
        $parent = dirname($dir);
        if ($parent === $dir) {
            fail('', I18n::t('seha.toml not found: run lode from a SEHA project'));
        }
        $dir = $parent;
    }
    return $dir;
}

function keyDir(string $root, Config $cfg): string
{
    $dir = (string) $cfg->get('tokens', 'key_dir');
    return str_starts_with($dir, '/') ? $dir : "$root/$dir";
}

I18n::setLocale(I18n::system());
$root = projectRoot();
I18n::setLocale(I18n::project($root));
if (is_file("$root/vendor/autoload.php")) {
    require_once "$root/vendor/autoload.php";
}
$argv0 = array_slice($argv, 1);
$cmd = $argv0[0] ?? 'help';
$args = array_slice($argv0, 1);

/** Vault key; in local, created on first seal. Returns [key, fromFile]. */
function vaultKey(string $root, bool $create): array
{
    $local = env() === 'local';
    $k = Vault::findKey($root, $local);
    if ($k !== null) {
        return [$k, getenv(Vault::KEY_ENV) === false || getenv(Vault::KEY_ENV) === ''];
    }
    if (!$create || !$local || Vault::exists($root)) {
        throw new RuntimeException('vault: no key (set ' . Vault::KEY_ENV . ')');
    }
    $k = Vault::newKey();
    Vault::writeKeyFile($root, $k);
    fwrite(STDERR, 'lode: ' . sprintf(I18n::t('vault key created in %s (never commit it; in production, provide it through %s)'), Vault::LOCAL_KEY_FILE, Vault::KEY_ENV) . "\n");
    return [$k, true];
}

try {
    if (!in_array($cmd, ['version', 'help', '--help', '-h'], true) && !str_starts_with($cmd, 'vault:')) {
        Vault::apply($root, env() === 'local');
    }
    switch ($cmd) {
        case 'vault:seal':
            $name = '';
            $remove = false;
            foreach ($args as $a) {
                if ($a === '--remove') {
                    $remove = true;
                } elseif ($name === '' && Vault::validName($a)) {
                    $name = $a;
                } else {
                    fail($cmd, I18n::t('usage: lode vault:seal NAME [--remove]   (NAME: A-Z, 0-9, _)'));
                }
            }
            if ($name === '') {
                fail($cmd, I18n::t('usage: lode vault:seal NAME [--remove]   (NAME: A-Z, 0-9, _)'));
            }
            [$k] = vaultKey($root, !$remove);
            $m = Vault::exists($root) ? Vault::open($root, $k) : [];
            if ($remove) {
                if (!isset($m[$name])) {
                    fail($cmd, "$name absent du coffre");
                }
                unset($m[$name]);
            } else {
                $v = readSecret(sprintf(I18n::t('value of %s: '), $name));
                if ($v === '') {
                    fail($cmd, I18n::t('empty value refused'));
                }
                $m[$name] = $v;
            }
            Vault::seal($root, $k, $m);
            out(sprintf(I18n::t('%s %s (%d secrets in %s)'), $name, $remove ? I18n::t('removed') : I18n::t('sealed'), count($m), Vault::FILE));
            break;

        case 'vault:open':
            if (count($args) > 1 || (count($args) === 1 && !Vault::validName($args[0]))) {
                fail($cmd, I18n::t('usage: lode vault:open [NAME]'));
            }
            [$k] = vaultKey($root, false);
            $m = Vault::open($root, $k);
            if (count($args) === 1) {
                if (!isset($m[$args[0]])) {
                    fail($cmd, "{$args[0]} absent du coffre");
                }
                out($m[$args[0]]);
                break;
            }
            foreach (array_keys($m) as $n) {
                out((string) $n);
            }
            break;

        case 'vault:rotate':
            if ($args !== []) {
                fail($cmd, I18n::t('usage: lode vault:rotate'));
            }
            [$k, $fromFile] = vaultKey($root, false);
            $m = Vault::open($root, $k);
            $nk = Vault::newKey();
            Vault::seal($root, $nk, $m);
            if ($fromFile) {
                try {
                    Vault::writeKeyFile($root, $nk);
                } catch (Throwable $e) {
                    fail($cmd, sprintf(I18n::t("vault re-encrypted but key not written (%s)\nnew key: %s"), $e->getMessage(), Vault::encodeKey($nk)));
                }
                out(sprintf(I18n::t('vault re-encrypted (%d secrets), new key in %s'), count($m), Vault::LOCAL_KEY_FILE));
            } else {
                out(sprintf(I18n::t("vault re-encrypted (%d secrets). Replace %s with the new key:\n%s"), count($m), Vault::KEY_ENV, Vault::encodeKey($nk)));
            }
            break;

        case 'version':
            out('lode (PHP) ' . LODE_VERSION);
            break;

        case 'help':
        case '--help':
        case '-h':
            usage();
            break;

        case 'run':
            [$o] = options($args, ['port', 'host']);
            $cfg = Config::load($root, env());
            $host = is_string($o['host'] ?? null) ? $o['host'] : (string) $cfg->get('server', 'host');
            $port = is_string($o['port'] ?? null) ? (int) $o['port'] : (int) (getenv('SEHA_PORT') ?: $cfg->get('server', 'port'));
            if ($port < 1 || $port > 65535 || @inet_pton($host) === false) {
                fail($cmd, I18n::t('invalid host or port'));
            }
            if (env() === 'local' && !is_file(keyDir($root, $cfg) . '/secret.key')) {
                fwrite(STDERR, 'lode: ' . sprintf(I18n::t('signing key created (%s)'), Keys::rotate(keyDir($root, $cfg))) . "\n");
            }
            $checked = \Seha\Gateway\App::check($root, env());
            startUnits($cmd, $root, $checked);
            $unitErrs = \Seha\Unit\Client::checkUnits($root, $checked->contract->models->models,
                \Seha\Gateway\Controllers::units($root)[1], 10.0, $checked->routeOwners());
            if ($unitErrs !== []) {
                fail($cmd, "start refused:\n  " . implode("\n  ", $unitErrs));
            }
            $display = str_contains($host, ':') ? "[$host]" : $host;
            out(sprintf(I18n::t('SEHA (PHP) listening on http://%s:%d  env=%s'), $display, $port, env()));
            $envVars = array_merge(getenv(), ['SEHA_ENV' => env(), 'PHP_CLI_SERVER_WORKERS' => (string) (getenv('PHP_CLI_SERVER_WORKERS') ?: 4)]);
            $proc = proc_open([PHP_BINARY, '-d', 'expose_php=0', '-d', 'display_errors=0', '-S', "$display:$port", "$root/public/index.php"],
                [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root, $envVars);
            if ($proc === false) {
                fail($cmd, 'impossible de lancer php -S');
            }
            register_shutdown_function(static function () use ($proc): void {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    return;
                }
                if (!function_exists('posix_kill')) {
                    proc_terminate($proc, 2);
                    return;
                }
                // The workers of php -S outlive their parent unless signalled too.
                $pids = array_merge([$st['pid']], childPids($st['pid']));
                $alive = static fn(): array => array_values(array_filter($pids, static fn(int $p): bool => posix_kill($p, 0)));
                foreach ($pids as $p) {
                    posix_kill($p, SIGINT);
                }
                $until = microtime(true) + 3;
                while ($alive() !== [] && microtime(true) < $until) {
                    usleep(50000);
                    proc_get_status($proc);
                }
                foreach ($alive() as $p) {
                    posix_kill($p, SIGKILL);
                }
            });
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
                    pcntl_signal($sig, static fn() => exit(0));
                }
            }
            while (($st = proc_get_status($proc))['running']) {
                usleep(200000);
            }
            exit($st['exitcode']);

        case 'keys:rotate':
            $cfg = Config::load($root, env());
            $kid = Keys::rotate(keyDir($root, $cfg));
            out(I18n::t('active key  ') . $kid);
            break;

        case 'account:new':
            [$o] = options($args, ['email', 'scopes']);
            $email = strtolower(trim((string) ($o['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                fail($cmd, '--email attendu (adresse valide)');
            }
            $scopes = array_values(array_filter(array_map('trim', explode(',', is_string($o['scopes'] ?? null) ? $o['scopes'] : ''))));
            foreach ($scopes as $s) {
                if (preg_match('/^[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$/D', $s) !== 1) {
                    fail($cmd, sprintf(I18n::t('invalid scope "%s" (resource:action form)'), $s));
                }
            }
            $gw = gateway($root);
            $cfg = $gw->config;
            $pw = readSecret(I18n::t('password: '));
            $h = new Password((int) $cfg->get('password', 'memory_kib'), (int) $cfg->get('password', 'iterations'),
                (int) $cfg->get('password', 'parallelism'), (int) $cfg->get('password', 'min_length'), (int) $cfg->get('password', 'max_length'));
            if (!$h->checkPolicy($pw)) {
                fail($cmd, sprintf(I18n::t('password: %d to %d characters'), $h->minLength, $h->maxLength));
            }
            $db = $gw->openDb();
            if ($db->first('SELECT id FROM accounts WHERE email = ?', [$email]) !== null) {
                fail($cmd, I18n::t('an account already exists for this address'));
            }
            $id = \Seha\Auth\Service::newId(microtime(true));
            $db->exec('INSERT INTO accounts (id, email, password_hash, scopes, disabled) VALUES (?, ?, ?, ?, ?)',
                [$id, $email, $h->hash($pw), implode(' ', $scopes), false]);
            out(sprintf(I18n::t('account created  %s  %s'), $id, $email));
            break;

        case 'haul:stratum':
            if ($args !== []) {
                fwrite(STDERR, I18n::t("usage: lode haul:stratum\n"));
                exit(2);
            }
            $id = gmdate('Ymd_His') . '_create_haul';
            $dir = "$root/data/strata/$id";
            if (!mkdir($dir, 0o755, true)) {
                fail($cmd, "cannot create $dir");
            }
            file_put_contents("$dir/strata.toml", sprintf("id          = \"%s\"\n", $id) . \Seha\Haul\Queue::STRATUM);
            out("data/strata/$id/strata.toml");
            break;

        case 'haul':
        case 'haul:failed':
        case 'haul:retry':
        case 'shift':
        case 'shift:list':
            $once = false;
            if ($cmd === 'haul') {
                foreach ($args as $a) {
                    if ($a !== '--once') {
                        fwrite(STDERR, I18n::t("usage: lode haul [--once]\n"));
                        exit(2);
                    }
                    $once = true;
                }
                \Seha\Gateway\App::check($root, env());
            }
            $db = gateway($root)->openDb();
            \Seha\Data\Db::share($db);
            $q = new \Seha\Haul\Queue($db, \Seha\Haul\Set::load($root));
            $stopped = false;
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                foreach ([SIGINT, SIGTERM] as $sig) {
                    pcntl_signal($sig, static function () use (&$stopped): void {
                        $stopped = true;
                    });
                }
            }
            $stop = static function () use (&$stopped): bool {
                return $stopped;
            };
            if ($cmd === 'haul') {
                $w = new \Seha\Haul\Worker($q);
                $w->load("$root/app/jobs");
                if ($once) {
                    $n = $w->runOnce();
                    fwrite(STDERR, I18n::f("haul: %d job(s) run\n", $n));
                    break;
                }
                fwrite(STDERR, I18n::f("haul: worker started, queues %v; Ctrl+C stops\n", '[' . implode(' ', $w->queues()) . ']'));
                $w->runForever(1.0, $stop);
            } elseif ($cmd === 'haul:failed') {
                $recs = $q->failed(100);
                if ($recs === []) {
                    out(I18n::t('no failed job'));
                    break;
                }
                $rows = [explode("\t", I18n::t("ID\tJOB\tATTEMPTS\tFAILED AT\tERROR"))];
                foreach ($recs as $r) {
                    $rows[] = [(string) $r['id'], (string) $r['job'], (string) $r['attempts'],
                        \Seha\Data\Time::rfc3339((string) $r['updated_at']), mb_substr((string) $r['last_error'], 0, 80)];
                }
                out(columns($rows));
            } elseif ($cmd === 'haul:retry') {
                if (count($args) !== 1) {
                    fwrite(STDERR, I18n::t("usage: lode haul:retry <id> | --all\n"));
                    exit(2);
                }
                $n = $q->retry($args[0] === '--all' ? '' : $args[0]);
                out(rtrim(I18n::f("%d job(s) back in the queue\n", $n)));
            } elseif ($cmd === 'shift:list') {
                if ($q->set->shifts === []) {
                    out(I18n::t('no scheduled task (contract/shift.toml)'));
                    break;
                }
                $rows = [explode("\t", I18n::t("SHIFT\tEVERY\tJOB\tNEXT"))];
                foreach ($q->set->shifts as $sh) {
                    $n = $sh->next(microtime(true));
                    $rows[] = [$sh->name, $sh->every, $sh->job, $n === null ? '' : \Seha\Haul\Cron::label($n)];
                }
                out(columns($rows));
            } else {
                if ($args !== []) {
                    fwrite(STDERR, I18n::t("usage: lode shift\n"));
                    exit(2);
                }
                fwrite(STDERR, I18n::f("shift: %d scheduled task(s); Ctrl+C stops\n", count($q->set->shifts)));
                (new \Seha\Haul\Scheduler($q))->runForever(5.0, $stop);
            }
            break;

        case 'quarry':
            $port = 0;
            for ($i = 0; $i < count($args); $i++) {
                if ($args[$i] === '--port' && isset($args[$i + 1])) {
                    $v = $args[++$i];
                    $port = ctype_digit($v) ? (int) $v : -1;
                    if ($port < 1024 || $port > 65535) {
                        fwrite(STDERR, I18n::t("lode quarry: --port expects a number from 1024 to 65535\n"));
                        exit(2);
                    }
                    continue;
                }
                fwrite(STDERR, I18n::t("usage: lode quarry [--port N]\n"));
                exit(2);
            }
            if (env() === 'prod') {
                fwrite(STDERR, I18n::t("lode quarry: refused in production\n"));
                exit(1);
            }
            $gw = gateway($root);
            [$driver, $url, $timeout] = $gw->dbSettings();
            $db = $gw->openDb();
            $name = \Seha\Tools\Quarry::databaseName($db);
            if ($port === 0) {
                $sock = @stream_socket_server('tcp://127.0.0.1:0');
                if ($sock === false) {
                    fail($cmd, 'no free port');
                }
                $port = (int) substr((string) strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
                fclose($sock);
            }
            $run = "$root/var/run";
            if (!is_dir($run)) {
                mkdir($run, 0o700, true);
            }
            $statePath = "$run/quarry.json";
            $state = ['link' => \Seha\Tools\Quarry::random(), 'session' => \Seha\Tools\Quarry::random(),
                'csrf' => \Seha\Tools\Quarry::random(), 'port' => $port, 'database' => $name];
            @unlink($statePath);
            $fh = fopen($statePath, 'x');
            if ($fh === false) {
                fail($cmd, 'cannot write ' . $statePath);
            }
            chmod($statePath, 0o600);
            fwrite($fh, (string) json_encode($state));
            fclose($fh);
            $envVars = array_merge(getenv(), ['SEHA_QUARRY_STATE' => $statePath, 'SEHA_DB_DRIVER' => $driver, 'SEHA_DB_URL' => $url,
                'SEHA_DB_TIMEOUT_MS' => (string) $timeout, 'SEHA_LOCALE' => I18n::locale(), 'PHP_CLI_SERVER_WORKERS' => '2']);
            $proc = proc_open([PHP_BINARY, '-d', 'expose_php=0', '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', "127.0.0.1:$port",
                dirname(__DIR__) . '/bin/quarry-router.php'], [0 => STDIN, 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $envVars);
            if ($proc === false) {
                @unlink($statePath);
                fail($cmd, 'impossible de lancer php -S');
            }
            // The php -S workers are not signalled when lode alone is stopped.
            register_shutdown_function(static function () use ($proc, $statePath): void {
                @unlink($statePath);
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    return;
                }
                if (!function_exists('posix_kill')) {
                    proc_terminate($proc);
                    return;
                }
                foreach (array_merge([$st['pid']], childPids($st['pid'])) as $p) {
                    posix_kill($p, SIGTERM);
                }
            });
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) {
                    pcntl_signal($sig, static function (): void {
                        exit(0);
                    });
                }
            }
            $until = microtime(true) + 10;
            while (($c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)) === false) {
                if (microtime(true) > $until || !proc_get_status($proc)['running']) {
                    fail($cmd, stream_get_contents($pipes[2]) ?: 'php -S did not start');
                }
                usleep(50000);
            }
            fclose($c);
            out(rtrim(sprintf(I18n::t("quarry  %s (%s, env %s)\nopen    %s\nThe link works once and only on this machine. Ctrl+C stops the console.\n"),
                $name, $driver, env(), "http://127.0.0.1:$port/?k=" . $state['link'])));
            // php -S adds its own access lines; the quarry log lines are passed on.
            while (($line = fgets($pipes[2])) !== false) {
                if (preg_match('/^\[[^\]]+\] (\[?[0-9a-f.:]+\]?:\d+ |PHP .* Development Server)/', $line) !== 1) {
                    fwrite(STDERR, $line);
                }
            }
            proc_close($proc);
            break;

        case 'db:create':
            if (env() === 'prod') {
                fwrite(STDERR, I18n::t("lode: db:create is refused in production\n"));
                exit(1);
            }
            [$driver, $url] = gateway($root)->dbSettings();
            if ($driver === 'sqlite') {
                gateway($root)->openDb();
                out(rtrim(I18n::t("database already present\n")));
                break;
            }
            try {
                $created = \Seha\Data\Db::createDatabase($driver, $url);
            } catch (\Throwable $e) {
                fail($cmd, $e->getMessage());
            }
            out(rtrim(I18n::t($created ? "database created\n" : "database already present\n")));
            break;

        case 'strata:lay':
        case 'strata:core':
        case 'strata:lift':
            $usage = ['strata:lay' => 'usage: lode strata:lay [--to <id>] [--dry-run]',
                'strata:lift' => 'usage: lode strata:lift [--steps n | --batch] [--dry-run] [--confirm <database>]',
                'strata:core' => 'usage: lode strata:core'][$cmd];
            $to = '';
            $confirm = null;
            $dry = $batch = $accept = false;
            $n = 1;
            for ($i = 0; $i < count($args); $i++) {
                $a = $args[$i];
                $next = $args[$i + 1] ?? null;
                if ($a === '--dry-run' && $cmd !== 'strata:core') {
                    $dry = true;
                } elseif ($a === '--accept-non-atomic' && $cmd !== 'strata:core') {
                    $accept = true;
                } elseif ($cmd === 'strata:lay' && $a === '--to' && $next !== null) {
                    $to = $next;
                    $i++;
                } elseif ($cmd === 'strata:lift' && $a === '--batch') {
                    $batch = true;
                } elseif ($cmd === 'strata:lift' && $a === '--steps' && $next !== null) {
                    if (preg_match('/^[0-9]{1,4}$/', $next) !== 1 || (int) $next < 1 || (int) $next > 1000) {
                        fwrite(STDERR, I18n::t('lode strata:lift: --steps expects an integer from 1 to 1000') . "\n");
                        exit(2);
                    }
                    $n = (int) $next;
                    $i++;
                } elseif ($cmd === 'strata:lift' && $a === '--confirm' && $next !== null) {
                    $confirm = $next;
                    $i++;
                } else {
                    fwrite(STDERR, I18n::t($usage) . "\n");
                    exit(2);
                }
            }
            $gw = gateway($root);
            $e = Strata::load($gw->openDb(), $root);
            $stamp = static fn(string $v): string => strlen($v) >= 19 ? substr($v, 0, 10) . 'T' . substr($v, 11, 8) . 'Z' : $v;
            if ($cmd === 'strata:core') {
                $sums = array_column($e->strata, 'checksum', 'id');
                $lines = [I18n::t("STRATUM\tSTATE\tBATCH\tLAID AT")];
                $code = 0;
                foreach ($e->status() as $s) {
                    $a = $s['applied'];
                    if ($s['missing']) {
                        $lines[] = I18n::f("%s\tmissing from disk\t%d\t%s\n", $s['id'], $a['batch'], $stamp($a['applied_at']));
                        $code = 1;
                    } elseif (!$a) {
                        $lines[] = I18n::f("%s\tpending\t-\t-\n", $s['id']);
                    } elseif ($a['checksum'] !== ($sums[$s['id']] ?? null)) {
                        $lines[] = I18n::f("%s\tchanged after laying\t%d\t%s\n", $s['id'], $a['batch'], $stamp($a['applied_at']));
                        $code = 1;
                    } else {
                        $lines[] = I18n::f("%s\tlaid\t%d\t%s\n", $s['id'], $a['batch'], $stamp($a['applied_at']));
                    }
                }
                $rows = array_map(static fn(string $l): array => explode("\t", rtrim($l, "\n")), $lines);
                $w = [];
                foreach ($rows as $r) {
                    foreach (array_slice($r, 0, -1) as $k => $c) {
                        $w[$k] = max($w[$k] ?? 0, mb_strlen($c));
                    }
                }
                foreach ($rows as $r) {
                    $line = '';
                    foreach ($r as $k => $c) {
                        $line .= $c . ($k + 1 < count($r) ? str_repeat(' ', $w[$k] - mb_strlen($c) + 3) : '');
                    }
                    out($line);
                }
                exit($code);
            }
            if ($cmd === 'strata:lift' && env() === 'prod' && !$dry) {
                $name = $e->databaseName();
                if ($confirm !== $name) {
                    fwrite(STDERR, I18n::f("lode strata:lift: in prod, confirm with --confirm %s\n", $name));
                    exit(1);
                }
            }
            $db = $gw->openDb();
            if (!$dry && !$db->transactionalDdl()) {
                if (env() === 'prod' && !$accept) {
                    fwrite(STDERR, I18n::f("lode: %s cannot roll back a stratum that fails halfway; add --accept-non-atomic to run it in production\n", $db->driver));
                    exit(1);
                }
                fwrite(STDERR, I18n::f("lode: note: %s cannot roll back a stratum that fails halfway\n", $db->driver));
            }
            if ($cmd === 'strata:lay') {
                $steps = $e->lay($to, $dry);
                $verb = I18n::t('laid   ');
            } else {
                $steps = $e->lift($n, $batch, $dry);
                $verb = I18n::t('lifted ');
            }
            if ($steps === []) {
                out(I18n::t('nothing to do'));
            }
            foreach ($steps as $s) {
                if ($dry) {
                    out("-- {$s['id']}\n" . implode(";\n\n", $s['sql']) . ";\n");
                } else {
                    out("$verb  {$s['id']}");
                }
            }
            break;

        case 'deposit':
            [$o, $names] = options($args, ['seed']);
            $gw = gateway($root);
            $cfg = $gw->config;
            $set = Deposits::load($root);
            $h = new Password((int) $cfg->get('password', 'memory_kib'), (int) $cfg->get('password', 'iterations'),
                (int) $cfg->get('password', 'parallelism'), (int) $cfg->get('password', 'min_length'), (int) $cfg->get('password', 'max_length'));
            $res = $set->run($gw->openDb(), $set->order($names), env() === 'prod',
                is_string($o['seed'] ?? null) ? (int) $o['seed'] : 0, $h->hash(...));
            foreach ($res as $name => $n) {
                out(sprintf(I18n::t('%-20s %d rows'), $name, $n));
            }
            break;

        case 'routes':
            $rows = [['ID', I18n::t('METHOD'), I18n::t('PATH'), I18n::t('ACCESS'), I18n::t('RATE')]];
            foreach (Contract::load($root)->routes as $r) {
                $rows[] = [$r->id, $r->method, $r->path, $r->access . ($r->scopes !== [] ? ' ' . implode(',', $r->scopes) : ''),
                    $r->rate !== null ? (string) $r->rate : '-'];
            }
            $w = [];
            foreach ($rows as $row) {
                foreach ($row as $i => $c) {
                    $w[$i] = max($w[$i] ?? 0, mb_strlen($c));
                }
            }
            foreach ($rows as $row) {
                $line = '';
                foreach ($row as $i => $c) {
                    $line .= $c . str_repeat(' ', $w[$i] - mb_strlen($c) + 3);
                }
                out(rtrim($line));
            }
            break;

        case 'strata:new':
            if (count($args) !== 1 || preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $args[0]) !== 1) {
                fwrite(STDERR, I18n::t('usage: lode strata:new <name> (lowercase letters, digits, _)') . "\n");
                exit(2);
            }
            $id = gmdate('Ymd_His') . '_' . $args[0];
            $dir = "$root/" . Strata::DIR . "/$id";
            if (!is_dir(dirname($dir)) && !mkdir(dirname($dir), 0o755, true)) {
                fail($cmd, I18n::t('cannot create ') . Strata::DIR);
            }
            if (!@mkdir($dir, 0o755)) {
                fail($cmd, sprintf(I18n::t('%s exists already'), $id));
            }
            $body = sprintf("id          = \"%s\"\ndescription = \"\"\nreversible  = true\n\n# [[op]]\n# create_table = \"%s\"\n# columns = [\n#   { name = \"id\", type = \"uuid\", primary = true },\n# ]\n", $id, $args[0]);
            $f = fopen("$dir/strata.toml", 'x');
            if ($f === false || fwrite($f, $body) !== strlen($body) || !fclose($f)) {
                fail($cmd, I18n::t('cannot write'));
            }
            out(Strata::DIR . "/$id/strata.toml");
            break;

        case 'strata:sql':
            if (count($args) !== 1) {
                fail($cmd, I18n::t('usage: lode strata:sql <id>'));
            }
            $gw = gateway($root);
            $driver = (string) $gw->config->get('database', 'driver');
            $e = Strata::load(new \Seha\Data\Db(new \PDO('sqlite::memory:'), $driver), $root);
            foreach ($e->strata as $st) {
                if ($st['id'] === $args[0]) {
                    $plan = $e->compile($st);
                    out("-- up ($driver)\n" . implode(";\n\n", $plan['up']) . ';');
                    out($plan['down'] !== null ? "\n-- down\n" . implode(";\n\n", $plan['down']) . ';' : I18n::t("\n-- down: not reversible"));
                    break 2;
                }
            }
            fail($cmd, sprintf(I18n::t('unknown stratum "%s"'), $args[0]));

        case 'sift':
            if ($args !== [] && $args !== ['--all']) {
                fwrite(STDERR, I18n::t('usage: lode sift [--all]') . "\n");
                exit(2);
            }
            foreach ($args === ['--all'] ? ['cache', 'tmp'] : ['cache'] as $d) {
                $p = "$root/var/$d";
                if (!file_exists($p)) {
                    continue;
                }
                if (is_link($p) || !is_dir($p)) {
                    fwrite(STDERR, I18n::f("lode sift: var/%s is not a folder\n", $d));
                    exit(1);
                }
                $count = count(array_diff(scandir($p) ?: [], ['.', '..']));
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) {
                    $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
                }
                echo sprintf(I18n::t("var/%-6s emptied (%d entries)\n"), $d, $count);
            }
            break;

        case 'contract:check':
            Contract::load($root);
            out(I18n::t('contract    ok'));
            foreach (['local', 'test', 'prod'] as $e) {
                Config::load($root, $e);
                out(sprintf('config %-5s ok', $e));
            }
            \Seha\Gateway\App::check($root, env());
            out('handlers    ok');
            break;

        case 'contract:emit':
            [$o, $pos] = options($args, []);
            foreach (array_keys($o) as $k) {
                if (!in_array($k, ['openapi', 'ts', 'check'], true)) {
                    fail($cmd, I18n::t('usage: lode contract:emit [--openapi] [--ts] [--check]'));
                }
            }
            if ($pos !== []) {
                fail($cmd, I18n::t('usage: lode contract:emit [--openapi] [--ts] [--check]'));
            }
            $both = !isset($o['openapi']) && !isset($o['ts']);
            $manifest = \Seha\Gateway\Toml::file("$root/seha.toml");
            $version = (string) ($manifest['project']['version'] ?? '0.1.0');
            $contract = Contract::load($root);
            $emit = new \Seha\Tools\Emit($root, $contract);
            $files = [];
            if ($both || isset($o['openapi'])) {
                $files['openapi.json'] = $emit->openapi((string) ($manifest['project']['name'] ?? ''), $version);
            }
            if ($both || isset($o['ts'])) {
                $files['client.d.ts'] = $emit->typescript();
            }
            $stale = false;
            foreach ($files as $name => $data) {
                $rel = "contract/emitted/$name";
                if (isset($o['check'])) {
                    $ok = @file_get_contents("$root/$rel") === $data;
                    $stale = $stale || !$ok;
                    out(sprintf('%-32s %s', $rel, $ok ? I18n::t('up to date') : I18n::t('out of date')));
                    continue;
                }
                if (!is_dir("$root/contract/emitted") && !mkdir("$root/contract/emitted", 0o755, true)) {
                    fail($cmd, I18n::t('cannot create contract/emitted'));
                }
                $tmp = "$root/contract/emitted/.emit-" . bin2hex(random_bytes(6));
                if (file_put_contents($tmp, $data) !== strlen($data) || !chmod($tmp, 0o644) || !rename($tmp, "$root/$rel")) {
                    @unlink($tmp);
                    fail($cmd, I18n::t('cannot write: ') . $rel);
                }
                out(sprintf('%-32s %d routes', $rel, count($contract->routes)));
            }
            if ($stale) {
                fail($cmd, I18n::t('run again without --check to regenerate'));
            }
            break;

        case 'cut':
            $cutUsage = I18n::t("usage:\n  lode cut route <id> --method M --path /v1/... --access public|session|scope\n                [--scopes a:b,c:d] [--reason \"...\"] [--rate 10/min/ip] [--status 201]\n  lode cut gallery <model>\n  lode cut handler <id>\n  lode cut model <name> --field name:type[:option...] [--field ...]\n  lode cut model <name> --sync\n  lode cut account --field name:type[:option...] [--field ...]\n  lode cut controller <resource> [--model m] [--page] [--path /...] [--access public|session|scope]\n                [--reason \"...\"] [--write-reason \"...\"] [--actions index,show,create,update,delete]");
            if (count($args) < 2) {
                fail($cmd, $cutUsage);
            }
            if ($args[0] === 'model' && array_slice($args, 2) === ['--sync']) {
                $set = \Seha\Model\Models::load($root);
                if (!isset($set->models[$args[1]])) {
                    fail($cmd, I18n::f('unknown model %q', $args[1]));
                }
                if (!\Seha\Model\Typed::isPhpProject($root)) {
                    fail($cmd, I18n::f('typed model code: this core writes it for %s projects only', 'PHP'));
                }
                out('  ' . \Seha\Model\Typed::write($root, $set, $args[1]));
                break;
            }
            if ($args[0] === 'model' || $args[0] === 'account') {
                $account = $args[0] === 'account' || ($args[1] ?? '') === 'account';
                $rest = array_slice($args, $args[0] === 'account' ? 1 : 2);
                $specs = [];
                for ($i = 0; $i < count($rest); $i += 2) {
                    if ($rest[$i] !== '--field' || !isset($rest[$i + 1])) {
                        fail($cmd, $cutUsage);
                    }
                    $specs[] = $rest[$i + 1];
                }
                if ($specs === []) {
                    fail($cmd, $cutUsage);
                }
                try {
                    $files = $account
                        ? \Seha\Tools\Cut::account($root, $specs)
                        : \Seha\Tools\Cut::model($root, $args[1], $specs);
                } catch (Throwable $e) {
                    fail($cmd, I18n::t("nothing was changed\n  ") . str_replace("\n", "\n  ", $e->getMessage()));
                }
                foreach ($files as $f) {
                    out("  $f");
                }
                out(I18n::t('Then: ./lode strata:lay'));
                break;
            }
            if ($args[0] === 'gallery') {
                if (count($args) !== 2) {
                    fail($cmd, $cutUsage);
                }
                try {
                    $files = \Seha\Tools\Cut::gallery($root, $args[1]);
                } catch (Throwable $e) {
                    fail($cmd, I18n::t("nothing was changed\n  ") . str_replace("\n", "\n  ", $e->getMessage()));
                }
                foreach ($files as $f) {
                    out("  $f");
                }
                break;
            }
            if ($args[0] === 'controller') {
                $spec = ['name' => $args[1]];
                $rest = array_slice($args, 2);
                for ($i = 0; $i < count($rest); $i++) {
                    if ($rest[$i] === '--page') {
                        $spec['page'] = true;
                        continue;
                    }
                    $v = $rest[$i + 1] ?? null;
                    if ($v === null || $v === '') {
                        fail($cmd, $cutUsage);
                    }
                    match ($rest[$i]) {
                        '--model' => $spec['model'] = $v,
                        '--path' => $spec['path'] = $v,
                        '--access' => $spec['access'] = $v,
                        '--reason' => $spec['reason'] = $v,
                        '--write-reason' => $spec['write_reason'] = $v,
                        '--actions' => $spec['actions'] = explode(',', $v),
                        default => fail($cmd, $cutUsage),
                    };
                    $i++;
                }
                try {
                    $files = \Seha\Tools\Cut::controller($root, $spec);
                } catch (Throwable $e) {
                    fail($cmd, I18n::t("nothing was changed\n  ") . str_replace("\n", "\n  ", $e->getMessage()));
                }
                foreach ($files as $f) {
                    out("  $f");
                }
                break;
            }
            if ($args[0] === 'handler') {
                if (count($args) !== 2) {
                    fail($cmd, $cutUsage);
                }
                $files = \Seha\Tools\Cut::handlerFor($root, $args[1]);
            } elseif ($args[0] === 'route') {
                $spec = ['id' => $args[1], 'method' => '', 'path' => '', 'access' => ''];
                $rest = array_slice($args, 2);
                if (count($rest) % 2 !== 0) {
                    fail($cmd, $cutUsage);
                }
                for ($i = 0; $i < count($rest); $i += 2) {
                    $v = $rest[$i + 1];
                    switch ($rest[$i]) {
                        case '--method': $spec['method'] = $v; break;
                        case '--path': $spec['path'] = $v; break;
                        case '--access': $spec['access'] = $v; break;
                        case '--scopes': $spec['scopes'] = explode(',', $v); break;
                        case '--reason': $spec['reason'] = $v; break;
                        case '--rate': $spec['rate'] = $v; break;
                        case '--status':
                            if (!ctype_digit($v)) {
                                fail($cmd, $cutUsage);
                            }
                            $spec['status'] = (int) $v;
                            break;
                        default: fail($cmd, $cutUsage);
                    }
                }
                if ($spec['method'] === '' || $spec['path'] === '' || $spec['access'] === '') {
                    fail($cmd, $cutUsage);
                }
                try {
                    $files = \Seha\Tools\Cut::route($root, $spec);
                } catch (Throwable $e) {
                    fail($cmd, I18n::t("nothing was changed\n  ") . str_replace("\n", "\n  ", $e->getMessage()));
                }
            } else {
                fail($cmd, $cutUsage);
            }
            foreach ($files as $f) {
                out("  $f");
            }
            out(I18n::t('Complete the schemas, then: ./lode contract:emit'));
            break;

        case 'assay':
            $offline = false;
            $strict = false;
            foreach ($args as $a) {
                match ($a) {
                    '--offline' => $offline = true,
                    '--strict' => $strict = true,
                    default => fail($cmd, I18n::t('usage: lode assay [--offline] [--strict]')),
                };
            }
            $which = static function (string $tool): ?string {
                foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $d) {
                    if ($d !== '' && is_file("$d/$tool") && is_executable("$d/$tool")) {
                        return "$d/$tool";
                    }
                }
                return null;
            };
            $findings = \Seha\Tools\Assay::run($root, $offline ? null : $which);
            $labels = ['routes' => 'routes', 'config' => 'configuration', 'sql' => 'SQL access',
                'secrets' => 'secrets', 'deps' => 'dependencies', 'crypto' => 'cryptography'];
            $failed = false;
            foreach (\Seha\Tools\Assay::CONTROLS as $c) {
                $fs = array_values(array_filter($findings, static fn($f) => $f['control'] === $c));
                $status = 'ok';
                foreach ($fs as $f) {
                    if ($f['level'] === \Seha\Tools\Assay::FAIL || $strict) {
                        [$status, $failed] = [I18n::t('FAILED'), true];
                        break;
                    }
                    $status = I18n::t('warning');
                }
                $label = I18n::t($labels[$c]);
                out($label . str_repeat(' ', max(1, 16 - mb_strlen($label))) . $status);
                foreach ($fs as $f) {
                    $mark = $f['level'] === \Seha\Tools\Assay::WARN ? '  ! ' : '  ✗ ';
                    out($mark . str_replace("\n", "\n    ", \Seha\Tools\Assay::format($f)));
                }
            }
            exit($failed ? 1 : 0);

        default:
            usage();
            fail($cmd, I18n::t('unknown command'));
    }
} catch (Throwable $e) {
    fail($cmd, $e->getMessage());
}
