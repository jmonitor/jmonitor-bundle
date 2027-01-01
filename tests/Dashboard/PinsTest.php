<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\Pins;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PinsTest extends TestCase
{
    /** @param list<string> $expected */
    #[TestWith(['redis', ['redis']])]
    #[TestWith(['redis.php.background-tasks', ['redis', 'php', 'background-tasks']])]
    #[TestWith(['php.php.redis.php', ['php', 'redis']])]
    #[TestWith(['', []])]
    #[TestWith(['Redis.php8.-php.re dis.<b>.../stack.mysql', ['mysql']])]
    #[TestWith(['redis,php', []])]
    public function testTheCookieListsTheIdsOfTheTabsSeparatedByDots(string $cookie, array $expected): void
    {
        static::assertSame($expected, Pins::of(new Request(cookies: [Pins::COOKIE => $cookie])));
    }

    public function testWithoutACookieOrWithOneThatIsNotATextNothingIsPinned(): void
    {
        static::assertSame([], Pins::of(new Request()));
        static::assertSame([], Pins::of(new Request(cookies: [Pins::COOKIE => ['redis']])));
        static::assertSame('jmonitor_tabs', Pins::COOKIE);
    }
}
