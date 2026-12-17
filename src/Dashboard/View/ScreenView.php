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
    ) {}

    public function isEmpty(): bool
    {
        return $this->idle || !isset($this->tables[0]) || $this->tables[0]->rows === [];
    }
}
