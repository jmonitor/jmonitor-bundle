<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class SlowRequestsCheck implements CheckInterface
{
    public function id(): string
    {
        return 'requests.slow';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function screen(): string
    {
        return 'requests';
    }

    public function screenLabel(): string
    {
        return 'Requests';
    }

    public function metrics(): array
    {
        return [Metric::REQUEST_SLOW];
    }

    public function headline(array $totals): string
    {
        $count = $totals[Metric::REQUEST_SLOW]->count ?? 0;

        return $count === 1 ? '1 slow request' : Format::number($count) . ' slow requests';
    }
}
