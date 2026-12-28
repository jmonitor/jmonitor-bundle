<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;

final class ScreenView
{
    /**
     * @param list<Table>                             $tables
     * @param list<Tile>                              $tiles
     * @param array{title: string, text: string}|null $emptyState
     * @param list<Digest>                            $digests
     * @param ?string                                 $sort       the sort its first table shows in place of the default one, in descending order
     * @param bool                                    $idle       whether its tables only list what recorded nothing
     * @param list<Heading|DetailRow|DetailCard|Table|Lanes|Sheets> $detail what stands over its tables: the rows of cards, which tell its figures in place of its tiles, and the tables, the lanes or the sheets among them; with a row, the tiles only give their checks; a card set alone leaves the tiles as they are
     * @param array<string, string>                   $query      what a link to the screen carries to show it the same, beside its period and its sort
     * @param bool                                    $totalled   whether its tiles are told as totals beside a detail without a row of cards; they only give their checks otherwise
     */
    public function __construct(
        public readonly array $tables = [],
        public readonly ?RaisedChecks $raised = null,
        public readonly array $tiles = [],
        public readonly ?array $emptyState = null,
        public readonly array $digests = [],
        public readonly ?StackGlance $stack = null,
        public readonly ?Drawer $drawer = null,
        public readonly ?string $sort = null,
        public readonly ?Version $version = null,
        public readonly bool $idle = false,
        public readonly array $detail = [],
        public readonly array $query = [],
        public readonly bool $totalled = true,
    ) {}

    public function hasCards(): bool
    {
        return array_filter($this->detail, static fn(object $part): bool => $part instanceof DetailRow) !== [];
    }

    public function isEmpty(): bool
    {
        if ($this->idle) {
            return true;
        }

        foreach ($this->detail as $part) {
            if (($part instanceof Lanes && $part->lanes !== []) || ($part instanceof Sheets && $part->sheets !== [])) {
                return false;
            }
        }

        return !isset($this->tables[0]) || $this->tables[0]->rows === [];
    }
}
