<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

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

    public function screenLabel(): string
    {
        return 'Requests';
    }

    public function metrics(): array
    {
        return [self::METRIC];
    }

    public function headline(array $totals): string
    {
        $count = $totals[self::METRIC]->count ?? 0;

        return $count === 1 ? '1 server error' : Format::number($count) . ' server errors';
    }
}
