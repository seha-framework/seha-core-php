<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Auth\Service;

/** Front controller of a PHP project: public/index.php calls App::run(). */
final class App
{
    /** Boots the gateway of the project at $root with its database, sessions and handlers. */
    public static function boot(string $root, ?string $env = null, ?\Closure $clock = null, ?string $statePath = null): Gateway
    {
        $e = $env ?? (string) getenv('SEHA_ENV');
        \Seha\Config\Vault::apply($root, $e === 'local');
        $gw = Gateway::boot($root, $env, $clock, $statePath);
        $db = $gw->openDb();
        \Seha\Data\Db::share($db);
        $sessions = new Service($gw, $db);
        $sessions->register();
        $gw->loadHandlers("$root/app/handlers");
        Controllers::mount($gw, "$root/app/controllers", $sessions->cursorKey());
        self::modelsAgree($gw, $root, $db);
        $gw->check();
        return $gw;
    }

    /**
     * Checks configuration, contract and handlers without opening the database
     * or reading signing keys, as lode contract:check does.
     */
    public static function check(string $root, string $env): Gateway
    {
        $gw = Gateway::boot($root, $env, null, ':memory:');
        foreach ($gw->contract->routes as $r) {
            if (in_array($r->handler, Service::ROUTES, true)) {
                $gw->handle($r->handler, static fn() => throw new \LogicException('check only'));
            }
        }
        $gw->loadHandlers("$root/app/handlers");
        Controllers::mount($gw, "$root/app/controllers", null);
        self::modelsAgree($gw, $root, \Seha\Data\Db::connect('sqlite', 'sqlite::memory:'));
        $gw->usePageKey(str_repeat("\0", 32));
        $gw->usePageSessions(new class implements PageSessions {
            public function verify(string $ip, string $email, string $password): string
            {
                throw new \LogicException('check only');
            }

            public function open(string $subject): string
            {
                throw new \LogicException('check only');
            }

            public function lookup(string $value): ?Principal
            {
                throw new \LogicException('check only');
            }

            public function close(string $value): void
            {
                throw new \LogicException('check only');
            }
        });
        $gw->check();
        \Seha\Haul\Set::load($root);
        return $gw;
    }

    public static function run(string $root): void
    {
        try {
            $gw = self::boot($root);
        } catch (\Throwable $e) {
            error_log('seha: start refused: ' . $e->getMessage());
            $res = new HttpResponse();
            Gateway::baseHeaders($res);
            $res->json(503, ['ok' => false, 'error' => ['code' => 'SEHA-SYS-0002', 'kind' => 'system.unavailable',
                'message' => \Seha\I18n::t(Gateway::CATALOG['system.unavailable'][2])], 'meta' => ['trace' => Gateway::trace(microtime(true))]]);
            $res->emit();
            return;
        }
        $limit = (int) $gw->config->get('server', 'body_limit');
        $gw->serve(HttpRequest::fromGlobals($limit))->emit();
    }

    /** Refuses the start when a model and the table its strata build disagree. */
    private static function modelsAgree(Gateway $gw, string $root, \Seha\Data\Db $db): void
    {
        if ($gw->contract->models->models === []) {
            return;
        }
        try {
            $laid = \Seha\Data\Strata::load($db, $root)->strata;
        } catch (\RuntimeException $e) {
            $gw->refuse($e->getMessage());
            return;
        }
        foreach ($gw->contract->models->checkStrata($laid) as $msg) {
            $gw->refuse($msg);
        }
        if (\Seha\Model\Typed::isPhpProject($root)) {
            $stale = \Seha\Model\Typed::stale($root, $gw->contract->models);
            if ($stale !== []) {
                $gw->refuse(\Seha\I18n::f('generated model code is out of date: %s (run ./lode cut model <name> --sync)', implode(', ', $stale)));
            }
        }
    }
}
