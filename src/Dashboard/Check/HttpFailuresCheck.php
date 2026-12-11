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
        return 'http';
    }

    public function headline(int $count): string
    {
        return Format::count($count, 'call without an answer', 'calls without an answer');
    }

    public function metrics(): array
    {
        return [Metric::HTTP_FAILED];
    }
}
