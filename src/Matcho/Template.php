<?php

declare(strict_types=1);

namespace Seha\Matcho;

/** A compiled .matcho file: a page, a layout (layouts/) or a part (parts/). */
final class Template
{
    public const PAGE = 0;
    public const LAYOUT = 1;
    public const PART = 2;

    public int $kind = self::PAGE;
    public string $layout = '';
    public int $useLine = 0;
    /** @var list<Node> */
    public array $body = [];
    /** @var array<string, list<Node>> */
    public array $fills = [];
    public int $zones = 0;
    /** @var list<string> fields bound by <field> tags; the check accepts them under form */
    public array $fields = [];

    /** A per-resource part: the last segment of its name starts with "_". */
    public static function isFragment(string $name): bool
    {
        $i = strrpos($name, '/');
        return $i !== false && str_starts_with(substr($name, $i + 1), '_');
    }

    /** The template a <part name="..."> refers to. */
    public static function partKey(string $name): string
    {
        return self::isFragment($name) ? $name : "parts/$name";
    }

    public function __construct(public readonly string $name)
    {
        if (str_starts_with($name, 'layouts/')) {
            $this->kind = self::LAYOUT;
        } elseif (str_starts_with($name, 'parts/') || self::isFragment($name)) {
            $this->kind = self::PART;
        }
    }

    public function file(): string
    {
        return $this->name . '.matcho';
    }
}
