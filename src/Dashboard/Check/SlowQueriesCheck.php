<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class SlowQueriesCheck implements CheckInterface
{
    public function id(): string
    {
        return 'queries.slow';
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
        return [Metric::QUERY_SLOW];
    }

    public function headline(array $totals): string
    {
        $count = $totals[Metric::QUERY_SLOW]->count ?? 0;

        return $count === 1 ? '1 slow query' : Format::number($count) . ' slow queries';
    }
}
