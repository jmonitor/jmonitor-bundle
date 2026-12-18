<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** One row of a card, as its face shows it. */
final class FaceItem
{
    /**
     * @param ?string $unit   what its value counts, such as "calls"
     * @param ?string $detail what goes with its value, such as "avg 212 ms" or "every 1 hour"
     * @param ?Tag    $tag    the worst of its row
     * @param ?string $count  how many rows it stands for, when it is none of them, such as "+12"
     */
    public function __construct(
        public readonly Cell $name,
        public readonly Cell $value,
        public readonly ?string $unit = null,
        public readonly ?string $detail = null,
        public readonly ?Tag $tag = null,
        public readonly ?string $count = null,
        public readonly bool $muted = false,
    ) {}

    /**
     * @param string $name  the column of the row that names it
     * @param string $value the column it is read by
     */
    public static function of(Row $row, string $name, string $value, ?string $unit = null, ?string $detail = null): self
    {
        $tags = array_merge(...array_values(array_map(static fn(Cell $cell): array => $cell->kind === 'tags' ? $cell->tags : [], $row->cells)));

        return new self($row->cells[$name], $row->cells[$value], $unit, $detail, $tags[0] ?? null, muted: $row->muted);
    }
}
