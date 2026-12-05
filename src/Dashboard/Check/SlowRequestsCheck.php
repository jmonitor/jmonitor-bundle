<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;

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

    public function metrics(): array
    {
        return [Metric::REQUEST_SLOW];
    }
}
