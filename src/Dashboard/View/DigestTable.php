<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The first rows of a digest, under the header of their columns, the name first. */
final class DigestTable
{
    /**
     * @param list<Column>          $columns
     * @param list<Row>             $rows
     * @param string                $sort      the one its header shows
     * @param 'asc'|'desc'          $direction
     * @param ?string               $noun      what its rows are, when its title does not say it
     * @param array<string, string> $query     the sort its screen opens on, none for the default one
     */
    private function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly string $sort,
        public readonly string $direction,
        public readonly ?string $noun,
        public readonly array $query,
    ) {}

    /**
     * @param list<Column> $columns
     * @param list<Row>    $rows     in the order of the sort
     * @param list<Row>    $others   what is not listed one by one, shown last while there is room
     * @param ?string      $resting  the column that orders the rows, and that the header shows, while none has a problem and no sort is chosen
     * @param bool         $followed whether its screen has the same sorts
     */
    public static function of(array $columns, array $rows, array $others, CardSort $sort, ?string $resting = null, ?string $noun = null, bool $followed = true): ?self
    {
        $rows = \array_slice($rows, 0, Digest::MAX_LINES);

        if ($rows === [] && $others === []) {
            return null;
        }

        return new self(
            $columns,
            [...$rows, ...\array_slice($others, 0, Digest::MAX_LINES - \count($rows))],
            $sort->chosen || $resting === null || Row::anyTagged($rows) ? $sort->sort : $resting,
            $sort->direction,
            $noun,
            $followed && $sort->chosen ? ['sort' => $sort->sort, 'dir' => $sort->direction] : [],
        );
    }

    /** Whether a narrow card leaves this column out. */
    public function isSpare(Column $column): bool
    {
        if ($column->yieldsTo !== null) {
            return $column->sort !== $this->sort;
        }

        foreach ($this->columns as $other) {
            if ($other->yieldsTo === $column->id && $other->sort === $this->sort) {
                return true;
            }
        }

        return $column->spare;
    }

    /** @return 'asc'|'desc' what a click on the header of this sort asks for */
    public function directionFor(string $sort): string
    {
        if ($sort === $this->sort) {
            return $this->direction === 'desc' ? 'asc' : 'desc';
        }

        foreach ($this->columns as $column) {
            if ($column->sort === $sort && $column->ascending) {
                return 'asc';
            }
        }

        return 'desc';
    }
}
