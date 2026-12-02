<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class FailedCommandsCheck implements CheckInterface
{
    public function id(): string
    {
        return 'commands.failed';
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
        return [Metric::COMMAND_FAILED];
    }

    public function headline(array $totals): string
    {
        $count = $totals[Metric::COMMAND_FAILED]->count ?? 0;

        return $count === 1 ? '1 command run failed' : Format::number($count) . ' command runs failed';
    }
}
