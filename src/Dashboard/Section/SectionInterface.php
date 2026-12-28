<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

interface SectionInterface
{
    /** @return non-empty-string matching [a-z][a-z-]* */
    public function id(): string;

    public function title(): string;

    public function isAvailable(): bool;

    /** @return non-empty-array<string, 'asc'|'desc'> sort id => default direction, the default sort first */
    public function sorts(): array;

    /** The cards its view sets over its tables stand in one row over every section, and its tiles only give their checks. */
    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView;
}
