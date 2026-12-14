<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The first rows of a digest, under the header of their columns, the name first. */
final class DigestTable
{
    /** @var list<list<Cell>> */
    public readonly array $rows;

    /**
     * @param list<string>     $columns
     * @param list<list<Cell>> $rows    a cell per column; the `title` of a cell in a tone is its word
     */
    public function __construct(
        public readonly array $columns,
        array $rows,
    ) {
        $this->rows = \array_slice($rows, 0, Digest::MAX_LINES);
    }
}
