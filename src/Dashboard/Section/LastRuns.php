<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/** When the keys of a family last ran, over everything that is kept and not over the period shown alone. */
final class LastRuns
{
    private readonly Period $longest;

    public function __construct(int $retention = Period::SevenDays->value)
    {
        $kept = Period::kept($retention);
        $this->longest = $kept === [] ? Period::OneHour : $kept[array_key_last($kept)];
    }

    /**
     * @param Report                 $report  the one of the period shown, which tells it all when nothing is kept longer
     * @param non-empty-list<string> $metrics
     */
    public function read(ReaderInterface $reader, Period $period, int $now, Family $family, Report $report, array $metrics): Report
    {
        return $period->value >= $this->longest->value ? $report : $reader->read(new ReportQuery($this->longest, $now, $family, metrics: $metrics));
    }
}
