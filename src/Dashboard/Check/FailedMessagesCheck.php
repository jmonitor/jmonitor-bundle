<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;

final class FailedMessagesCheck implements CheckInterface
{
    public function id(): string
    {
        return 'messages.failed';
    }

    public function severity(): Severity
    {
        return Severity::Critical;
    }

    public function screen(): string
    {
        return 'background';
    }

    public function metrics(): array
    {
        return [Metric::MESSAGE_FAILED];
    }
}
