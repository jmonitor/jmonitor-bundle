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
     * @param bool                  $cut       whether it leaves rows out
     * @param ?string               $noun      what its rows are, when its title does not say it
     * @param array<string, string> $query     the sort its screen opens on, none for the default one
     */
    private function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly string $sort,
        public readonly string $direction,
        public readonly bool $cut,
        public readonly ?string $noun,
        public readonly array $query,
    ) {}

    /**
     * @param list<Column> $columns
     * @param list<Row>    $rows     in the order of the sort
     * @param list<Row>    $others   what is not listed one by one, shown last while there is room
     * @param int          $count    the rows there are, beyond the given ones, the others aside
     * @param ?string      $resting  the column that orders the rows, and that the header shows, while none has a problem and no sort is chosen
     * @param bool         $followed whether its screen has the same sorts
     */
    public static function of(array $columns, array $rows, array $others, int $count, CardSort $sort, ?string $resting = null, ?string $noun = null, bool $followed = true): ?self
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
            $count + \count($others) > Digest::MAX_LINES,
            $noun,
            $followed && $sort->chosen ? ['sort' => $sort->sort, 'dir' => $sort->direction] : [],
        );
    }

    /** @return 'asc'|'desc' what a click on the header of this sort asks for */
    public function directionFor(string $sort): string
    {
        return $sort === $this->sort && $this->direction === 'desc' ? 'asc' : 'desc';
    }
}
