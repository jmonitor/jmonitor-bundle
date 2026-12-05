<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;

final class ServerErrorsCheck implements CheckInterface
{
    private const METRIC = Metric::REQUEST_STATUS_PREFIX . '5xx';

    public function id(): string
    {
        return 'requests.server_errors';
    }

    public function severity(): Severity
    {
        return Severity::Critical;
    }

    public function screen(): string
    {
        return 'requests';
    }

    public function metrics(): array
    {
        return [self::METRIC];
    }
}
