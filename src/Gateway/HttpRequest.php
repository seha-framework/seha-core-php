<?php

declare(strict_types=1);

namespace Seha\Gateway;

/** An HTTP request, independent of the PHP server API (tests build it directly). */
final class HttpRequest
{
    /**
     * @param array<string, list<string>> $headers lower-case names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $target,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $remoteAddr,
        public readonly bool $bodyTooLarge = false,
    ) {
    }

    public static function fromGlobals(int $bodyLimit): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (is_string($v) && str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))][] = $v;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $name) {
            if (isset($_SERVER[$k]) && $_SERVER[$k] !== '') {
                $headers[$name] = [(string) $_SERVER[$k]];
            }
        }
        $in = fopen('php://input', 'rb');
        $body = $in === false ? '' : (string) stream_get_contents($in, $bodyLimit + 1);
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            $headers,
            strlen($body) > $bodyLimit ? '' : $body,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            strlen($body) > $bodyLimit,
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)][0] ?? '';
    }

    /** @return list<string> */
    public function headerValues(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function path(): string
    {
        $q = strpos($this->target, '?');
        return $q === false ? $this->target : substr($this->target, 0, $q);
    }

    /**
     * Query parameters in request order; repeated names keep every value.
     *
     * @return array<string, list<string>>|null null when the query string is malformed
     */
    public function query(): ?array
    {
        $q = strpos($this->target, '?');
        if ($q === false || $q === strlen($this->target) - 1) {
            return [];
        }
        $out = [];
        foreach (explode('&', substr($this->target, $q + 1)) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            if (preg_match('/%(?![0-9A-Fa-f]{2})|;/', $pair) === 1) {
                return null;
            }
            $k = urldecode($k);
            $v = urldecode($v);
            if (!mb_check_encoding($k, 'UTF-8') || !mb_check_encoding($v, 'UTF-8')) {
                return null;
            }
            $out[$k][] = $v;
        }
        return $out;
    }

    /** Cookie value by name; null when absent. */
    public function cookie(string $name): ?string
    {
        foreach ($this->headerValues('cookie') as $line) {
            foreach (explode(';', $line) as $part) {
                [$k, $v] = array_pad(explode('=', trim($part), 2), 2, null);
                if ($k === $name && $v !== null) {
                    return trim($v, '"');
                }
            }
        }
        return null;
    }

    public function hasCookies(): bool
    {
        return $this->headerValues('cookie') !== [];
    }
}
