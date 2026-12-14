<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Flush;

use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Flush\FlushFailures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class FlushFailuresTest extends TestCase
{
    private const FIRST = 'JMonitor could not flush its buffer: database down';

    private string $dir;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-failures-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->clock = new MockClock('@1000');
    }

    protected function tearDown(): void
    {
        chmod($this->dir, 0o700);
        (new Filesystem())->remove($this->dir);
    }

    public function testTheFirstFailureIsToldAtOnce(): void
    {
        static::assertSame(self::FIRST, $this->failures()->failed(new \RuntimeException('database down')));
    }

    public function testAFailureWithinTheReminderIsNotToldAgainEvenByAnotherProcess(): void
    {
        $this->failures()->failed(new \RuntimeException('database down'));
        $this->clock->sleep(FlushFailures::REMINDER_SECONDS - 1);

        static::assertNull($this->failures()->failed(new \RuntimeException('database down')));
    }

    public function testAFailureIsToldAgainOncePerReminderWithItsCountAndItsStart(): void
    {
        $this->failures()->failed(new \RuntimeException('database down'));
        $this->clock->sleep(10);
        $this->failures()->failed(new \RuntimeException('database down'));
        $this->clock->sleep(FlushFailures::REMINDER_SECONDS - 10);

        static::assertSame(
            'JMonitor still cannot flush its buffer, 3 flushes failed since 1970-01-01 00:16 UTC: database still down',
            $this->failures()->failed(new \RuntimeException('database still down')),
        );

        $this->clock->sleep(FlushFailures::REMINDER_SECONDS - 1);
        static::assertNull($this->failures()->failed(new \RuntimeException('database down')));

        $this->clock->sleep(1);
        static::assertStringStartsWith(
            'JMonitor still cannot flush its buffer, 5 flushes failed since 1970-01-01 00:16 UTC',
            (string) $this->failures()->failed(new \RuntimeException('database down')),
        );
    }

    public function testAnotherCauseIsToldAtOnce(): void
    {
        $this->failures()->failed(new \RuntimeException('database down'));

        static::assertSame(
            'JMonitor still cannot flush its buffer, 2 flushes failed since 1970-01-01 00:16 UTC: no table',
            $this->failures()->failed(new \LogicException('no table')),
        );
        static::assertNull($this->failures()->failed(new \LogicException('no table')));
    }

    public function testAClockSetBackTellsTheFailure(): void
    {
        $this->failures()->failed(new \RuntimeException('database down'));
        $this->clock->modify('-1 minute');

        static::assertNotNull($this->failures()->failed(new \RuntimeException('database down')));
    }

    public function testTheRecoveryIsToldOnceWithTheCountOfTheFailedFlushes(): void
    {
        $this->failures()->failed(new \RuntimeException('database down'));
        $this->failures()->failed(new \RuntimeException('database down'));
        $this->clock->sleep(60);

        static::assertSame(
            'JMonitor flushes its buffer again, after 2 failed flushes since 1970-01-01 00:16 UTC.',
            $this->failures()->recovered(),
        );
        static::assertNull($this->failures()->recovered());
        static::assertSame(self::FIRST, $this->failures()->failed(new \RuntimeException('database down')));
        static::assertSame(
            'JMonitor flushes its buffer again, after 1 failed flush since 1970-01-01 00:17 UTC.',
            $this->failures()->recovered(),
        );
    }

    public function testTheStartOfTheFailuresIsKnownUntilTheFlushWorksAgain(): void
    {
        static::assertNull($this->failures()->failingSince());

        $this->failures()->failed(new \RuntimeException('database down'));
        $this->clock->sleep(60);
        $this->failures()->failed(new \RuntimeException('database down'));

        static::assertSame(1000, $this->failures()->failingSince());

        $this->failures()->recovered();

        static::assertNull($this->failures()->failingSince());
    }

    public function testAFlushThatNeverFailedHasNothingToTellAndWritesNothing(): void
    {
        static::assertNull($this->failures()->recovered());
        static::assertSame([], glob($this->dir . '/*/*') ?: []);
    }

    public function testAMarkerThatCannotBeReadStartsAgain(): void
    {
        $failures = $this->failures();
        $failures->failed(new \RuntimeException('database down'));
        file_put_contents($this->marker(), '{"since":"yesterday"');

        static::assertSame(self::FIRST, $failures->failed(new \RuntimeException('database down')));
        static::assertNull($failures->failed(new \RuntimeException('database down')));
    }

    public function testWithoutAUsableDirectoryAFailureIsToldOncePerProcess(): void
    {
        if (posix_geteuid() === 0) {
            static::markTestSkipped('Root writes to any directory.');
        }
        chmod($this->dir, 0o500);
        $failures = $this->failures();

        static::assertSame(self::FIRST, $failures->failed(new \RuntimeException('database down')));
        static::assertNull($failures->failed(new \RuntimeException('database down')));
        static::assertNull($failures->recovered());
        static::assertSame(self::FIRST, $this->failures()->failed(new \RuntimeException('database down')));
    }

    public function testAMarkerHeldByAnotherProcessIsNeitherWaitedForNorTold(): void
    {
        $failures = $this->failures();
        $failures->failed(new \RuntimeException('database down'));
        $held = fopen($this->marker(), 'c+');
        static::assertNotFalse($held);
        static::assertTrue(flock($held, \LOCK_EX));

        static::assertNull($failures->failed(new \LogicException('no table')));
        static::assertNull($failures->recovered());

        flock($held, \LOCK_UN);
        fclose($held);
        static::assertSame(
            'JMonitor flushes its buffer again, after 1 failed flush since 1970-01-01 00:16 UTC.',
            $failures->recovered(),
        );
    }

    public function testAClockThatFailsNeverThrows(): void
    {
        $clock = new class implements \Psr\Clock\ClockInterface {
            public function now(): \DateTimeImmutable
            {
                throw new \RuntimeException('clock stopped');
            }
        };
        $failures = new FlushFailures(new BufferDirectory($this->dir, 'app'), $clock);

        static::assertSame(self::FIRST, $failures->failed(new \RuntimeException('database down')));
        static::assertNull($failures->failed(new \RuntimeException('database down')));
    }

    private function failures(): FlushFailures
    {
        return new FlushFailures(new BufferDirectory($this->dir, 'app'), $this->clock);
    }

    private function marker(): string
    {
        return $this->dir . '/jmonitor-app-u' . posix_geteuid() . '/flush-failures';
    }
}
