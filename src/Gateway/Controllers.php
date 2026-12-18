<?php

declare(strict_types=1);

namespace Seha\Gateway;

use Seha\Data\Db;
use Seha\I18n;
use Seha\Model\Repo;

/**
 * Binds the controllers of app/controllers/ to the resources of the contract.
 * A controller is a file named after its resource that returns the actions it
 * writes: ['show' => fn(Request $r): array => ...]. A declared action without
 * code gets the default behaviour, served by the repository of the model.
 */
final class Controllers
{
    /**
     * @param string|null $cursorKey signs the list cursors; null for a check only
     * @param (\Closure(): object)|null $db the database (default: the shared one)
     */
    public static function mount(Gateway $gw, string $dir, ?string $cursorKey, ?\Closure $db = null): void
    {
        $c = $gw->contract;
        [$declared, $me] = self::units($gw->root);
        foreach ($c->models->models as $mname => $mdef) {
            $owner = $mdef['unit'] ?? '';
            if ($owner !== '' && $owner !== $me && !in_array($owner, $declared, true)) {
                $gw->refuse(I18n::f('model %s: unit %q is not declared in seha.toml', (string) $mname, $owner));
            }
        }
        $files = [];
        foreach (is_dir($dir) ? (glob("$dir/*.php") ?: []) : [] as $f) {
            $files[basename($f, '.php')] = $f;
        }
        ksort($files, SORT_STRING);
        $declared = [];
        foreach ($c->resources as $rs) {
            $name = $rs['name'];
            $declared[$name] = true;
            if (!isset($files[$name])) {
                $gw->refuse(I18n::f('resource %s: no controller (app/controllers/%s)', $name, $name));
                continue;
            }
            $actions = (static fn(string $f): mixed => require $f)($files[$name]);
            if (!is_array($actions)) {
                $gw->refuse("app/controllers/$name.php: must return an array of actions");
                continue;
            }
            foreach ($actions as $a => $fn) {
                if (!in_array($a, $rs['actions'], true) || !is_callable($fn)) {
                    $gw->refuse(I18n::f('resource %s: action %s has code but is not declared', $name, (string) $a));
                }
            }
            $model = $c->models->models[$rs['model']];
            $repo = null;
            $owner = $model['unit'] ?? '';
            $getRepo = static function () use (&$repo, $c, $rs, $cursorKey, $db, $owner, $me, $gw): Repo|\Seha\Model\RemoteRepo {
                if ($repo === null && $owner !== '' && $owner !== $me) {
                    $repo = new \Seha\Model\RemoteRepo($rs['model'], new \Seha\Unit\Client(
                        "{$gw->root}/var/run/$owner.sock", \Seha\Unit\Server::tokenFromEnv()));
                }
                if ($repo !== null) {
                    return $repo;
                }
                if ($cursorKey === null) {
                    throw new \LogicException('no cursor key: the controllers were mounted for a check only');
                }
                return $repo ??= new Repo($c->models, $rs['model'], $db !== null ? $db() : Db::shared(), $cursorKey);
            };
            $with = $rs['with'] ?? [];
            $seams = $rs['seams'] ?? [];
            if (($with !== [] || $seams !== []) && $owner !== '' && $owner !== $me) {
                $gw->refuse(I18n::f('resource %s: with and seam need a model of this unit', $name));
                continue;
            }
            try {
                $params = $c->models->seamParams($model, $seams);
            } catch (\Seha\Model\ModelError $e) {
                $gw->refuse(I18n::f('resource %s: %w', $name, $e->getMessage()));
                continue;
            }
            foreach ($rs['actions'] as $a) {
                $fn = $actions[$a] ?? null;
                if (is_callable($fn)) {
                    $gw->handle("$name.$a", static fn(Call $call): mixed => $fn($call->request()));
                    continue;
                }
                $why = self::defaultable($model, $a);
                if ($why !== null) {
                    $gw->refuse(I18n::f('resource %s: action %s: %w', $name, $a, $why));
                    continue;
                }
                $gw->handle("$name.$a", self::byDefault($a, $getRepo, $model['key'] === 'serial', $with, $seams, $params));
            }
        }
        foreach (array_keys($files) as $n) {
            if (!isset($declared[$n])) {
                $gw->refuse(I18n::f('controller %s: no such resource in contract/routes.toml', (string) $n));
            }
        }
    }

    /** @return array{0: list<string>, 1: string} the units of seha.toml and the gateway unit's name */
    public static function units(string $root): array
    {
        $m = is_file("$root/seha.toml") ? Toml::file("$root/seha.toml") : [];
        $names = [];
        $gw = 'app';
        foreach (is_array($m['unit'] ?? null) ? $m['unit'] : [] as $u) {
            if (is_array($u) && is_string($u['name'] ?? null)) {
                $names[] = $u['name'];
                if (($u['gateway'] ?? false) === true) {
                    $gw = $u['name'];
                }
            }
        }
        return [$names, $gw];
    }

    /** @param array<string, mixed> $model */
    public static function defaultable(array $model, string $action): ?string
    {
        if ($action !== 'create' && $action !== 'update') {
            return null;
        }
        foreach ($model['fields'] as $f) {
            if ($f['secret']) {
                return I18n::f('secret field %s: write the action', $f['name']);
            }
            if ($action === 'create' && $f['readonly'] && $f['required'] && $f['default'] === null) {
                return I18n::f('readonly field %s is required: write the action', $f['name']);
            }
        }
        return null;
    }

    /** @param \Closure(): (Repo|\Seha\Model\RemoteRepo) $repo */
    private static function byDefault(string $action, \Closure $repo, bool $serial, array $with = [], array $seams = [], array $params = []): \Closure
    {
        $id = static fn(Call $c): string|int => $serial ? (int) ($c->params['id'] ?? 0) : (string) ($c->params['id'] ?? '');
        return match ($action) {
            'index' => static function (Call $c) use ($repo, $with, $seams, $params): array {
                $q = $c->query;
                $args = array_intersect_key($q, $params);
                $q = array_diff_key($q, $params);
                $limit = (int) ($q['limit'] ?? Repo::DEFAULT_LIMIT);
                $cursor = (string) ($q['cursor'] ?? '');
                $order = (string) ($q['order'] ?? '');
                $desc = ($q['desc'] ?? false) === true;
                unset($q['limit'], $q['cursor'], $q['order'], $q['desc']);
                [$rows, $next] = $with === [] && $seams === []
                    ? $repo()->list($q, $order, $desc, $cursor, $limit)
                    : $repo()->list($q, $order, $desc, $cursor, $limit, $with, $seams, $args);
                $c->paginate($next, $limit);
                return ['items' => $rows];
            },
            'show' => static fn(Call $c): array => $with === [] ? $repo()->find($id($c)) : $repo()->findWith($id($c), $with),
            'create' => static fn(Call $c): array => $repo()->create($c->input()),
            'update' => static fn(Call $c): array => $repo()->update($id($c), $c->input()),
            default => static fn(Call $c): array => $repo()->delete($id($c)),
        };
    }
}
