<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\TaskKey;

final class DeclaredTask
{
    /** @param ?int $due the latest instant the run that follows the last one should have started, null when it cannot be told */
    public function __construct(
        public readonly string $schedule,
        public readonly string $id,
        public readonly string $label,
        public readonly string $trigger,
        public readonly ?int $nextRun,
        public readonly ?int $due = null,
    ) {}

    public function identity(): string
    {
        return (new TaskKey($this->schedule, $this->id, $this->label, $this->trigger))->identity();
    }
}
