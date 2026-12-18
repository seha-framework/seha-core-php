<?php

declare(strict_types=1);

namespace Seha\Matcho;

/**
 * A node of a compiled view. kind: text, value, tag, if, each, zone, part.
 *   text  s
 *   value path, line
 *   tag   parts (string or attribute array{pieces, url, line}), csrf
 *   if    branches (list of array{cond, body}), els, hasElse
 *   each  name, path, body, empty, hasEmpty, line
 *   zone  name ('' for the page content), def
 *   part  name, line
 */
final class Node
{
    public string $s = '';
    /** @var list<string> */
    public array $path = [];
    public int $line = 0;
    /** @var list<string|array{pieces: list<array{0: string, 1: ?list<string>}>, url: bool, line: int}> */
    public array $parts = [];
    public bool $csrf = false;
    /** @var list<array{cond: array<string, mixed>, body: list<Node>}> */
    public array $branches = [];
    /** @var list<Node> */
    public array $els = [];
    public bool $hasElse = false;
    public string $name = '';
    /** @var list<Node> */
    public array $body = [];
    /** @var list<Node> */
    public array $empty = [];
    public bool $hasEmpty = false;
    /** @var list<Node> */
    public array $def = [];

    public function __construct(public readonly string $kind)
    {
    }
}
