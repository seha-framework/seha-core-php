<?php

declare(strict_types=1);

namespace Seha\Tools;

use Seha\Gateway\Contract;

/**
 * Code generated from the contract in a PHP project: a new route with its
 * schemas and handler, or the handler of an existing route. Any failure undoes
 * every change.
 */
final class Cut
{
    private const ID = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/D';

    /** @var list<string> */
    private array $created = [];
    /** @var array<string, string> */
    private array $restored = [];

    private function __construct(private readonly string $root)
    {
    }

    /**
     * @param array{id: string, method: string, path: string, access: string, scopes?: list<string>,
     *              reason?: string, rate?: string, status?: int} $s
     * @return list<string> files created or modified
     */
    public static function route(string $root, array $s): array
    {
        if (preg_match(self::ID, $s['id']) !== 1) {
            throw new \RuntimeException('id must look like resource.action');
        }
        $s['method'] = strtoupper($s['method']);
        try {
            $c = Contract::load($root);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('contract must load before cutting: ' . $e->getMessage());
        }
        if (isset($c->routes[$s['id']])) {
            throw new \RuntimeException("route {$s['id']} exists already");
        }
        $j = new self($root);
        try {
            $files = $j->addRoute($s);
            Contract::load($root);
            $files[] = $j->handler($s['id'], in_array($s['method'], ['POST', 'PUT', 'PATCH'], true));
            return $files;
        } catch (\Throwable $e) {
            $j->undo();
            throw $e;
        }
    }

    /** @return list<string> */
    public static function handlerFor(string $root, string $id): array
    {
        $r = Contract::load($root)->routes[$id] ?? null;
        if ($r === null) {
            throw new \RuntimeException("no route $id in the contract");
        }
        $j = new self($root);
        try {
            return [$j->handler($r->handler, $r->input !== null)];
        } catch (\Throwable $e) {
            $j->undo();
            throw $e;
        }
    }

    private static function str(string $s): string
    {
        return json_encode($s, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> */
    private function addRoute(array $s): array
    {
        $b = sprintf("\n[[route]]\nid            = %s\nmethod        = %s\npath          = %s\naccess        = %s\n",
            self::str($s['id']), self::str($s['method']), self::str($s['path']), self::str($s['access']));
        if ($s['access'] === 'public') {
            $b .= 'public_reason = ' . self::str($s['reason'] ?? '') . "\n";
        }
        if (($s['scopes'] ?? []) !== []) {
            $b .= 'scopes        = [' . implode(', ', array_map(self::str(...), $s['scopes'])) . "]\n";
        }
        if (preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $s['path'], $m) > 0) {
            $b .= 'params        = { ' . implode(', ', array_map(static fn($p) => "$p = \"uuid\"", $m[1])) . " }\n";
        }
        $files = ['contract/routes.toml'];
        if (in_array($s['method'], ['POST', 'PUT', 'PATCH'], true)) {
            $in = "schemas/{$s['id']}.in.json";
            $b .= 'input         = ' . self::str($in) . "\n";
            $this->create("contract/$in", self::schemaFile("{$s['id']}.in"));
            $files[] = "contract/$in";
        }
        $out = "schemas/{$s['id']}.out.json";
        $b .= 'output        = ' . self::str($out) . "\n";
        $this->create("contract/$out", self::schemaFile("{$s['id']}.out"));
        $files[] = "contract/$out";
        if (($s['status'] ?? 0) !== 0) {
            $b .= sprintf("status        = %d\n", $s['status']);
        }
        if (($s['rate'] ?? '') !== '') {
            $b .= 'rate          = ' . self::str($s['rate']) . "\n";
        }
        $old = (string) file_get_contents("{$this->root}/contract/routes.toml");
        if (!str_ends_with($old, "\n")) {
            $old .= "\n";
        }
        $this->rewrite('contract/routes.toml', $old . $b);
        return $files;
    }

    private static function schemaFile(string $id): string
    {
        return "{\n  \"\$schema\": \"https://json-schema.org/draft/2020-12/schema\",\n  \"\$id\": " . self::str($id)
            . ",\n  \"type\": \"object\",\n  \"additionalProperties\": false,\n  \"required\": [],\n  \"properties\": {}\n}\n";
    }

    private function handler(string $id, bool $hasInput): string
    {
        $file = "app/handlers/$id.php";
        $input = $hasInput ? "'schemas/$id.in.json'" : 'null';
        $this->create($file, <<<PHP
        <?php

        declare(strict_types=1);

        use Seha\Unit\Request;

        // Route $id. The input, if any, was validated against the contract before this call.
        return [
            'op' => '$id',
            'input' => $input,
            'handle' => static function (Request \$r): array {
                return [];
            },
        ];

        PHP);
        return $file;
    }

    public const ACTIONS = ['index', 'show', 'create', 'update', 'delete'];

    /** @param array<string, mixed> $model */
    private static function formFields(array $model, string $source): string
    {
        $out = '';
        foreach ($model['fields'] as $f) {
            if ($f['readonly']) {
                continue;
            }
            $type = $f['secret'] ? 'password' : ($f['type'] === 'int' ? 'number' : 'text');
            $val = '';
            if (!$f['secret'] && $source === 'form') {
                $val = " value=\"{ form.values.{$f['name']} }\"";
            } elseif (!$f['secret'] && $source === 'row') {
                $val = " value=\"{ {$f['name']} }\"";
            }
            $out .= "  <p><label>{$f['name']} <input type=\"$type\" name=\"{$f['name']}\"$val></label></p>\n";
            if ($source === 'form') {
                $out .= "  <if form.errors.{$f['name']}><p>{ form.messages.{$f['name']} }</p></if>\n";
            }
        }
        return $out;
    }

    /**
     * The view a page resource action starts with; it passes the checks of matcho.
     *
     * @param array<string, mixed> $model
     * @param list<string> $want
     */
    public static function pageView(string $name, string $path, array $model, string $action, array $want): string
    {
        $b = "<use layout=\"main\">\n<fill zone=\"title\">$name</fill>\n";
        if ($action === 'index') {
            $b .= "<h1>$name</h1>\n<each item in items>\n<p><a href=\"$path/{ item.id }\">{ item.id }</a></p>\n<empty>\n<p>-</p>\n</each>\n";
            if (in_array('create', $want, true)) {
                $b .= "<form method=\"post\">\n" . self::formFields($model, 'empty') . "  <button>Create</button>\n</form>\n";
            }
        } elseif ($action === 'show') {
            $b .= "<h1>{ id }</h1>\n<dl>\n";
            foreach ($model['fields'] as $f) {
                if (!$f['secret']) {
                    $b .= "  <dt>{$f['name']}</dt><dd>{ {$f['name']} }</dd>\n";
                }
            }
            $b .= "</dl>\n";
            if (in_array('update', $want, true)) {
                $b .= "<form method=\"post\">\n" . self::formFields($model, 'row') . "  <button>Save</button>\n</form>\n";
            }
            if (in_array('delete', $want, true)) {
                $b .= "<form method=\"post\">\n  <button formaction=\"$path/{ id }/delete\">Delete</button>\n</form>\n";
            }
            if (in_array('index', $want, true)) {
                $b .= "<p><a href=\"$path\">$name</a></p>\n";
            }
        } elseif ($action === 'create' || $action === 'update') {
            $b .= "<h1>$name</h1>\n<form method=\"post\">\n" . self::formFields($model, 'form') . "  <button>Send</button>\n</form>\n";
        } else {
            $b .= "<h1>$name</h1>\n<p>Not deleted.</p>\n";
        }
        return $b;
    }

    /**
     * Adds a [[resource]] to the contract, then writes its controller and, for
     * pages of a matcho project, one view per action. Any error undoes every change.
     *
     * @param array{name: string, model?: string, page?: bool, path?: string, access?: string,
     *              reason?: string, write_reason?: string, actions?: list<string>} $s
     * @return list<string> files created or modified
     */
    public static function controller(string $root, array $s): array
    {
        $j = new self($root);
        try {
            return $j->controllerIn($s);
        } catch (\Throwable $e) {
            $j->undo();
            throw $e;
        }
    }

    /** @return list<string> */
    private function controllerIn(array $s): array
    {
        $root = $this->root;
        try {
            $c = Contract::load($root);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(\Seha\I18n::f('contract must load before cutting: %w', $e->getMessage()));
        }
        $name = $s['name'];
        $model = ($s['model'] ?? '') !== '' ? $s['model'] : (str_ends_with($name, 's') ? substr($name, 0, -1) : $name);
        if (!isset($c->models->models[$model])) {
            throw new \RuntimeException(\Seha\I18n::f('unknown model %q (lode cut model %s ...)', $model, $model));
        }
        $page = $s['page'] ?? false;
        $path = ($s['path'] ?? '') !== '' ? $s['path'] : ($page ? "/$name" : "/v1/$name");
        $actions = ($s['actions'] ?? []) !== [] ? $s['actions'] : self::ACTIONS;
        $q = static fn(string $v): string => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $j = $this;
        {
            $b = "\n[[resource]]\nname    = {$q($name)}\nmodel   = {$q($model)}\npath    = {$q($path)}\naccess  = "
                . $q(($s['access'] ?? '') !== '' ? $s['access'] : 'session') . "\n";
            if (($s['reason'] ?? '') !== '') {
                $b .= "public_reason = {$q($s['reason'])}\n";
            }
            if (($s['write_reason'] ?? '') !== '') {
                $b .= "public_write_reason = {$q($s['write_reason'])}\n";
            }
            $b .= 'actions = [' . implode(', ', array_map($q, $actions)) . "]\n";
            $scoped = [];
            foreach ($actions as $a) {
                if (($s['scopes'][$a] ?? []) !== []) {
                    $scoped[] = "$a = [" . implode(', ', array_map($q, $s['scopes'][$a])) . ']';
                }
            }
            if ($scoped !== []) {
                $b .= 'scopes  = { ' . implode(', ', $scoped) . " }\n";
            }
            $old = (string) file_get_contents("$root/contract/routes.toml");
            if ($old !== '' && !str_ends_with($old, "\n")) {
                $old .= "\n";
            }
            $j->rewrite('contract/routes.toml', $old . $b);
            $c = Contract::load($root);
            $files = ['contract/routes.toml'];
            $rel = "app/controllers/$name.php";
            $j->create($rel, "<?php\n\ndeclare(strict_types=1);\n\n// Actions of the $name resource. An entry named after an action (index, show,\n"
                . "// create, update, delete) takes the request and returns data; an action left out\n"
                . "// gets the default behaviour: the operation of the same name on the repository\n// of model $model.\n\nreturn [];\n");
            $files[] = $rel;
            $manifest = is_file("$root/seha.toml") ? \Seha\Gateway\Toml::file("$root/seha.toml") : [];
            if ($page && ($manifest['ui']['kind'] ?? '') === 'matcho') {
                foreach (self::ACTIONS as $a) {
                    if (in_array($a, $actions, true)) {
                        $rel = "app/views/$name/$a.matcho";
                        $m = $c->models->models[$model];
                        $j->create($rel, isset($s['view']) ? ($s['view'])($path, $m, $a, $actions)
                            : self::pageView($name, $path, $m, $a, $actions));
                        $files[] = $rel;
                    }
                }
            }
            return $files;
        }
    }

    /**
     * Reads "name:type[:option...]": required, unique, secret, readonly, index;
     * a number (string length, text max_length); "min..max" (int); "a|b|c"
     * (enum values); a model name (ref).
     *
     * @return array<string, mixed>
     */
    public static function parseField(string $spec): array
    {
        $parts = explode(':', $spec);
        if (count($parts) < 2) {
            throw new \RuntimeException(\Seha\I18n::f('field %q: name:type expected', $spec));
        }
        $f = ['name' => $parts[0], 'type' => $parts[1]];
        foreach (array_slice($parts, 2) as $o) {
            if (in_array($o, ['required', 'unique', 'secret', 'readonly', 'index', 'public'], true)) {
                $f[$o] = true;
            } elseif ($f['type'] === 'int' && str_contains($o, '..')) {
                [$lo, $hi] = explode('..', $o, 2);
                if (preg_match('/^-?\d+$/D', $lo) !== 1 || preg_match('/^-?\d+$/D', $hi) !== 1) {
                    throw new \RuntimeException(\Seha\I18n::f('field %q: bounds min..max expected', $spec));
                }
                $f['min'] = (int) $lo;
                $f['max'] = (int) $hi;
            } elseif ($f['type'] === 'enum') {
                $f['values'] = explode('|', $o);
            } elseif ($f['type'] === 'ref') {
                $f['model'] = $o;
            } elseif (preg_match('/^\d+$/D', $o) === 1) {
                $f[$f['type'] === 'text' ? 'max_length' : 'length'] = (int) $o;
            } else {
                throw new \RuntimeException(\Seha\I18n::f('field %q: unknown option %q', $spec, $o));
            }
        }
        return $f;
    }

    /** @param list<array<string, mixed>> $fields */
    public static function modelToml(string $name, array $fields): string
    {
        $q = static fn(string $v): string => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $b = "# Model $name: declared once, read by every core.\nmodel      = {$q($name)}\ntable      = {$q($name . 's')}\n"
            . "key        = \"uuid\"\ntimestamps = true\n";
        foreach ($fields as $f) {
            $b .= "\n[[field]]\nname = {$q($f['name'])}\ntype = {$q($f['type'])}\n";
            if (($f['length'] ?? 0) > 0) {
                $b .= "length = {$f['length']}\n";
            }
            if (($f['max_length'] ?? 0) > 0) {
                $b .= "max_length = {$f['max_length']}\n";
            }
            if (isset($f['min'])) {
                $b .= "min = {$f['min']}\nmax = {$f['max']}\n";
            }
            if (($f['values'] ?? []) !== []) {
                $b .= 'values = [' . implode(', ', array_map($q, $f['values'])) . "]\n";
            }
            if (($f['model'] ?? '') !== '') {
                $b .= "model = {$q($f['model'])}\n";
            }
            foreach (['required', 'unique', 'secret', 'readonly', 'index', 'public'] as $o) {
                if ($f[$o] ?? false) {
                    $b .= "$o = true\n";
                }
            }
        }
        return $b;
    }

    /**
     * Adds columns to contract/account.toml and writes their stratum. Nothing
     * is written if a field is refused.
     *
     * @param list<string> $specs
     * @return list<string>
     */
    public static function account(string $root, array $specs, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $current = \Seha\Model\Models::loadAccount($root)['fields'];
        $added = array_map(self::parseField(...), $specs);
        $full = self::modelToml('account', array_merge($current, $added));
        $body = "# Columns added to the account; public = true lets a relation show them.\n";
        $at = strpos($full, "\n[[field]]");
        if ($at !== false) {
            $body .= substr($full, $at);
        }
        $parsed = \Seha\Model\Models::parseAccount($body);
        $id = $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd_His') . '_account_columns';
        $files = ['contract/account.toml', "data/strata/$id/strata.toml"];
        $parsed['fields'] = array_slice($parsed['fields'], count($current));
        $j = new self($root);
        try {
            if ($current !== []) {
                $j->rewrite($files[0], $body);
            } else {
                $j->create($files[0], $body);
            }
            $j->create($files[1], \Seha\Model\Models::accountStratumToml($parsed, $id));
            return $files;
        } catch (\Throwable $e) {
            $j->undo();
            throw $e;
        }
    }

    /**
     * Writes contract/models/<name>.toml and its first stratum. Nothing is
     * written if the model is refused.
     *
     * @param list<string> $specs
     * @return list<string>
     */
    public static function model(string $root, string $name, array $specs, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $body = self::modelToml($name, array_map(self::parseField(...), $specs));
        $m = \Seha\Model\Models::parse($body);
        $set = \Seha\Model\Models::load($root);
        if (isset($set->models[$name])) {
            throw new \RuntimeException(\Seha\I18n::f('model %s exists already', $name));
        }
        $set = $set->withModel($m);
        $id = $now->setTimezone(new \DateTimeZone('UTC'))->format('Ymd_His') . '_create_' . $m['table'];
        $files = ["contract/models/$name.toml", "data/strata/$id/strata.toml"];
        $j = new self($root);
        try {
            $j->create($files[0], $body);
            $j->create($files[1], $set->stratumToml($name, $id));
            if (\Seha\Model\Typed::isPhpProject($root)) {
                $rel = "app/models/$name.php";
                $j->create($rel, \Seha\Model\Typed::source($set, $name, \Seha\Model\Typed::digest($root, $name)));
                $files[] = $rel;
            }
            return $files;
        } catch (\Throwable $e) {
            $j->undo();
            throw $e;
        }
    }

    private const GALLERY_LAYOUT = '<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><zone name="title">gallery</zone> · gallery</title>
  <link rel="stylesheet" href="/assets/gallery.css">
</head>
<body>
  <header><a href="/" class="brand">gallery</a><span><if user>{ user.id }</if></span></header>
  <main>
    <zone>
  </main>
</body>
</html>
';

    private const GALLERY_CSS = ':root{--bg:#0F1115;--sf:#161920;--rs:#1D2129;--ln:#2A2F38;--ink:#E6E8EB;--mute:#9AA1AC;--ok:#10B981;--info:#2563EB;--fault:#DC2626;color-scheme:dark}
@media (prefers-color-scheme:light){:root{--bg:#F8F9FA;--sf:#FFFFFF;--rs:#F1F3F5;--ln:#D9DDE3;--ink:#111318;--mute:#4B5260;color-scheme:light}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.5 Inter,system-ui,sans-serif}
a{color:var(--info);text-decoration:none}a:hover{text-decoration:underline}:focus-visible{outline:2px solid var(--info);outline-offset:2px}
header{display:flex;justify-content:space-between;padding:12px 24px;border-bottom:1px solid var(--ln);background:var(--sf)}
.brand{color:var(--ink);font-weight:600}header span{color:var(--mute);font-family:ui-monospace,monospace;font-size:13px}
main{max-width:1100px;margin:0 auto;padding:24px}h1{font-size:20px;font-weight:600;margin:8px 0 16px}h2{font-size:16px;font-weight:600;margin:24px 0 8px}
.crumbs{font-size:13px}.mono{font-family:ui-monospace,monospace;font-size:13px}.mute{color:var(--mute)}
table{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums;border:1px solid var(--ln)}
th,td{border-bottom:1px solid var(--ln);padding:6px 12px;text-align:left;vertical-align:top}th{font-weight:500;color:var(--mute);background:var(--sf)}
tbody tr:hover{background:var(--rs)}
dl{display:grid;grid-template-columns:180px 1fr;gap:6px 16px;border:1px solid var(--ln);padding:12px 16px;background:var(--sf)}dt{color:var(--mute)}dd{margin:0}
.grid label{display:grid;grid-template-columns:180px 1fr;gap:16px;align-items:center}
input,textarea,select,button{font:inherit;color:var(--ink);background:var(--rs);border:1px solid var(--ln);border-radius:3px;padding:4px 8px}
input,textarea,select{width:100%}button{cursor:pointer}.primary{background:var(--ok);border-color:var(--ok);color:#fff}
details{margin:16px 0;border:1px solid var(--ln);padding:8px 12px;background:var(--sf)}summary{cursor:pointer;color:var(--info)}
.danger summary,.danger button{color:var(--fault)}.danger button{border-color:var(--fault);background:none}
.error{border-left:2px solid var(--fault);padding:6px 12px;background:var(--sf)}
';

    private const GALLERY_SIGN_IN_VIEW = '<use layout="gallery">
<fill zone="title">sign in</fill>
<h1>gallery</h1>
<form method="post" class="grid">
  <p><label>email <input type="email" name="email" value="{ form.values.email }" required></label></p>
  <p><label>password <input type="password" name="password" required></label></p>
  <if form.errors.password><p class="error">{ form.messages.password }</p></if>
  <p><button class="primary">OK</button></p>
</form>
';

    private const GALLERY_SIGN_IN_SCHEMA = '{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "gallery.sign_in_send.in",
  "type": "object",
  "additionalProperties": false,
  "required": ["email", "password"],
  "properties": {
    "email": { "type": "string", "minLength": 3, "maxLength": 254 },
    "password": { "type": "string", "minLength": 1, "maxLength": 1024 }
  }
}
';

    private const GALLERY_ROUTES = '
[[route]]
id            = "gallery.sign_in"
method        = "GET"
path          = "/gallery/sign-in"
access        = "public"
public_reason = "Sign-in page of the administration panel."
output        = "schemas/gallery.sign_in.out.json"
view          = "gallery/sign_in"

[[route]]
id            = "gallery.sign_in_send"
method        = "POST"
path          = "/gallery/sign-in"
access        = "public"
public_reason = "Sign-in page of the administration panel."
input         = "schemas/gallery.sign_in_send.in.json"
output        = "schemas/gallery.sign_in_send.out.json"
rate          = "10/min/ip"
view          = "gallery/sign_in"
redirect      = "/gallery"

[[route]]
id            = "gallery.home"
method        = "GET"
path          = "/gallery"
access        = "session"
output        = "schemas/gallery.home.out.json"
view          = "gallery/home"

[[route]]
id            = "gallery.sign_out"
method        = "POST"
path          = "/gallery/sign-out"
access        = "session"
input         = "schemas/gallery.sign_out.in.json"
output        = "schemas/gallery.sign_out.out.json"
view          = "gallery/home"
redirect      = "/gallery/sign-in"
';

    private const GALLERY_HANDLERS = [
        'gallery.sign_in' => [null, '// A page of the administration panel: the view needs no data.', 'return [];'],
        'gallery.sign_in_send' => ['schemas/gallery.sign_in_send.in.json', '// Opens a page session for the administration panel.',
            '$r->signIn($r->input[\'email\'], $r->input[\'password\']);' . "\n" . '        return [];'],
        'gallery.home' => [null, '// A page of the administration panel: the view needs no data.', 'return [];'],
        'gallery.sign_out' => ['schemas/gallery.sign_out.in.json', '// Closes the page session.', '$r->signOut();' . "\n" . '        return [];'],
    ];

    /**
     * Adds the gallery of a model: a page resource under /gallery/<model>s,
     * reserved to the gallery_<model>:read and :write scopes.
     *
     * @return list<string>
     */
    public static function gallery(string $root, string $model): array
    {
        $manifest = is_file("$root/seha.toml") ? \Seha\Gateway\Toml::file("$root/seha.toml") : [];
        if (($manifest['ui']['kind'] ?? '') !== 'matcho') {
            throw new \RuntimeException(\Seha\I18n::t('the gallery needs matcho views (ui = "matcho" in seha.toml)'));
        }
        try {
            $c = Contract::load($root);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(\Seha\I18n::f('contract must load before cutting: %w', $e->getMessage()));
        }
        $m = $c->models->models[$model] ?? null;
        if ($m === null) {
            throw new \RuntimeException(\Seha\I18n::f('unknown model %q (lode cut model %s ...)', $model, $model));
        }
        if ($m['unit'] !== '') {
            throw new \RuntimeException(\Seha\I18n::f('model %s is served by unit %s: not supported by the gallery yet', $model, $m['unit']));
        }
        $needsCode = false;
        foreach ($m['fields'] as $f) {
            if ($f['secret'] || ($f['readonly'] && $f['required'] && $f['default'] === null)) {
                $needsCode = true;
            }
        }
        $read = ["gallery_$model:read"];
        $write = ["gallery_$model:write"];
        $j = new self($root);
        try {
            $files = $j->controllerIn([
                'name' => "gallery_{$model}s",
                'model' => $model,
                'page' => true,
                'path' => '/gallery/' . str_replace('_', '-', $model) . 's',
                'access' => 'session',
                'actions' => $needsCode ? ['index', 'show', 'delete'] : self::ACTIONS,
                'scopes' => ['index' => $read, 'show' => $read, 'create' => $write, 'update' => $write, 'delete' => $write],
                'view' => self::galleryView(...),
            ]);
            array_push($files, ...$j->galleryAccess());
            foreach (['app/views/layouts/gallery.matcho' => self::GALLERY_LAYOUT, 'public/gallery.css' => self::GALLERY_CSS] as $rel => $body) {
                if (!file_exists("$root/$rel")) {
                    $j->create($rel, $body);
                    $files[] = $rel;
                }
            }
            return $files;
        } catch (\Throwable $e) {
            $j->undo();
            throw $e;
        }
    }

    /** @return list<string> */
    private function galleryAccess(): array
    {
        $root = $this->root;
        $files = [];
        if (!isset(Contract::load($root)->routes['gallery.sign_in'])) {
            $old = (string) file_get_contents("$root/contract/routes.toml");
            if ($old !== '' && !str_ends_with($old, "\n")) {
                $old .= "\n";
            }
            $this->rewrite('contract/routes.toml', $old . self::GALLERY_ROUTES);
            foreach (['gallery.sign_in.out', 'gallery.sign_in_send.out', 'gallery.home.out', 'gallery.sign_out.in', 'gallery.sign_out.out'] as $id) {
                $this->create("contract/schemas/$id.json", self::schemaFile($id));
                $files[] = "contract/schemas/$id.json";
            }
            $this->create('contract/schemas/gallery.sign_in_send.in.json', self::GALLERY_SIGN_IN_SCHEMA);
            $this->create('app/views/gallery/sign_in.matcho', self::GALLERY_SIGN_IN_VIEW);
            $files[] = 'app/views/gallery/sign_in.matcho';
            foreach (self::GALLERY_HANDLERS as $id => [$input, $doc, $body]) {
                $in = $input === null ? 'null' : "'$input'";
                $rel = "app/handlers/$id.php";
                $this->create($rel, "<?php\n\ndeclare(strict_types=1);\n\nuse Seha\\Unit\\Request;\n\n$doc\nreturn [\n    'op' => '$id',\n"
                    . "    'input' => $in,\n    'handle' => static function (Request \$r): array {\n        $body\n    },\n];\n");
                $files[] = $rel;
            }
        }
        $c = Contract::load($root);
        $b = "<use layout=\"gallery\">\n<fill zone=\"title\">gallery</fill>\n<h1>gallery</h1>\n<ul class=\"models\">\n";
        foreach ($c->resources as $rs) {
            if (str_starts_with($rs['name'], 'gallery_')) {
                $b .= '  <li><a href="/gallery/' . str_replace('_', '-', $rs['model']) . "s\">{$rs['model']}</a></li>\n";
            }
        }
        $b .= "</ul>\n<form method=\"post\">\n  <button formaction=\"/gallery/sign-out\">" . \Seha\I18n::t('Sign out') . "</button>\n</form>\n";
        $rel = 'app/views/gallery/home.matcho';
        if (file_exists("$root/$rel")) {
            $this->rewrite($rel, $b);
        } else {
            $this->create($rel, $b);
        }
        $files[] = $rel;
        return $files;
    }

    /** @param array<string, mixed> $m */
    private static function galleryFields(array $m, string $from): string
    {
        $b = '';
        foreach ($m['fields'] as $f) {
            if ($f['readonly']) {
                continue;
            }
            $n = $f['name'];
            $val = match ($from) {
                'form' => "{ form.values.$n }",
                'row' => "{ $n }",
                default => '',
            };
            $is = static fn(string $v): string => match (true) {
                $from === 'form' => "form.values.$n == \"$v\"",
                $f['type'] === 'bool' => "$n == $v",
                default => "$n == \"$v\"",
            };
            $req = $f['required'] ? ' required' : '';
            $b .= "  <p><label>$n ";
            if ($f['secret']) {
                $b .= "<input type=\"password\" name=\"$n\"$req>";
            } elseif ($f['type'] === 'text') {
                $b .= "<textarea name=\"$n\" rows=\"6\"$req>$val</textarea>";
            } elseif ($f['type'] === 'bool' || $f['type'] === 'enum') {
                $opts = $f['type'] === 'bool' ? ['false', 'true'] : $f['values'];
                $b .= "<select name=\"$n\"$req>";
                if ($f['type'] === 'enum') {
                    $b .= '<option value="">-</option>';
                }
                foreach ($opts as $o) {
                    $b .= $from === 'empty' ? "<option value=\"$o\">$o</option>"
                        : "<if {$is($o)}><option value=\"$o\" selected>$o</option><else><option value=\"$o\">$o</option></if>";
                }
                $b .= '</select>';
            } else {
                $typ = $f['type'] === 'int' ? 'number' : 'text';
                $v = $val === '' ? '' : " value=\"$val\"";
                $b .= "<input type=\"$typ\" name=\"$n\"$req$v>";
            }
            $b .= "</label></p>\n";
            if ($from === 'form') {
                $b .= "  <if form.errors.$n><p class=\"error\">{ form.messages.$n }</p></if>\n";
            }
        }
        return $b;
    }

    /**
     * @param array<string, mixed> $m
     * @param list<string> $want
     */
    private static function galleryView(string $path, array $m, string $action, array $want): string
    {
        $t = \Seha\I18n::t(...);
        $name = $m['model'];
        $listed = array_slice(array_values(array_filter($m['fields'], static fn(array $f): bool => !$f['secret'] && $f['type'] !== 'text')), 0, 5);
        $b = "<use layout=\"gallery\">\n<fill zone=\"title\">$name</fill>\n<nav class=\"crumbs\"><a href=\"$path\">$name</a></nav>\n";
        switch ($action) {
            case 'index':
                $b .= "<h1>$name</h1>\n";
                if (in_array('create', $want, true)) {
                    $b .= "<details class=\"new\">\n<summary>{$t('New')}</summary>\n<form method=\"post\" class=\"grid\">\n";
                    $b .= self::galleryFields($m, 'empty');
                    $b .= "  <p><button class=\"primary\">{$t('Create')}</button></p>\n</form>\n</details>\n";
                }
                $b .= "<table>\n<thead><tr><th>id</th>";
                foreach ($listed as $f) {
                    $b .= "<th>{$f['name']}</th>";
                }
                $b .= "</tr></thead>\n<tbody>\n<each item in items>\n<tr><td class=\"mono\"><a href=\"$path/{ item.id }\">{ item.id }</a></td>";
                foreach ($listed as $f) {
                    $b .= "<td>{ item.{$f['name']} }</td>";
                }
                $b .= "</tr>\n<empty>\n<tr><td colspan=\"" . (count($listed) + 1) . "\" class=\"mute\">{$t('No rows.')}</td></tr>\n</each>\n</tbody>\n</table>\n";
                break;
            case 'show':
                $b .= "<h1 class=\"mono\">{ id }</h1>\n<dl>\n";
                foreach ($m['fields'] as $f) {
                    if (!$f['secret']) {
                        $b .= "  <dt>{$f['name']}</dt><dd>{ {$f['name']} }</dd>\n";
                    }
                }
                $b .= "</dl>\n";
                if (in_array('update', $want, true)) {
                    $b .= "<h2>{$t('Edit')}</h2>\n<form method=\"post\" class=\"grid\">\n" . self::galleryFields($m, 'row');
                    $b .= "  <p><button class=\"primary\">{$t('Save')}</button></p>\n</form>\n";
                }
                if (in_array('delete', $want, true)) {
                    $b .= "<details class=\"danger\">\n<summary>{$t('Delete')}</summary>\n<form method=\"post\">\n  <p>{$t('Delete this row? This cannot be undone.')}</p>\n"
                        . "  <button formaction=\"$path/{ id }/delete\">{$t('Delete')}</button>\n</form>\n</details>\n";
                }
                break;
            case 'create':
            case 'update':
                $b .= "<h1>$name</h1>\n<p class=\"error\">{$t('Some fields are invalid.')}</p>\n<form method=\"post\" class=\"grid\">\n"
                    . self::galleryFields($m, 'form') . "  <p><button class=\"primary\">{$t('Save')}</button></p>\n</form>\n";
                break;
            default:
                $b .= "<h1>$name</h1>\n<p class=\"error\">{$t('Not deleted.')}</p>\n";
        }
        return $b;
    }

    private function create(string $rel, string $data): void
    {
        $p = "{$this->root}/$rel";
        if (file_exists($p) || is_link($p)) {
            throw new \RuntimeException("$rel exists already");
        }
        if (!is_dir(dirname($p)) && !mkdir(dirname($p), 0o755, true) && !is_dir(dirname($p))) {
            throw new \RuntimeException('cannot create ' . dirname($rel));
        }
        $f = @fopen($p, 'x');
        if ($f === false) {
            throw new \RuntimeException("cannot create $rel");
        }
        $this->created[] = $rel;
        $ok = fwrite($f, $data) === strlen($data);
        fclose($f);
        if (!$ok) {
            throw new \RuntimeException("cannot write $rel");
        }
    }

    private function rewrite(string $rel, string $data): void
    {
        $p = "{$this->root}/$rel";
        $old = file_get_contents($p);
        if ($old === false) {
            throw new \RuntimeException("cannot read $rel");
        }
        $this->restored[$rel] ??= $old;
        if (file_put_contents($p, $data) !== strlen($data)) {
            throw new \RuntimeException("cannot write $rel");
        }
    }

    private function undo(): void
    {
        foreach (array_reverse($this->created) as $rel) {
            @unlink("{$this->root}/$rel");
        }
        foreach ($this->restored as $rel => $old) {
            file_put_contents("{$this->root}/$rel", $old);
        }
    }
}
