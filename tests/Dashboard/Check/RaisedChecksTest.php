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
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RaisedChecksTest extends TestCase
{
    private const NOW = 1800000000;
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function raisedByTheirTotals(): iterable
    {
        yield 'a slow request' => [[Metric::REQUEST_SLOW], ['requests.slow']];
        yield 'a slow and a repeated query' => [[Metric::QUERY_SLOW, Metric::NPLUS1_CALLS], ['queries.slow', 'queries.repeated']];
        yield 'a server error and a slow request' => [[self::SERVER_ERRORS, Metric::REQUEST_SLOW], ['requests.server_errors', 'requests.slow']];
        yield 'none' => [[], []];
    }

    /**
     * @param list<string> $metrics
     * @param list<string> $ids
     */
    #[DataProvider('raisedByTheirTotals')]
    public function testACheckIsRaisedByOneEntryOfOneOfItsMetrics(array $metrics, array $ids): void
    {
        $raised = self::checks()->raised(new FixedReader(totals: array_fill_keys($metrics, new MetricValue(1, 0.0, 0.0))), Period::OneHour, self::NOW);

        static::assertSame($ids, self::raisedIds($raised, ['requests.server_errors', 'requests.slow', 'queries.slow', 'queries.repeated']));
        static::assertSame($ids !== [], $raised->any());
    }

    public function testTheChecksOfCacheHttpAndBackgroundAreRaisedByTheirOwnMetrics(): void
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

        static::assertSame(
            ['requests.server_errors', 'http.failures', 'http.errors', 'cache.low_hit_rate', 'messages.failed'],
            self::raisedIds($raised, ['requests.server_errors', 'http.failures', 'http.errors', 'cache.low_hit_rate', 'messages.failed']),
        );
    }

    public function testThePoolsOfTheCacheThatAreNotLowRaiseNothing(): void
    {
        $checks = new ApplicationChecks([new HttpErrorsCheck(), new CacheHitRateCheck()]);
        $totals = array_fill_keys([Metric::HTTP_STATUS_PREFIX . '5xx', Metric::CACHE_MISS], new MetricValue(19, 0.0, 0.0));
        $keys = [Metric::CACHE_MISS => [md5('cache.app') => new MetricValue(19, 0.0, 0.0)]];

        $raised = $checks->raised(new FixedReader(totals: $totals, keyTotals: $keys), Period::SixHours, self::NOW);

        static::assertSame(['http.errors'], self::raisedIds($raised, ['http.errors', 'cache.low_hit_rate']));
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

    /**
     * @param list<string> $ids
     *
     * @return list<string> those raised
     */
    private static function raisedIds(RaisedChecks $raised, array $ids): array
    {
        return array_values(array_filter($ids, $raised->has(...)));
    }
}
