<?php

declare(strict_types=1);

namespace Seha\Gateway;

/** An HTTP response under construction. */
final class HttpResponse
{
    /** @var list<array{0: string, 1: string}> */
    public array $headers = [];
    public int $status = 200;
    public string $body = '';

    public function set(string $name, string $value): void
    {
        $this->remove($name);
        $this->headers[] = [$name, $value];
    }

    public function add(string $name, string $value): void
    {
        $this->headers[] = [$name, $value];
    }

    public function remove(string $name): void
    {
        $this->headers = array_values(array_filter($this->headers, static fn($h) => strcasecmp($h[0], $name) !== 0));
    }

    public function get(string $name): ?string
    {
        foreach ($this->headers as [$n, $v]) {
            if (strcasecmp($n, $name) === 0) {
                return $v;
            }
        }
        return null;
    }

    public function json(int $status, mixed $value): void
    {
        $this->status = $status;
        try {
            $this->body = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        } catch (\JsonException) {
            $this->status = 500;
            $this->body = '{"ok":false,"error":{"code":"SEHA-SYS-0001","kind":"system.fault","message":'
                . json_encode(\Seha\I18n::t('Internal error.'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '}}' . "\n";
        }
        $this->set('Content-Type', 'application/json; charset=utf-8');
        $this->set('Content-Length', (string) strlen($this->body));
    }

    public function emit(): void
    {
        http_response_code($this->status);
        header_remove('X-Powered-By');
        foreach ($this->headers as [$n, $v]) {
            header("$n: $v", false);
        }
        echo $this->body;
    }
}
