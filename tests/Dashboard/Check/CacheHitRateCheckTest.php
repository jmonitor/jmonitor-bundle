<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\KeyedCheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CacheHitRateCheckTest extends TestCase
{
    public function testTheCheckDeclaresItself(): void
    {
        $check = new CacheHitRateCheck();

        static::assertInstanceOf(KeyedCheckInterface::class, $check);
        static::assertSame('cache.low_hit_rate', $check->id());
        static::assertSame(Severity::Warning, $check->severity());
        static::assertSame('cache-http', $check->screen());
        static::assertSame('Cache & HTTP', $check->screenLabel());
        static::assertSame([Metric::CACHE_HIT, Metric::CACHE_MISS], $check->metrics());
        static::assertSame(20, CacheHitRateCheck::MIN_READS);
        static::assertSame(0.5, CacheHitRateCheck::LOW_RATE);
    }

    public function testTheLabelAndTheDefinitionOfTheLowPoolsSayTheRuleOfIsLow(): void
    {
        static::assertSame('Pools under 50 %', CacheHitRateCheck::lowPoolsLabel());
        static::assertSame('With 20 reads or more.', CacheHitRateCheck::lowPoolsDefinition());
        static::assertFalse(CacheHitRateCheck::isLow(9, CacheHitRateCheck::MIN_READS - 1));
        static::assertTrue(CacheHitRateCheck::isLow(9, CacheHitRateCheck::MIN_READS));
        static::assertFalse(CacheHitRateCheck::isLow((int) (CacheHitRateCheck::MIN_READS * CacheHitRateCheck::LOW_RATE), CacheHitRateCheck::MIN_READS));
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function rates(): iterable
    {
        yield 'no read' => [0, 0, false];
        yield '19 reads, none found' => [0, 19, false];
        yield '20 reads, half found' => [10, 20, false];
        yield '20 reads, 9 found' => [9, 20, true];
        yield '20 reads, none found' => [0, 20, true];
        yield '21 reads, 10 found' => [10, 21, true];
        yield '21 reads, 11 found' => [11, 21, false];
        yield 'many reads, all found' => [5000, 5000, false];
    }

    #[DataProvider('rates')]
    public function testARateIsLowFromTwentyReadsWithLessThanHalfFound(int $hits, int $reads, bool $low): void
    {
        static::assertSame($low, CacheHitRateCheck::isLow($hits, $reads));
    }

    /**
     * @return iterable<string, array{array<string, array<string, MetricValue>>, bool}>
     */
    public static function keys(): iterable
    {
        yield 'no key' => [[], false];
        yield '19 reads, none found' => [self::keyed(['cache.app' => [0, 19]]), false];
        yield '20 reads, 10 found' => [self::keyed(['cache.app' => [10, 10]]), false];
        yield '20 reads, 9 found' => [self::keyed(['cache.app' => [9, 11]]), true];
        yield 'a pool without read' => [self::keyed(['cache.app' => [0, 0]]), false];
        yield 'misses only' => [[Metric::CACHE_MISS => [md5('cache.app') => new MetricValue(20, 0.0, 0.0)]], true];
        yield 'hits only' => [[Metric::CACHE_HIT => [md5('cache.app') => new MetricValue(40, 0.0, 0.0)]], false];
        yield 'one low pool among good ones' => [self::keyed(['cache.app' => [90, 10], 'cache.users' => [3, 30], 'cache.rates' => [0, 5]]), true];
        yield 'the pools are judged one by one, not together' => [self::keyed(['cache.app' => [0, 15], 'cache.users' => [0, 15]]), false];
    }

    /**
     * @param array<string, array<string, MetricValue>> $keys
     */
    #[DataProvider('keys')]
    public function testItIsRaisedByOnePoolUnderTheThreshold(array $keys, bool $raised): void
    {
        static::assertSame($raised, (new CacheHitRateCheck())->raisedBy($keys));
    }

    /**
     * @param array<string, array{int, int}> $pools pool => [hits, misses]
     *
     * @return array<string, array<string, MetricValue>>
     */
    private static function keyed(array $pools): array
    {
        $keys = [];

        foreach ($pools as $pool => [$hits, $misses]) {
            $keys[Metric::CACHE_HIT][md5($pool)] = new MetricValue($hits, 0.0, 0.0);
            $keys[Metric::CACHE_MISS][md5($pool)] = new MetricValue($misses, 0.0, 0.0);
        }

        return $keys;
    }
}
