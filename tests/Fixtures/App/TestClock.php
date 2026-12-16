<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Fixtures\App;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * The time of the machine, which a test can move forward instead of waiting.
 */
final class TestClock implements ClockInterface
{
    private static int $ahead = 0;

    private NativeClock $clock;

    public function __construct()
    {
        $this->clock = new NativeClock();
    }

    public static function advance(int $seconds): void
    {
        self::$ahead += $seconds;
    }

    public static function reset(): void
    {
        self::$ahead = 0;
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('+%d seconds', self::$ahead));
    }

    public function sleep(float|int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        $clone = clone $this;
        $clone->clock = $this->clock->withTimeZone($timezone);

        return $clone;
    }
}
