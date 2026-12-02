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
     */
    public function __construct(
        public readonly array $tables = [],
        public readonly ?RaisedChecks $raised = null,
        public readonly ?Map $map = null,
        public readonly ?Places $places = null,
        public readonly ?Status $status = null,
        public readonly ?Alerts $alerts = null,
        public readonly array $tiles = [],
        public readonly ?array $emptyState = null,
    ) {}

    public function isEmpty(): bool
    {
        return !isset($this->tables[0]) || $this->tables[0]->rows === [];
    }
}
