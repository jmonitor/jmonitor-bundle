<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\Alerts;
use PHPUnit\Framework\TestCase;

final class AlertsTest extends TestCase
{
    public function testWithoutAlertThereIsNothingToCount(): void
    {
        static::assertNull(Alerts::of([]));
    }

    public function testTheCriticalOnesComeFirstThenTheOrderOfThePage(): void
    {
        $alerts = Alerts::of([
            self::alert('php.opcache_memory', 'warn'),
            self::alert('requests.server_errors', 'bad'),
            self::alert('requests.slow', 'warn'),
            self::alert('symfony.advisories', 'bad'),
        ]);

        static::assertNotNull($alerts);
        static::assertSame(
            ['requests.server_errors', 'symfony.advisories', 'php.opcache_memory', 'requests.slow'],
            array_map(static fn(Alert $alert): string => $alert->id, $alerts->alerts),
        );
    }

    public function testEachPillCountsOneToneWithItsWordNeverTheirSum(): void
    {
        $alerts = Alerts::of([self::alert('a', 'bad'), self::alert('b', 'warn'), self::alert('c', 'warn')]);

        static::assertNotNull($alerts);
        static::assertSame([
            ['tone' => 'bad', 'count' => 1, 'words' => 'critical', 'mention' => '1 critical'],
            ['tone' => 'warn', 'count' => 2, 'words' => 'warnings', 'mention' => '2 warnings'],
        ], $alerts->pills());
        static::assertSame('1 critical · 2 warnings', $alerts->mention());
    }

    public function testAToneWithoutAlertHasNoPill(): void
    {
        $alerts = Alerts::of([self::alert('a', 'warn')]);

        static::assertNotNull($alerts);
        static::assertSame([['tone' => 'warn', 'count' => 1, 'words' => 'warning', 'mention' => '1 warning']], $alerts->pills());
        static::assertSame('1 warning', $alerts->mention());
    }

    /** @param 'bad'|'warn' $tone */
    private static function alert(string $id, string $tone): Alert
    {
        return new Alert($id, $tone, $id, 'Source', 'requests');
    }
}
