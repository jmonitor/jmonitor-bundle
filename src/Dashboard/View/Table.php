<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Table
{
    /**
     * @param list<Column> $columns
     * @param list<Row>    $rows
     * @param ?string      $note        what the figures cover, beside the count
     * @param bool         $partsLegend whether its header names the parts of its split cells
     * @param bool         $titled      whether it shows its line of title, count and legend; without it, its title is only read aloud
     * @param bool         $counted     whether its line of title shows its count and its note
     * @param ?string      $hint        read on hover of its title
     * @param ?BoxAge      $age         how old its rows are, shown beside its title
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly array $columns,
        public readonly array $rows,
        public readonly int $remaining = 0,
        public readonly string $noun = 'row',
        private readonly ?string $pluralNoun = null,
        public readonly ?string $note = null,
        public readonly bool $partsLegend = false,
        public readonly ?string $footnote = null,
        public readonly bool $titled = true,
        public readonly bool $counted = true,
        public readonly ?string $hint = null,
        public readonly ?BoxAge $age = null,
    ) {}

    public function withAge(BoxAge $age): self
    {
        return new self($this->id, $this->title, $this->columns, $this->rows, $this->remaining, $this->noun, $this->pluralNoun, $this->note, $this->partsLegend, $this->footnote, $this->titled, $this->counted, $this->hint, $age);
    }

    public function nounFor(int $count): string
    {
        return $count === 1 ? $this->noun : $this->pluralNoun ?? $this->noun . 's';
    }
}
