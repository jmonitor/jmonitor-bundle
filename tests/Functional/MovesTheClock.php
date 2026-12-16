<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestClock;
use PHPUnit\Framework\Attributes\After;

trait MovesTheClock
{
    #[After]
    protected function putTheClockBack(): void
    {
        TestClock::reset();
    }

    /**
     * @param callable(): bool $done
     */
    private static function advanceUntil(callable $done, string $failure): void
    {
        for ($second = 0; $second <= 10; ++$second) {
            if ($done()) {
                return;
            }
            TestClock::advance(1);
        }

        static::fail($failure);
    }
}
