<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\NavBadge;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RaisedChecksTest extends TestCase
{
    private const NOW = 1800000000;
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';

    /**
     * @return iterable<string, array{list<string>, string, Period, list<array{string, int, string}>|null}>
     */
    public static function badges(): iterable
    {
        yield '1 warning' => [[Metric::REQUEST_SLOW], 'requests', Period::OneHour, [['warn', 1, '1 warning in the last hour']]];
        yield '2 warnings' => [[Metric::QUERY_SLOW, Metric::NPLUS1_CALLS], 'queries', Period::SixHours, [['warn', 2, '2 warnings in the last 6 hours']]];
        yield '1 critical' => [[self::SERVER_ERRORS], 'requests', Period::OneHour, [['bad', 1, '1 critical in the last hour']]];
        yield '1 critical and 1 warning' => [[self::SERVER_ERRORS, Metric::REQUEST_SLOW], 'requests', Period::SevenDays, [['bad', 1, '1 critical in the last 7 days'], ['warn', 1, '1 warning in the last 7 days']]];
        yield 'none' => [[], 'requests', Period::OneHour, null];
        yield 'none on its screen' => [[Metric::REQUEST_SLOW, self::SERVER_ERRORS], 'queries', Period::OneHour, null];
        yield 'a screen without check' => [[Metric::REQUEST_SLOW, Metric::QUERY_SLOW], 'exceptions', Period::OneHour, null];
    }

    /**
     * @param list<string>                            $metrics
     * @param list<array{string, int, string}>|null $pills
     */
    #[DataProvider('badges')]
    public function testTheBadgeCountsTheCriticalAndWarningChecksOfItsScreenApart(array $metrics, string $screen, Period $period, ?array $pills): void
    {
        $raised = self::checks()->raised(new FixedReader(totals: array_fill_keys($metrics, new MetricValue(1, 0.0, 0.0))), $period, self::NOW);

        static::assertSame($pills, self::pills($raised->badge($screen)));
    }

    public function testEachPillSaysItsWordAndItsMomentApartFromItsCount(): void
    {
        $badge = NavBadge::of(2, 5, 'in the last 6 hours');

        static::assertNotNull($badge);
        static::assertSame([
            ['tone' => 'bad', 'count' => 2, 'words' => 'critical in the last 6 hours', 'mention' => '2 critical in the last 6 hours'],
            ['tone' => 'warn', 'count' => 5, 'words' => 'warnings in the last 6 hours', 'mention' => '5 warnings in the last 6 hours'],
        ], $badge->pills());
        static::assertSame([['tone' => 'warn', 'count' => 1, 'words' => 'warning in the last hour', 'mention' => '1 warning in the last hour']], NavBadge::of(0, 1, 'in the last hour')?->pills());
        static::assertNull(NavBadge::of(0, 0, 'in the last hour'));
    }

    public function testTheBadgeOfRequestsDoesNotCountTheChecksOfQueries(): void
    {
        $raised = self::checks()->raised(new FixedReader(totals: array_fill_keys([self::SERVER_ERRORS, Metric::NPLUS1_CALLS], new MetricValue(4, 0.0, 0.0))), Period::OneHour, self::NOW);

        static::assertEquals(NavBadge::of(1, 0, 'in the last hour'), $raised->badge('requests'));
        static::assertEquals(NavBadge::of(0, 1, 'in the last hour'), $raised->badge('queries'));
    }

    public function testTheBadgesOfCacheAndHttpCountTheirOwnChecks(): void
    {
        $checks = new ApplicationChecks([
            new ServerErrorsCheck(),
            new HttpFailuresCheck(),
            new HttpErrorsCheck(),
            new CacheHitRateCheck(),
            new FailedMessagesCheck(),
        ]);
        $totals = array_fill_keys([self::SERVER_ERRORS, Metric::HTTP_FAILED, Metric::HTTP_STATUS_PREFIX . '4xx', Metric::CACHE_HIT, Metric::CACHE_MISS, Metric::MESSAGE_FAILED], new MetricValue(1, 0.0, 0.0));
        $keys = [Metric::CACHE_MISS => [md5('cache.app') => new MetricValue(20, 0.0, 0.0)]];

        $raised = $checks->raised(new FixedReader(totals: $totals, keyTotals: $keys), Period::OneHour, self::NOW);

        static::assertEquals(NavBadge::of(0, 1, 'in the last hour'), $raised->badge('cache'));
        static::assertEquals(NavBadge::of(1, 1, 'in the last hour'), $raised->badge('http'));
        static::assertEquals(NavBadge::of(1, 0, 'in the last hour'), $raised->badge('requests'));
        static::assertEquals(NavBadge::of(1, 0, 'in the last hour'), $raised->badge('background'));
    }

    public function testTheBadgeOfCacheLeavesOutAPoolThatIsNotLow(): void
    {
        $checks = new ApplicationChecks([new HttpErrorsCheck(), new CacheHitRateCheck()]);
        $totals = array_fill_keys([Metric::HTTP_STATUS_PREFIX . '5xx', Metric::CACHE_MISS], new MetricValue(19, 0.0, 0.0));
        $keys = [Metric::CACHE_MISS => [md5('cache.app') => new MetricValue(19, 0.0, 0.0)]];

        $raised = $checks->raised(new FixedReader(totals: $totals, keyTotals: $keys), Period::SixHours, self::NOW);

        static::assertNull($raised->badge('cache'));
        static::assertEquals(NavBadge::of(0, 1, 'in the last 6 hours'), $raised->badge('http'));
    }

    public function testTheBadgeOfSeveralScreensAddsTheirChecks(): void
    {
        $raised = self::checks()->raised(new FixedReader(totals: array_fill_keys([self::SERVER_ERRORS, Metric::QUERY_SLOW, Metric::NPLUS1_CALLS], new MetricValue(1, 0.0, 0.0))), Period::OneHour, self::NOW);

        static::assertEquals(NavBadge::of(1, 2, 'in the last hour'), $raised->badge('requests', 'queries'));
        static::assertEquals(NavBadge::of(0, 2, 'in the last hour'), $raised->badge('queries', 'exceptions'));
        static::assertEquals(NavBadge::of(1, 0, 'in the last hour'), $raised->badge('requests', 'requests'));
        static::assertNull($raised->badge('exceptions', 'users'));
        static::assertNull($raised->badge());
    }

    public function testTheBadgeOfASpaceIsTheSumOfItsTabs(): void
    {
        $checks = new ApplicationChecks([
            new ServerErrorsCheck(),
            new SlowRequestsCheck(),
            new SlowQueriesCheck(),
            new RepeatedQueriesCheck(),
            new HttpFailuresCheck(),
            new HttpErrorsCheck(),
            new FailedMessagesCheck(),
        ]);
        $totals = array_fill_keys([self::SERVER_ERRORS, Metric::REQUEST_SLOW, Metric::QUERY_SLOW, Metric::NPLUS1_CALLS, Metric::HTTP_FAILED, Metric::HTTP_STATUS_PREFIX . '4xx', Metric::MESSAGE_FAILED], new MetricValue(1, 0.0, 0.0));
        $raised = $checks->raised(new FixedReader(totals: $totals), Period::OneHour, self::NOW);
        $tabs = ['requests', 'queries', 'cache', 'http', 'exceptions', 'users', 'background'];
        $sum = static fn(string $count): int => array_sum(array_map(static fn(string $tab): int => $raised->badge($tab)?->{$count} ?? 0, $tabs));

        $space = $raised->badge(...$tabs);

        static::assertNotNull($space);
        static::assertSame([3, 4], [$space->critical, $space->warning]);
        static::assertSame([$sum('critical'), $sum('warning')], [$space->critical, $space->warning]);
        static::assertEquals(NavBadge::of(1, 0, 'in the last hour'), $raised->badge('background'));
    }

    public function testTheTotalsOfARaisedCheckAreThoseOfItsMetrics(): void
    {
        $totals = [self::SERVER_ERRORS => new MetricValue(3, 0.0, 0.0), Metric::REQUEST_SLOW => new MetricValue(0, 0.0, 0.0)];
        $raised = self::checks()->raised(new FixedReader(totals: $totals), Period::OneHour, self::NOW);

        static::assertEquals([self::SERVER_ERRORS => new MetricValue(3, 0.0, 0.0)], $raised->totals('requests.server_errors'));
        static::assertSame([], $raised->totals('requests.slow'));
        static::assertSame([], $raised->totals('unknown'));
    }

    public function testItGivesTheTotalOfAnyTypeRead(): void
    {
        $totals = [
            self::SERVER_ERRORS => new MetricValue(3, 0.0, 0.0),
            Metric::HTTP_DURATION => new MetricValue(12, 480.0, 90.0),
        ];
        $raised = self::checks()->raised(new FixedReader(totals: $totals), Period::OneHour, self::NOW, [Metric::HTTP_DURATION, Metric::QUERY_DURATION]);

        static::assertEquals(new MetricValue(3, 0.0, 0.0), $raised->total(self::SERVER_ERRORS));
        static::assertEquals(new MetricValue(12, 480.0, 90.0), $raised->total(Metric::HTTP_DURATION));
        static::assertNull($raised->total(Metric::QUERY_DURATION));
        static::assertNull($raised->total(Metric::REQUEST_SLOW));
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck(), new SlowQueriesCheck(), new RepeatedQueriesCheck()]);
    }

    /** @return list<array{string, int, string}>|null */
    private static function pills(?NavBadge $badge): ?array
    {
        return $badge === null ? null : array_map(static fn(array $pill): array => [$pill['tone'], $pill['count'], $pill['mention']], $badge->pills());
    }
}
