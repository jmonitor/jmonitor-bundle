<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class HttpErrorsCheck implements CheckInterface
{
    private const CLIENT_ERRORS = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const SERVER_ERRORS = Metric::HTTP_STATUS_PREFIX . '5xx';

    public function id(): string
    {
        return 'http.errors';
    }

    public function severity(): Severity
    {
        return Severity::Warning;
    }

    public function screen(): string
    {
        return 'http';
    }

    public function headline(int $count): string
    {
        return Format::count($count, 'error response');
    }

    public function metrics(): array
    {
        return [self::CLIENT_ERRORS, self::SERVER_ERRORS];
    }
}
