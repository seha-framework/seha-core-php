<?php

declare(strict_types=1);

namespace Seha\Gateway;

/** Local welcome page, built from the template shared by every core (welcome/). */
final class Welcome
{
    private static ?array $files = null;

    /** @return array{page: string, css: string, js: string, texts: array} */
    public static function files(): array
    {
        if (self::$files === null) {
            $d = dirname(__DIR__, 2) . '/welcome';
            self::$files = [
                'page' => (string) file_get_contents("$d/page.html"),
                'css' => (string) file_get_contents("$d/welcome.css"),
                'js' => (string) file_get_contents("$d/welcome.js"),
                'texts' => json_decode((string) file_get_contents("$d/texts.json"), true, 8, JSON_THROW_ON_ERROR),
            ];
        }
        return self::$files;
    }

    public static function csp(): string
    {
        $f = self::files();
        $h = static fn(string $s): string => base64_encode(hash('sha256', $s, true));
        return "default-src 'none'; style-src 'sha256-" . $h($f['css']) . "'; script-src 'sha256-" . $h($f['js'])
            . "'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";
    }

    /** "fr" when French ranks before English in Accept-Language. */
    public static function pickLang(string $header): string
    {
        foreach (explode(',', $header) as $part) {
            $tag = strtolower(trim(explode(';', $part, 2)[0]));
            if (str_starts_with($tag, 'fr')) {
                return 'fr';
            }
            if (str_starts_with($tag, 'en')) {
                return 'en';
            }
        }
        return 'en';
    }

    /** @param list<array{method: string, path: string, access: string, id: string}> $routes */
    public static function page(string $acceptLanguage, string $project, string $addr, string $core, string $coreId,
        int $minLength, bool $login, bool $signup, array $routes): string
    {
        $f = self::files();
        $public = count(array_filter($routes, static fn(array $r): bool => $r['access'] === 'public'));
        $ctx = array_merge($f['texts'][self::pickLang($acceptLanguage)], [
            'css' => $f['css'], 'js' => $f['js'], 'project' => $project, 'env' => 'local', 'addr' => $addr,
            'routes' => $routes, 'routes_count' => count($routes), 'public_count' => $public, 'core' => $core,
            'core_id' => $coreId, 'min_length' => $minLength, 'login' => $login, 'signup' => $signup,
        ]);
        return self::render($f['page'], $ctx);
    }

    /**
     * {{name}} escaped, {{!name}} raw, {{#name}}...{{/name}} when true or once per list item,
     * {{^name}}...{{/name}} when false.
     */
    public static function render(string $tpl, array $ctx): string
    {
        $out = '';
        $i = 0;
        while (preg_match('/\{\{([#^\/!]?)(\w+)\}\}/', $tpl, $m, PREG_OFFSET_CAPTURE, $i) === 1) {
            $start = $m[0][1];
            $after = $start + strlen($m[0][0]);
            $out .= substr($tpl, $i, $start - $i);
            [$kind, $name] = [$m[1][0], $m[2][0]];
            if ($kind === '#' || $kind === '^') {
                $close = '{{/' . $name . '}}';
                $end = strpos($tpl, $close, $after);
                if ($end === false) {
                    throw new \RuntimeException("welcome: section $name not closed");
                }
                $inner = substr($tpl, $after, $end - $after);
                $v = $ctx[$name] ?? null;
                if ($kind === '^') {
                    if (!$v) {
                        $out .= self::render($inner, $ctx);
                    }
                } elseif (is_array($v) && array_is_list($v)) {
                    foreach ($v as $item) {
                        $out .= self::render($inner, array_merge($ctx, $item));
                    }
                } elseif ($v) {
                    $out .= self::render($inner, $ctx);
                }
                $i = $end + strlen($close);
                continue;
            }
            if ($kind === '/') {
                throw new \RuntimeException("welcome: unbalanced $name");
            }
            if (!array_key_exists($name, $ctx)) {
                throw new \RuntimeException("welcome: unknown value $name");
            }
            $v = $ctx[$name];
            $s = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
            $out .= $kind === '!' ? $s : str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&#34;', '&#39;'], $s);
            $i = $after;
        }
        return $out . substr($tpl, $i);
    }
}
