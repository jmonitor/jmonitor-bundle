<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Dashboard\Format;

final class LateTasksCheck implements CheckInterface
{
    private const TOLERANCE = 300;

    public function id(): string
    {
        return 'tasks.late';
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
        return Format::count($count, 'late task');
    }

    public function metrics(): array
    {
        return [];
    }

    /**
     * A run is only recorded once it ends: one that is under way looks missed for as long as it lasts.
     *
     * @param int $longest       the longest run of the task, in seconds
     * @param int $flushInterval how long a run that ended can wait before it is stored, in seconds
     */
    public static function isLate(int $due, int $now, int $longest, int $flushInterval): bool
    {
        return $now - $due > self::TOLERANCE + $longest + $flushInterval;
    }
}
