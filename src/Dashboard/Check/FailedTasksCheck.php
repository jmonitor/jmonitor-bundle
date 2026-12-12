<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Format;

final class FailedTasksCheck implements CheckInterface
{
    public function id(): string
    {
        return 'tasks.failed';
    }

    public function severity(): Severity
    {
        return Severity::Critical;
    }

    public function screen(): string
    {
        return 'background';
    }

    public function headline(int $count): string
    {
        return Format::count($count, 'failed task run');
    }

    public function metrics(): array
    {
        return [Metric::TASK_FAILED];
    }
}
