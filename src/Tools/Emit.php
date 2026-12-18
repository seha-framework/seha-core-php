<?php

declare(strict_types=1);

namespace Seha\Tools;

use Seha\Model\Models;

use Seha\Gateway\Contract;
use Seha\Gateway\Route;

/**
 * contract/emitted/openapi.json and client.d.ts, byte for byte the files the
 * Go core writes for the same contract.
 */
final class Emit
{
    private const STATUS_TEXT = [
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 400 => 'Bad Request', 401 => 'Unauthorized',
        403 => 'Forbidden', 404 => 'Not Found', 409 => 'Conflict', 413 => 'Content Too Large',
        415 => 'Unsupported Media Type', 422 => 'Unprocessable Content', 429 => 'Too Many Requests',
        500 => 'Internal Server Error', 503 => 'Service Unavailable',
    ];
    private const PARAM_MAX = ['uuid' => 36, 'int' => 16, 'slug' => 128];

    /** @var array<string, mixed> raw schemas by file, objects as stdClass */
    private array $raw = [];

    public function __construct(private readonly string $root, private readonly Contract $contract)
    {
    }

    private function raw(string $file): \stdClass
    {
        $derived = Models::parseRef($file);
        if ($derived !== null && !isset($this->raw[$file])) {
            $this->raw[$file] = json_decode(Models::canonical($this->contract->models->schema($derived[0], $derived[1])), false);
        }
        if (!isset($this->raw[$file])) {
            $v = json_decode((string) file_get_contents("{$this->root}/contract/$file"), false, 512, JSON_THROW_ON_ERROR);
            if (!$v instanceof \stdClass) {
                throw new \RuntimeException("$file: object expected");
            }
            $this->raw[$file] = $v;
        }
        return $this->raw[$file];
    }

    public static function schemaName(string $file): string
    {
        if (str_starts_with($file, 'model:')) {
            return 'model.' . substr($file, 6);
        }
        $b = basename($file);
        return str_ends_with($b, '.json') ? substr($b, 0, -5) : $b;
    }

    private static function ref(string $file): array
    {
        return ['$ref' => '#/components/schemas/' . self::schemaName($file)];
    }

    private static function clean(\stdClass $raw): \stdClass
    {
        $out = clone $raw;
        unset($out->{'$schema'}, $out->{'$id'});
        return $out;
    }

    /** @return list<int> */
    private static function errorStatuses(Route $r): array
    {
        $s = [400];
        if ($r->access !== 'public') {
            $s[] = 401;
        }
        if ($r->access === 'scope' || $r->input !== null) {
            $s[] = 403;
        }
        if ($r->params !== []) {
            $s[] = 404;
        }
        if ($r->input !== null) {
            array_push($s, 413, 415);
        }
        if ($r->idempotent) {
            $s[] = 409;
        }
        array_push($s, 422, 429, 500, 503);
        sort($s);
        return $s;
    }

    public function openapi(string $title, string $version): string
    {
        $schemas = [];
        $add = function (string $file) use (&$schemas): void {
            $name = self::schemaName($file);
            $v = self::clean($this->raw($file));
            if (isset($schemas[$name]) && self::canonical($schemas[$name]) !== self::canonical($v)) {
                throw new \RuntimeException("two schemas share the component name \"$name\"");
            }
            $schemas[$name] = $v;
        };
        $paramSchemas = [];
        foreach (Contract::PARAM_FORMATS as $k => $re) {
            $paramSchemas[$k] = $k === 'uuid'
                ? ['type' => 'string', 'format' => 'uuid', 'maxLength' => 36]
                : ['type' => 'string', 'pattern' => substr($re, 1, -2), 'maxLength' => self::PARAM_MAX[$k]];
        }

        $paths = [];
        foreach ($this->contract->routes as $r) {
            if ($r->isPage()) {
                continue;
            }
            $op = ['operationId' => $r->id, 'x-seha-access' => $r->access, 'tags' => [explode('.', $r->id, 2)[0]]];
            switch ($r->access) {
                case 'public':
                    $op['security'] = [];
                    $op['x-seha-public-reason'] = $this->publicReason($r);
                    break;
                case 'session':
                    $op['security'] = [['bearer' => []]];
                    break;
                default:
                    $op['security'] = [['bearer' => array_values($r->scopes)]];
            }
            if ($r->rate !== null) {
                $op['x-seha-rate'] = (string) $r->rate;
            }
            if ($r->unit !== '') {
                $op['x-seha-unit'] = $r->unit;
            }
            $params = [];
            foreach ($r->segs as [, $name]) {
                if ($name !== '') {
                    $params[] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => $paramSchemas[$r->params[$name]]];
                }
            }
            if ($r->queryFile !== null) {
                $add($r->queryFile);
                $q = $this->raw($r->queryFile);
                $req = array_flip(is_array($q->required ?? null) ? $q->required : []);
                $props = isset($q->properties) ? get_object_vars($q->properties) : [];
                ksort($props, SORT_STRING);
                foreach ($props as $k => $p) {
                    $params[] = ['name' => (string) $k, 'in' => 'query', 'required' => isset($req[$k]), 'schema' => self::clean($p)];
                }
            }
            if ($r->idempotent) {
                $params[] = ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true,
                    'schema' => ['type' => 'string', 'minLength' => 16, 'maxLength' => 128]];
            }
            if ($params !== []) {
                $op['parameters'] = $params;
            }
            if ($r->inputFile !== null) {
                $add($r->inputFile);
                $op['requestBody'] = ['required' => true,
                    'content' => ['application/json' => ['schema' => self::ref($r->inputFile)]]];
            }
            $add($r->outputFile);
            $responses = [(string) $r->status => [
                'description' => self::STATUS_TEXT[$r->status],
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['ok', 'data', 'meta'],
                    'properties' => [
                        'ok' => ['const' => true],
                        'data' => self::ref($r->outputFile),
                        'meta' => ['$ref' => '#/components/schemas/seha.meta'],
                    ],
                ]]],
            ]];
            foreach (self::errorStatuses($r) as $st) {
                $responses[(string) $st] = ['$ref' => "#/components/responses/E$st"];
            }
            $op['responses'] = $responses;
            $paths[$r->path][strtolower($r->method)] = $op;
        }

        $schemas['seha.meta'] = ['type' => 'object', 'required' => ['trace'],
            'properties' => [
                'trace' => ['type' => 'string', 'maxLength' => 32],
                'page' => ['type' => 'object', 'required' => ['limit'], 'additionalProperties' => false,
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                        'next' => ['type' => 'string', 'maxLength' => 512],
                    ]],
            ]];
        $schemas['seha.error'] = [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['ok', 'error', 'meta'],
            'properties' => [
                'ok' => ['const' => false],
                'error' => [
                    'type' => 'object', 'required' => ['code', 'kind', 'message'],
                    'properties' => [
                        'code' => ['type' => 'string', 'pattern' => '^SEHA-[A-Z]+-[0-9]{4}$'],
                        'kind' => ['type' => 'string'],
                        'message' => ['type' => 'string'],
                        'fields' => ['type' => 'array', 'items' => [
                            'type' => 'object', 'required' => ['path', 'rule'],
                            'properties' => ['path' => ['type' => 'string'], 'rule' => ['type' => 'string']],
                        ]],
                    ],
                ],
                'meta' => ['$ref' => '#/components/schemas/seha.meta'],
            ],
        ];
        $errResponses = [];
        foreach (self::STATUS_TEXT as $st => $text) {
            if ($st >= 400) {
                $errResponses["E$st"] = ['description' => $text,
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/seha.error']]]];
            }
        }
        return self::canonical([
            'openapi' => '3.1.0',
            'info' => ['title' => $title, 'version' => $version],
            'paths' => $paths === [] ? new \stdClass() : $paths,
            'components' => [
                'schemas' => $schemas,
                'responses' => $errResponses,
                'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'PASETO v4.public']],
            ],
        ]);
    }

    private function publicReason(Route $r): string
    {
        return $this->contract->publicReasons[$r->id] ?? '';
    }

    /** JSON as Go's encoder writes it: sorted keys, two-space indent, no HTML escaping, trailing newline. */
    public static function canonical(mixed $v): string
    {
        return self::enc($v, '') . "\n";
    }

    private static function enc(mixed $v, string $ind): string
    {
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
            if ($v === []) {
                return '{}';
            }
            $isObject = true;
        } elseif (is_array($v)) {
            if ($v === []) {
                return '[]';
            }
            $isObject = !array_is_list($v);
        } else {
            return self::scalar($v);
        }
        $in = "$ind  ";
        $parts = [];
        if ($isObject) {
            ksort($v, SORT_STRING);
            foreach ($v as $k => $x) {
                $parts[] = $in . self::scalar((string) $k) . ': ' . self::enc($x, $in);
            }
            return "{\n" . implode(",\n", $parts) . "\n$ind}";
        }
        foreach ($v as $x) {
            $parts[] = $in . self::enc($x, $in);
        }
        return "[\n" . implode(",\n", $parts) . "\n$ind]";
    }

    private static function scalar(mixed $v): string
    {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ── TypeScript ─────────────────────────────────────────────────────

    public static function typeName(string $file): string
    {
        $out = '';
        foreach (preg_split('/[._-]/', self::schemaName($file), -1, PREG_SPLIT_NO_EMPTY) as $p) {
            $out .= strtoupper($p[0]) . substr($p, 1);
        }
        return $out;
    }

    public function typescript(): string
    {
        $types = [];
        $add = function (string $file) use (&$types): string {
            $name = self::typeName($file);
            $body = self::tsType($this->raw($file), '');
            if (isset($types[$name]) && $types[$name] !== $body) {
                throw new \RuntimeException("two schemas share the type name \"$name\"");
            }
            $types[$name] = $body;
            return $name;
        };
        $routes = '';
        foreach ($this->contract->routes as $r) {
            if ($r->isPage()) {
                continue;
            }
            $params = '{}';
            if ($r->params !== []) {
                $ps = [];
                foreach ($r->segs as [, $name]) {
                    if ($name !== '') {
                        $ps[] = self::tsKey($name) . ': string';
                    }
                }
                $params = '{ ' . implode('; ', $ps) . ' }';
            }
            $query = $r->queryFile !== null ? $add($r->queryFile) : 'never';
            $input = $r->inputFile !== null ? $add($r->inputFile) : 'never';
            $output = $add($r->outputFile);
            $routes .= sprintf("  %s: { method: %s; path: %s; access: %s; params: %s; query: %s; input: %s; output: %s; status: %d };\n",
                self::quote($r->id), self::quote($r->method), self::quote($r->path), self::quote($r->access),
                $params, $query, $input, $output, $r->status);
        }
        ksort($types, SORT_STRING);
        $b = "// Generated by `lode contract:emit --ts` from contract/. Do not edit.\n\n";
        foreach ($types as $n => $t) {
            $b .= "export type $n = $t;\n\n";
        }
        return $b . "export interface Routes {\n$routes}\n\nexport type RouteId = keyof Routes;\n";
    }

    private static function quote(string $s): string
    {
        return json_encode($s, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function tsKey(string $k): string
    {
        return preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/D', $k) === 1 ? $k : self::literal($k);
    }

    /** json.Marshal of Go, which escapes <, > and &. */
    private static function literal(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $s === false ? 'unknown' : str_replace(['<', '>', '&'], ['\u003c', '\u003e', '\u0026'], $s);
    }

    private static function tsType(\stdClass $n, string $indent): string
    {
        if (property_exists($n, 'const')) {
            return self::literal($n->const);
        }
        if (isset($n->enum) && is_array($n->enum) && $n->enum !== []) {
            return implode(' | ', array_map(self::literal(...), $n->enum));
        }
        $type = $n->type ?? null;
        $ts = is_string($type) ? [$type] : (is_array($type) ? array_values(array_filter($type, 'is_string')) : []);
        if ($ts === []) {
            return 'unknown';
        }
        $out = [];
        foreach ($ts as $t) {
            switch ($t) {
                case 'string':
                case 'boolean':
                case 'null':
                    $out[] = $t;
                    break;
                case 'integer':
                case 'number':
                    $out[] = 'number';
                    break;
                case 'array':
                    $item = isset($n->items) && $n->items instanceof \stdClass ? self::tsType($n->items, $indent) : 'unknown';
                    if (strpbrk($item, '|{') !== false) {
                        $item = "($item)";
                    }
                    $out[] = $item . '[]';
                    break;
                case 'object':
                    $out[] = self::tsObject($n, $indent);
                    break;
                default:
                    $out[] = 'unknown';
            }
        }
        return implode(' | ', $out);
    }

    private static function tsObject(\stdClass $n, string $indent): string
    {
        $props = isset($n->properties) && $n->properties instanceof \stdClass ? get_object_vars($n->properties) : [];
        if ($props === []) {
            return 'Record<string, never>';
        }
        $req = array_flip(array_filter(is_array($n->required ?? null) ? $n->required : [], 'is_string'));
        ksort($props, SORT_STRING);
        $inner = "$indent  ";
        $b = "{\n";
        foreach ($props as $k => $p) {
            $k = (string) $k;
            $p = $p instanceof \stdClass ? $p : new \stdClass();
            if (isset($p->description) && is_string($p->description) && $p->description !== '') {
                $b .= "$inner/** " . str_replace('*/', '* /', $p->description) . " */\n";
            }
            $b .= $inner . self::tsKey($k) . (isset($req[$k]) ? '' : '?') . ': ' . self::tsType($p, $inner) . ";\n";
        }
        return $b . $indent . '}';
    }
}
