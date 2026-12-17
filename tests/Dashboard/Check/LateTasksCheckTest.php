<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use PHPUnit\Framework\TestCase;

final class LateTasksCheckTest extends TestCase
{
    private const NOW = 1800000000;

    public function testTheCheckDeclaresItself(): void
    {
        $check = new LateTasksCheck();

        static::assertSame('tasks.late', $check->id());
        static::assertSame(Severity::Critical, $check->severity());
        static::assertSame('background', $check->screen());
        static::assertSame([], $check->metrics());
    }

    public function testATaskIsLatePastFiveMinutesItsLongestRunAndTheFlush(): void
    {
        static::assertFalse(LateTasksCheck::isLate(self::NOW + 60, self::NOW, 0, 0));
        static::assertFalse(LateTasksCheck::isLate(self::NOW - 300, self::NOW, 0, 0));
        static::assertTrue(LateTasksCheck::isLate(self::NOW - 301, self::NOW, 0, 0));
        static::assertFalse(LateTasksCheck::isLate(self::NOW - 2710, self::NOW, 2400, 10));
        static::assertTrue(LateTasksCheck::isLate(self::NOW - 2711, self::NOW, 2400, 10));
    }
}
