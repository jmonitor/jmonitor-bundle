<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RepeatedQueriesCheckTest extends TestCase
{
    private const NOW = 1800000000;
    private const QUERY_ID = '0123456789abcdef';

    public function testTheCheckDeclaresItself(): void
    {
        $check = new RepeatedQueriesCheck();

        static::assertSame('queries.repeated', $check->id());
        static::assertSame(Severity::Warning, $check->severity());
        static::assertSame('queries', $check->screen());
        static::assertSame('Queries', $check->screenLabel());
        static::assertSame([Metric::NPLUS1_CALLS], $check->metrics());
    }

    public function testItReadsTheRepeatedQueriesAsTheQueriesScreenDoes(): void
    {
        static::assertEquals(
            new ReportQuery(Period::OneHour, self::NOW, Family::NPlusOne, Metric::NPLUS1_DURATION, 'sum', true, 100),
            RepeatedQueriesCheck::query(Period::OneHour, self::NOW),
        );
    }

    /**
     * @return iterable<string, array{list<ReportRow>, int, int}>
     */
    public static function counts(): iterable
    {
        $first = self::row(Entry::TYPE_REQUEST, 'GET app_list', 150.0, 6, 40.0);
        $second = self::row(Entry::TYPE_COMMAND, 'app:import', 30.0, 2, 20.0);

        yield 'one' => [[$first], 1, 1];
        yield 'two' => [[$first, $second], 2, 2];
        yield 'more keys than lines' => [[$first, $second], 7, 7];
        yield 'thousands' => [[self::row(Entry::TYPE_REQUEST, 'GET app_list', 3000.0, 2, 1500.0)], 1235, 1235];
    }

    /**
     * @param list<ReportRow> $rows
     */
    #[DataProvider('counts')]
    public function testTheCountIncludesTheKeysBeyondItsLines(array $rows, int $keyCount, int $count): void
    {
        static::assertSame($count, RepeatedQueriesCheck::count(new Report($rows, keyCount: $keyCount)));
    }

    /**
     * @return iterable<string, array{list<ReportRow>, int}>
     */
    public static function otherLines(): iterable
    {
        yield 'the other line alone' => [[], 0];
        yield 'one line and the other line' => [[self::row(Entry::TYPE_REQUEST, 'GET app_list', 150.0, 6, 40.0)], 1];
    }

    /**
     * @param list<ReportRow> $rows
     */
    #[DataProvider('otherLines')]
    public function testTheOtherLineCountsAsOneRepeatedQuery(array $rows, int $keyCount): void
    {
        $other = new ReportRow(md5(Aggregator::OTHER), Aggregator::OTHER, null, [Metric::NPLUS1_CALLS => new MetricValue(4, 60.0, 20.0)]);

        static::assertSame(\count($rows) + 1, RepeatedQueriesCheck::count(new Report($rows, $other, $keyCount)));
    }

    private static function row(string $unitType, string $unitKey, float $calls, int $count, float $max): ReportRow
    {
        $key = (new EntryPointKey($unitType, $unitKey, self::QUERY_ID))->toString();

        return new ReportRow(md5($key), $key, null, [
            Metric::NPLUS1_CALLS => new MetricValue($count, $calls, $max),
            Metric::NPLUS1_DURATION => new MetricValue($count, 12.0, 8.0),
        ]);
    }
}
