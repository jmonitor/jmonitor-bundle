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

    public function headline(int $count): string
    {
        return Format::count($count, 'slow request');
    }

    public function metrics(): array
    {
        return [Metric::REQUEST_SLOW];
    }

    /** @param array<string, int> $routes route name or pattern => its own threshold, in ms */
    public static function limit(int $thresholdMs, array $routes): string
    {
        return Format::duration($thresholdMs) . ' or more' . ($routes === [] ? '.' : ', or the threshold of their route.');
    }
}
