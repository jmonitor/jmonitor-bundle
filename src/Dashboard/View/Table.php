<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Table
{
    /**
     * @param list<Column> $columns
     * @param list<Row>    $rows
     * @param bool         $titled whether it shows its line of title; without it, its title is only read aloud
     * @param ?string      $hint   read on hover of its title
     * @param ?BoxAge      $age    how old its rows are, shown beside its title
     * @param ?ValueBadge  $badge  what its rows amount to, shown beside its title
     * @param bool         $wide   whether its columns need the whole width of a modal
     * @param ?Fold        $fold   when it only shows its first rows until its reader asks for the others
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly array $columns,
        public readonly array $rows,
        public readonly int $remaining = 0,
        public readonly string $noun = 'row',
        private readonly ?string $pluralNoun = null,
        public readonly bool $titled = true,
        public readonly ?string $hint = null,
        public readonly ?BoxAge $age = null,
        public readonly ?ValueBadge $badge = null,
        public readonly bool $wide = false,
        public readonly ?Fold $fold = null,
    ) {}

    public function withAge(BoxAge $age): self
    {
        return new self($this->id, $this->title, $this->columns, $this->rows, $this->remaining, $this->noun, $this->pluralNoun, $this->titled, $this->hint, $age, $this->badge, $this->wide, $this->fold);
    }

    public function nounFor(int $count): string
    {
        return $count === 1 ? $this->noun : $this->pluralNoun ?? $this->noun . 's';
    }
}
