<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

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

    public function screenLabel(): string
    {
        return 'Background';
    }

    public function metrics(): array
    {
        return [Metric::MESSAGE_FAILED];
    }

    public function headline(array $totals): string
    {
        $count = $totals[Metric::MESSAGE_FAILED]->count ?? 0;

        return $count === 1 ? '1 message failed' : Format::number($count) . ' messages failed';
    }
}
