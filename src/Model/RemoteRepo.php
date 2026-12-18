<?php

declare(strict_types=1);

namespace Seha\Model;

use Seha\Unit\Client;

/** The repository of a model served by another unit: model:<m>.<op> on that unit. */
final class RemoteRepo
{
    public function __construct(private readonly string $name, private readonly Client $client)
    {
    }

    /** @param array<string, mixed> $payload */
    private function op(string $op, array $payload): array
    {
        $out = $this->client->call("model:{$this->name}.$op", $payload);
        return is_array($out) ? $out : [];
    }

    /** @return array<string, mixed> */
    public function find(string|int $id): array
    {
        return $this->op('find', ['id' => $id]);
    }

    /**
     * @param array<string, mixed> $filter
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    public function list(array $filter = [], string $order = '', bool $desc = false, string $cursor = '', int $limit = 0): array
    {
        $out = $this->op('list', ['filter' => $filter === [] ? new \stdClass() : $filter, 'order' => $order, 'desc' => $desc,
            'cursor' => $cursor, 'limit' => $limit]);
        return [array_values($out['items'] ?? []), (string) ($out['next'] ?? '')];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $fixed @return array<string, mixed> */
    public function create(array $input, array $fixed = []): array
    {
        return $this->op('create', ['input' => $input === [] ? new \stdClass() : $input, 'fixed' => $fixed === [] ? new \stdClass() : $fixed]);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function update(string|int $id, array $input): array
    {
        return $this->op('update', ['id' => $id, 'input' => $input === [] ? new \stdClass() : $input]);
    }

    /** @return array<string, mixed> */
    public function delete(string|int $id): array
    {
        return $this->op('delete', ['id' => $id]);
    }
}
