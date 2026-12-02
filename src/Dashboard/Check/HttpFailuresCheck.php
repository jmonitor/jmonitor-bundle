<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class HttpFailuresCheck implements CheckInterface
{
    public function id(): string
    {
        return 'http.failures';
    }

    public function severity(): Severity
    {
        return Severity::Critical;
    }

    public function screen(): string
    {
        return 'cache-http';
    }

    public function screenLabel(): string
    {
        return 'Cache & HTTP';
    }

    public function metrics(): array
    {
        return [Metric::HTTP_FAILED];
    }

    public function headline(array $totals): string
    {
        $count = $totals[Metric::HTTP_FAILED]->count ?? 0;

        return $count === 1 ? '1 call without an answer' : Format::number($count) . ' calls without an answer';
    }
}
