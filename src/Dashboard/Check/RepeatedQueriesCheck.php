<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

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

    public function headline(int $count): string
    {
        return Format::count($count, 'repeated query (N+1)', 'repeated queries (N+1)');
    }

    public function metrics(): array
    {
        return [Metric::NPLUS1_CALLS];
    }

    public static function query(Period $period, int $now): ReportQuery
    {
        return new ReportQuery($period, $now, Family::NPlusOne, Metric::NPLUS1_DURATION, 'sum', true, 50);
    }

    /** @return array<string, string> query id => SQL text, for the repeated queries of a report read by query() whose text is stored */
    public static function texts(ReaderInterface $reader, Report $report): array
    {
        $ids = [];

        foreach ($report->rows as $row) {
            $key = EntryPointKey::parse($row->key);

            if ($key !== null) {
                $ids[] = $key->subject;
            }
        }

        return $ids === [] ? [] : $reader->labels(array_values(array_unique($ids)));
    }

    /** the repeated queries of a report read by query(), those beyond its lines included and the (other) line as one */
    public static function count(Report $report): int
    {
        return \count($report->rows) + max(0, $report->keyCount - \count($report->rows)) + ($report->other !== null ? 1 : 0);
    }
}
