<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;

final class ScreenView
{
    /**
     * @param list<Table>                             $tables
     * @param list<Tile>                              $tiles
     * @param ?string                                 $server     the name of the web server that answered
     * @param array{title: string, text: string}|null $emptyState
     * @param list<Digest>                            $digests
     */
    public function __construct(
        public readonly array $tables = [],
        public readonly ?RaisedChecks $raised = null,
        public readonly ?string $server = null,
        public readonly ?Cards $cards = null,
        public readonly array $tiles = [],
        public readonly ?array $emptyState = null,
        public readonly array $digests = [],
    ) {}

    public function isEmpty(): bool
    {
        return !isset($this->tables[0]) || $this->tables[0]->rows === [];
    }
}
