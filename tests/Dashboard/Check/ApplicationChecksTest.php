<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\KeyedCheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Storage\Dbal\AggregatesTable;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApplicationChecksTest extends TestCase
{
    private const NOW = 1800000000;
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';

    /** @var array<string, string> metric type => the check it raises */
    private const RAISED_BY = [
        self::SERVER_ERRORS => 'requests.server_errors',
        Metric::REQUEST_SLOW => 'requests.slow',
        Metric::QUERY_SLOW => 'queries.slow',
        Metric::NPLUS1_CALLS => 'queries.repeated',
    ];

    public function testRaisedReadsTheTotalsOnce(): void
    {
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);

        $raised = self::checks()->raised($reader, Period::SixHours, self::NOW);

        static::assertSame([[Period::SixHours, self::NOW, array_keys(self::RAISED_BY)]], $reader->totalRequests);
        static::assertSame([], $reader->queries);
        static::assertTrue($raised->has('requests.server_errors'));
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function headlines(): iterable
    {
        yield 'requests.server_errors' => ['requests.server_errors', 'bad', 'Critical', '1 server error', '1,204 server errors'];
        yield 'requests.slow' => ['requests.slow', 'warn', 'Warning', '1 slow request', '1,204 slow requests'];
        yield 'queries.slow' => ['queries.slow', 'warn', 'Warning', '1 slow query', '1,204 slow queries'];
        yield 'queries.repeated' => ['queries.repeated', 'warn', 'Warning', '1 repeated query (N+1)', '1,204 repeated queries (N+1)'];
        yield 'http.failures' => ['http.failures', 'bad', 'Critical', '1 call without an answer', '1,204 calls without an answer'];
        yield 'http.errors' => ['http.errors', 'warn', 'Warning', '1 error response', '1,204 error responses'];
        yield 'cache.low_hit_rate' => ['cache.low_hit_rate', 'warn', 'Warning', '1 pool under 50 %', '1,204 pools under 50 %'];
        yield 'messages.failed' => ['messages.failed', 'bad', 'Critical', '1 failed message', '1,204 failed messages'];
        yield 'tasks.failed' => ['tasks.failed', 'bad', 'Critical', '1 failed task run', '1,204 failed task runs'];
        yield 'tasks.late' => ['tasks.late', 'bad', 'Critical', '1 late task', '1,204 late tasks'];
        yield 'commands.failed' => ['commands.failed', 'bad', 'Critical', '1 failed command run', '1,204 failed command runs'];
    }

    #[DataProvider('headlines')]
    public function testEveryCheckTellsWhatItFoundInOneLine(string $id, string $tone, string $severity, string $one, string $many): void
    {
        $checks = self::allChecks();

        static::assertEquals(new CheckLine($id, $tone, $severity, $one), $checks->line($id, 1));
        static::assertEquals(new CheckLine($id, $tone, $severity, $many), $checks->line($id, 1204));
        static::assertNull($checks->line($id, 0));
    }

    public function testAnUnknownCheckHasNoLine(): void
    {
        static::assertNull(self::allChecks()->line('requests.unknown', 3));
    }

    public function testRaisedStillReadsTheTotalsOnce(): void
    {
        $reader = new FixedReader();
        $checks = self::allChecks();

        $checks->raised($reader, Period::OneDay, self::NOW);

        static::assertSame([[Period::OneDay, self::NOW, [
            self::SERVER_ERRORS,
            Metric::REQUEST_SLOW,
            Metric::QUERY_SLOW,
            Metric::NPLUS1_CALLS,
            Metric::HTTP_FAILED,
            Metric::HTTP_STATUS_PREFIX . '4xx',
            Metric::HTTP_STATUS_PREFIX . '5xx',
            Metric::CACHE_HIT,
            Metric::CACHE_MISS,
            Metric::MESSAGE_FAILED,
            Metric::TASK_FAILED,
            Metric::COMMAND_FAILED,
        ]]], $reader->totalRequests);
        static::assertSame([[Metric::CACHE_HIT, Metric::CACHE_MISS]], $reader->keyedRequests);
        static::assertSame([], $reader->queries);
    }

    public function testAKeyedCheckIsRaisedByItsKeysNotByItsTotal(): void
    {
        $checks = new ApplicationChecks([new ServerErrorsCheck(), new CacheHitRateCheck()]);
        $low = [Metric::CACHE_HIT => new MetricValue(1, 0.0, 0.0), Metric::CACHE_MISS => new MetricValue(40, 0.0, 0.0)];
        $high = [Metric::CACHE_HIT => new MetricValue(500, 0.0, 0.0), Metric::CACHE_MISS => new MetricValue(11, 0.0, 0.0)];
        $lowPool = [
            Metric::CACHE_HIT => [md5('cache.users') => new MetricValue(9, 0.0, 0.0), md5('cache.app') => new MetricValue(491, 0.0, 0.0)],
            Metric::CACHE_MISS => [md5('cache.users') => new MetricValue(11, 0.0, 0.0)],
        ];

        static::assertFalse($checks->raised(new FixedReader(totals: $low), Period::OneHour, self::NOW)->has('cache.low_hit_rate'));
        static::assertTrue($checks->raised(new FixedReader(totals: $high, keyTotals: $lowPool), Period::OneHour, self::NOW)->has('cache.low_hit_rate'));

        $raised = $checks->raised(new FixedReader(totals: $high + [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)], keyTotals: $lowPool), Period::OneHour, self::NOW);

        static::assertEquals($high, $raised->totals('cache.low_hit_rate'));
        static::assertTrue($raised->has('requests.server_errors'));
    }

    public function testAKeyedCheckOnlyReceivesTheKeysOfItsMetrics(): void
    {
        $spy = new class implements KeyedCheckInterface {
            /** @var list<array<string, array<string, MetricValue>>> */
            public array $received = [];

            public function id(): string
            {
                return 'spy';
            }

            public function severity(): Severity
            {
                return Severity::Warning;
            }

            public function screen(): string
            {
                return 'cache';
            }

            public function headline(int $count): string
            {
                return $count . ' spied';
            }

            public function metrics(): array
            {
                return [Metric::CACHE_MISS];
            }

            public function raisedBy(array $keys): bool
            {
                $this->received[] = $keys;

                return false;
            }
        };
        $keys = [
            Metric::CACHE_HIT => [md5('cache.app') => new MetricValue(3, 0.0, 0.0)],
            Metric::CACHE_MISS => [md5('cache.app') => new MetricValue(30, 0.0, 0.0)],
        ];
        $reader = new FixedReader(totals: [Metric::CACHE_MISS => new MetricValue(30, 0.0, 0.0)], keyTotals: $keys);

        $raised = (new ApplicationChecks([new CacheHitRateCheck(), $spy]))->raised($reader, Period::OneHour, self::NOW);

        static::assertSame([[Metric::CACHE_MISS => $keys[Metric::CACHE_MISS]]], $spy->received);
        static::assertFalse($raised->has('spy'));
        static::assertTrue($raised->has('cache.low_hit_rate'));
    }

    public function testTheTotalsOfAMetricSharedByTwoChecksAreAskedOnce(): void
    {
        $reader = new FixedReader();

        (new ApplicationChecks([new SlowRequestsCheck(), new ServerErrorsCheck(), new SlowRequestsCheck()]))->raised($reader, Period::OneHour, self::NOW);

        static::assertSame([[Period::OneHour, self::NOW, [Metric::REQUEST_SLOW, self::SERVER_ERRORS]]], $reader->totalRequests);
    }

    public function testWithoutChecksNothingIsRead(): void
    {
        $reader = new FixedReader();

        $raised = (new ApplicationChecks([]))->raised($reader, Period::OneHour, self::NOW);

        static::assertSame([], $reader->totalRequests);
        static::assertFalse($raised->any());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function metrics(): iterable
    {
        foreach (self::RAISED_BY as $metric => $id) {
            yield $id => [$metric, $id];
        }
    }

    #[DataProvider('metrics')]
    public function testACheckIsRaisedFromOneEntry(string $metric, string $id): void
    {
        $raised = self::checks()->raised(new FixedReader(totals: [$metric => new MetricValue(1, 0.0, 0.0)]), Period::OneHour, self::NOW);

        foreach (self::RAISED_BY as $other) {
            static::assertSame($other === $id, $raised->has($other), $other);
        }
    }

    #[DataProvider('metrics')]
    public function testACheckIsNotRaisedAtZero(string $metric, string $id): void
    {
        $raised = self::checks()->raised(new FixedReader(totals: [$metric => new MetricValue(0, 12.0, 12.0)]), Period::OneHour, self::NOW);

        static::assertFalse($raised->has($id));
    }

    public function testASeverityHasItsWord(): void
    {
        static::assertSame('Critical', Severity::Critical->label());
        static::assertSame('Warning', Severity::Warning->label());
    }

    public function testRaisedReadsTheExtraTypesInTheSameStatement(): void
    {
        $reader = new FixedReader(totals: [
            self::SERVER_ERRORS => new MetricValue(2, 0.0, 0.0),
            Metric::MESSAGE_DURATION => new MetricValue(7, 70.0, 20.0),
            Metric::QUERY_DURATION => new MetricValue(40, 120.0, 9.0),
        ]);

        $raised = self::checks()->raised($reader, Period::SixHours, self::NOW, [Metric::MESSAGE_DURATION, Metric::QUERY_DURATION, Metric::REQUEST_SLOW]);

        static::assertSame([[Period::SixHours, self::NOW, [...array_keys(self::RAISED_BY), Metric::MESSAGE_DURATION, Metric::QUERY_DURATION]]], $reader->totalRequests);
        static::assertSame([[]], $reader->keyedRequests);
        static::assertSame([], $reader->queries);
        static::assertEquals(new MetricValue(7, 70.0, 20.0), $raised->total(Metric::MESSAGE_DURATION));
        static::assertEquals(new MetricValue(40, 120.0, 9.0), $raised->total(Metric::QUERY_DURATION));
        static::assertEquals(new MetricValue(2, 0.0, 0.0), $raised->total(self::SERVER_ERRORS));
        static::assertTrue($raised->has('requests.server_errors'));
        static::assertFalse($raised->has('requests.slow'));
    }

    public function testAnExtraTypeRaisesNothing(): void
    {
        $reader = new FixedReader(totals: [Metric::EXCEPTION_COUNT => new MetricValue(3, 0.0, 0.0)]);

        $raised = self::allChecks()->raised($reader, Period::OneHour, self::NOW, [Metric::EXCEPTION_COUNT]);

        static::assertCount(1, $reader->totalRequests);
        static::assertFalse($raised->any());
        static::assertEquals(new MetricValue(3, 0.0, 0.0), $raised->total(Metric::EXCEPTION_COUNT));
    }

    public function testWithoutChecksTheExtraTypesAreStillRead(): void
    {
        $reader = new FixedReader(totals: [Metric::USER_DURATION => new MetricValue(4, 40.0, 10.0)]);

        $raised = (new ApplicationChecks([]))->raised($reader, Period::OneHour, self::NOW, [Metric::USER_DURATION]);

        static::assertSame([[Period::OneHour, self::NOW, [Metric::USER_DURATION]]], $reader->totalRequests);
        static::assertEquals(new MetricValue(4, 40.0, 10.0), $raised->total(Metric::USER_DURATION));
    }

    public function testTheToneOfAScreenIsThatOfItsWorstRaisedCheck(): void
    {
        $checks = self::allChecks();
        $raised = $checks->raised(new FixedReader(totals: [
            self::SERVER_ERRORS => new MetricValue(2, 0.0, 0.0),
            Metric::REQUEST_SLOW => new MetricValue(2, 0.0, 0.0),
            Metric::QUERY_SLOW => new MetricValue(1, 0.0, 0.0),
            Metric::HTTP_STATUS_PREFIX . '4xx' => new MetricValue(3, 0.0, 0.0),
        ], keyTotals: [
            Metric::CACHE_HIT => [md5('cache.users') => new MetricValue(1, 0.0, 0.0)],
            Metric::CACHE_MISS => [md5('cache.users') => new MetricValue(40, 0.0, 0.0)],
        ]), Period::OneHour, self::NOW);

        static::assertSame('bad', $checks->tone($raised, 'requests'));
        static::assertSame('warn', $checks->tone($raised, 'queries'));
        static::assertSame('warn', $checks->tone($raised, 'cache'));
        static::assertSame('warn', $checks->tone($raised, 'http'));
        static::assertSame('ok', $checks->tone($raised, 'background'));
        static::assertSame('ok', $checks->tone($raised, 'unknown'));
    }

    public function testEveryScreenIsOkWithoutARaisedCheck(): void
    {
        $checks = self::allChecks();
        $raised = $checks->raised(new FixedReader(), Period::OneHour, self::NOW);

        foreach (['requests', 'queries', 'cache', 'http', 'background'] as $screen) {
            static::assertSame('ok', $checks->tone($raised, $screen), $screen);
        }
    }

    public function testAnIgnoredCheckIsFoundButNeitherRaisedNorTold(): void
    {
        $checks = new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck()], ['requests.server_errors']);
        $raised = $checks->raised(new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(2, 0.0, 0.0)]), Period::OneHour, self::NOW);

        static::assertSame([false, true, true], [$raised->has('requests.server_errors'), $raised->found('requests.server_errors'), $raised->any()]);
        static::assertFalse($raised->found('requests.slow'));
        static::assertSame('ok', $checks->tone($raised, 'requests'));
        static::assertNull($checks->severity('requests.server_errors'));
        static::assertNull($checks->line('requests.server_errors', 2));
        static::assertNotNull($checks->line('requests.slow', 2));
        static::assertSame('requests', $checks->screen('requests.server_errors'));
    }

    public function testAnUnknownIdentifierMadeOfDigitsIsIgnoredWithoutFailing(): void
    {
        $checks = new ApplicationChecks([new CacheHitRateCheck()], ['404']);

        static::assertFalse($checks->raised(new FixedReader(), Period::OneHour, self::NOW)->any());
    }

    public function testAnIgnoredPoolRaisesNothingWhileTheOthersDo(): void
    {
        $checks = new ApplicationChecks([new CacheHitRateCheck()], ['cache.low_hit_rate:app.search']);
        $misses = static fn(string ...$pools): FixedReader => new FixedReader(keyTotals: [
            Metric::CACHE_MISS => array_fill_keys(array_map(AggregatesTable::keyHash(...), $pools), new MetricValue(40, 0.0, 0.0)),
        ]);

        static::assertFalse($checks->raised($misses('app.search'), Period::OneHour, self::NOW)->has('cache.low_hit_rate'));
        static::assertTrue($checks->raised($misses('app.search', 'cache.app'), Period::OneHour, self::NOW)->has('cache.low_hit_rate'));
        static::assertSame(
            [true, false, false],
            [$checks->isIgnored('cache.low_hit_rate', 'app.search'), $checks->isIgnored('cache.low_hit_rate', 'cache.app'), $checks->isIgnored('cache.low_hit_rate')],
        );
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck(), new SlowQueriesCheck(), new RepeatedQueriesCheck()]);
    }

    private static function allChecks(): ApplicationChecks
    {
        return new ApplicationChecks([
            new ServerErrorsCheck(),
            new SlowRequestsCheck(),
            new SlowQueriesCheck(),
            new RepeatedQueriesCheck(),
            new HttpFailuresCheck(),
            new HttpErrorsCheck(),
            new CacheHitRateCheck(),
            new FailedMessagesCheck(),
            new FailedTasksCheck(),
            new LateTasksCheck(),
            new FailedCommandsCheck(),
        ]);
    }
}
