<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;

final class RepeatedQueriesCheck implements CheckInterface
{
    public function id(): string
    {
        return 'queries.repeated';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function screen(): string
    {
        return 'queries';
    }

    public function screenLabel(): string
    {
        return 'Queries';
    }

    public function metrics(): array
    {
        return [Metric::NPLUS1_CALLS];
    }

    public function headline(array $totals): string
    {
        return 'Repeated queries (N+1)';
    }

    public static function query(Period $period, int $now): ReportQuery
    {
        return new ReportQuery($period, $now, Family::NPlusOne, Metric::NPLUS1_DURATION, 'sum', true, 100);
    }

    /** the repeated queries of a report read by query(), those beyond its lines included and the (other) line as one */
    public static function count(Report $report): int
    {
        return \count($report->rows) + max(0, $report->keyCount - \count($report->rows)) + ($report->other !== null ? 1 : 0);
    }
}
