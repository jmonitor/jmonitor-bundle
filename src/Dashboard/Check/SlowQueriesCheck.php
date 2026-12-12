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

    public function headline(int $count): string
    {
        return Format::count($count, 'slow query', 'slow queries');
    }

    public function metrics(): array
    {
        return [Metric::QUERY_SLOW];
    }
}
