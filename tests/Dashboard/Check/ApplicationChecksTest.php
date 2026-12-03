<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\CheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\KeyedCheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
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
                return 'cache-http';
            }

            public function metrics(): array
            {
                return [Metric::CACHE_MISS];
            }

            public function headline(array $totals): string
            {
                return 'Spy';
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
        static::assertNull($raised->badge('requests'));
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
        static::assertNull($raised->badge('requests', 'queries', 'cache-http', 'background', 'exceptions'));
        static::assertEquals(new MetricValue(3, 0.0, 0.0), $raised->total(Metric::EXCEPTION_COUNT));
    }

    public function testWithoutChecksTheExtraTypesAreStillRead(): void
    {
        $reader = new FixedReader(totals: [Metric::USER_DURATION => new MetricValue(4, 40.0, 10.0)]);

        $raised = (new ApplicationChecks([]))->raised($reader, Period::OneHour, self::NOW, [Metric::USER_DURATION]);

        static::assertSame([[Period::OneHour, self::NOW, [Metric::USER_DURATION]]], $reader->totalRequests);
        static::assertEquals(new MetricValue(4, 40.0, 10.0), $raised->total(Metric::USER_DURATION));
    }

    /**
     * @return iterable<string, array{string, array<string, MetricValue>, string}>
     */
    public static function headlines(): iterable
    {
        $one = new MetricValue(1, 0.0, 0.0);
        $many = new MetricValue(1234, 0.0, 0.0);

        yield 'one server error' => [new ServerErrorsCheck(), [self::SERVER_ERRORS => $one], '1 server error'];
        yield 'server errors' => [new ServerErrorsCheck(), [self::SERVER_ERRORS => $many], '1,234 server errors'];
        yield 'one slow request' => [new SlowRequestsCheck(), [Metric::REQUEST_SLOW => $one], '1 slow request'];
        yield 'slow requests' => [new SlowRequestsCheck(), [Metric::REQUEST_SLOW => $many], '1,234 slow requests'];
        yield 'one failed message' => [new FailedMessagesCheck(), [Metric::MESSAGE_FAILED => $one], '1 message failed'];
        yield 'failed messages' => [new FailedMessagesCheck(), [Metric::MESSAGE_FAILED => $many], '1,234 messages failed'];
        yield 'one failed scheduled run' => [new FailedTasksCheck(), [Metric::TASK_FAILED => $one], '1 scheduled run failed'];
        yield 'failed scheduled runs' => [new FailedTasksCheck(), [Metric::TASK_FAILED => $many], '1,234 scheduled runs failed'];
        yield 'one failed command run' => [new FailedCommandsCheck(), [Metric::COMMAND_FAILED => $one], '1 command run failed'];
        yield 'failed command runs' => [new FailedCommandsCheck(), [Metric::COMMAND_FAILED => $many], '1,234 command runs failed'];
        yield 'one slow query' => [new SlowQueriesCheck(), [Metric::QUERY_SLOW => $one], '1 slow query'];
        yield 'slow queries' => [new SlowQueriesCheck(), [Metric::QUERY_SLOW => $many], '1,234 slow queries'];
        yield 'one repeated query' => [new RepeatedQueriesCheck(), [Metric::NPLUS1_CALLS => $one], 'Repeated queries (N+1)'];
        yield 'repeated queries' => [new RepeatedQueriesCheck(), [Metric::NPLUS1_CALLS => $many], 'Repeated queries (N+1)'];
        yield 'one pool' => [new CacheHitRateCheck(), [Metric::CACHE_HIT => $one, Metric::CACHE_MISS => $one], 'Low cache hit rate'];
        yield 'pools' => [new CacheHitRateCheck(), [Metric::CACHE_HIT => $many, Metric::CACHE_MISS => $many], 'Low cache hit rate'];
        yield 'one call without an answer' => [new HttpFailuresCheck(), [Metric::HTTP_FAILED => $one], '1 call without an answer'];
        yield 'calls without an answer' => [new HttpFailuresCheck(), [Metric::HTTP_FAILED => $many], '1,234 calls without an answer'];
        yield 'one error response' => [new HttpErrorsCheck(), [Metric::HTTP_STATUS_PREFIX . '4xx' => $one], '1 error response'];
        yield 'one error response, a 5xx' => [new HttpErrorsCheck(), [Metric::HTTP_STATUS_PREFIX . '5xx' => $one], '1 error response'];
        yield 'error responses, 4xx and 5xx together' => [new HttpErrorsCheck(), [Metric::HTTP_STATUS_PREFIX . '4xx' => $one, Metric::HTTP_STATUS_PREFIX . '5xx' => $one], '2 error responses'];
    }

    /**
     * @param array<string, MetricValue> $totals
     */
    #[DataProvider('headlines')]
    public function testEachCheckTellsItsHeadlineFromTheTotalsAlone(CheckInterface $check, array $totals, string $headline): void
    {
        static::assertSame($headline, $check->headline($totals));
    }

    public function testTheMessagesOfAScreenAreTheHeadlinesOfItsRaisedChecksInTheirTone(): void
    {
        $checks = self::allChecks();
        $raised = $checks->raised(new FixedReader(totals: [
            self::SERVER_ERRORS => new MetricValue(12, 0.0, 0.0),
            Metric::QUERY_SLOW => new MetricValue(1, 0.0, 0.0),
        ]), Period::SixHours, self::NOW);

        static::assertEquals([new CardMessage('12 server errors', 'bad')], $checks->messages($raised, 'requests'));
        static::assertEquals([new CardMessage('1 slow query', 'warn')], $checks->messages($raised, 'queries'));
        static::assertSame([], $checks->messages($raised, 'background'));
        static::assertSame([], $checks->messages($raised, 'unknown'));
    }

    public function testTheMessagesOfAScreenComeCriticalFirstThenInTheOrderOfTheChecks(): void
    {
        $checks = self::allChecks();
        $raised = $checks->raised(new FixedReader(totals: array_fill_keys([
            self::SERVER_ERRORS,
            Metric::REQUEST_SLOW,
            Metric::QUERY_SLOW,
            Metric::NPLUS1_CALLS,
            Metric::HTTP_FAILED,
            Metric::HTTP_STATUS_PREFIX . '4xx',
            Metric::MESSAGE_FAILED,
            Metric::TASK_FAILED,
            Metric::COMMAND_FAILED,
        ], new MetricValue(2, 0.0, 0.0)), keyTotals: [
            Metric::CACHE_HIT => [md5('cache.users') => new MetricValue(1, 0.0, 0.0)],
            Metric::CACHE_MISS => [md5('cache.users') => new MetricValue(40, 0.0, 0.0)],
        ]), Period::OneHour, self::NOW);
        $tones = static fn(string $screen): array => array_map(static fn(CardMessage $message): string => $message->tone, $checks->messages($raised, $screen));

        static::assertSame(['bad', 'warn'], $tones('requests'));
        static::assertSame(['bad', 'warn', 'warn'], $tones('cache-http'));
        static::assertSame(['bad', 'bad', 'bad'], $tones('background'));
        static::assertSame(['warn', 'warn'], $tones('queries'));
        static::assertSame(10, array_sum(array_map(static fn(string $screen): int => \count($checks->messages($raised, $screen)), ['requests', 'queries', 'cache-http', 'exceptions', 'users', 'background'])));
    }

    public function testTheMessagesOfAScreenCanBeNarrowedToSomeOfItsChecksWhoseOrderStays(): void
    {
        $checks = self::allChecks();
        $raised = $checks->raised(new FixedReader(totals: [
            Metric::HTTP_FAILED => new MetricValue(2, 0.0, 0.0),
            Metric::HTTP_STATUS_PREFIX . '4xx' => new MetricValue(3, 0.0, 0.0),
        ], keyTotals: [
            Metric::CACHE_HIT => [md5('cache.users') => new MetricValue(1, 0.0, 0.0)],
            Metric::CACHE_MISS => [md5('cache.users') => new MetricValue(40, 0.0, 0.0)],
        ]), Period::OneHour, self::NOW);
        $texts = static fn(array $messages): array => array_map(static fn(CardMessage $message): string => $message->text, $messages);

        static::assertSame(['Low cache hit rate'], $texts($checks->messages($raised, 'cache-http', ['cache.low_hit_rate'])));
        static::assertSame(['2 calls without an answer', '3 error responses'], $texts($checks->messages($raised, 'cache-http', ['http.errors', 'http.failures'])));
        static::assertSame([], $checks->messages($raised, 'cache-http', []));
        static::assertSame([], $checks->messages($raised, 'requests', ['http.failures']), 'a check of another screen stays out');
        static::assertCount(3, $checks->messages($raised, 'cache-http'));
    }

    public function testNoMessageWithoutARaisedCheck(): void
    {
        $checks = self::allChecks();
        $raised = $checks->raised(new FixedReader(), Period::OneHour, self::NOW);

        foreach (['requests', 'queries', 'cache-http', 'background'] as $screen) {
            static::assertSame([], $checks->messages($raised, $screen), $screen);
        }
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
            new FailedCommandsCheck(),
        ]);
    }
}
