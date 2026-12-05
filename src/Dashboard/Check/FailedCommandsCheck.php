<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;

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

    public function metrics(): array
    {
        return [Metric::COMMAND_FAILED];
    }
}
