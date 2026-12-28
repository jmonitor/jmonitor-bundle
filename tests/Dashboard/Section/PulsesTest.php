<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Section\Pulses;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\TestCase;

final class PulsesTest extends TestCase
{
    private const NOW = 1700003630;
    private const PROBLEMS = ['failed' => ['bad', 'failed'], 'retried' => ['warn', 'retried']];

    public function testABarCountsWhatItsBucketHoldsAndTakesTheToneOfTheWorstProblem(): void
    {
        $reader = new FixedReader();
        $reader->keyTimelines = [
            'handled' => [new KeyTimeline('h1', 'App\A', [10 => 4, 58 => 12, 59 => 1], 0.0), new KeyTimeline('h2', 'App\B', [10 => 9], 0.0)],
            'failed' => [new KeyTimeline('h1', 'App\A', [58 => 1], 0.0)],
            'retried' => [new KeyTimeline('h1', 'App\A', [10 => 2, 58 => 3], 0.0)],
        ];

        $pulses = Pulses::read($reader, Period::OneHour, self::NOW, ['handled', 'failed', 'retried'], ['h1', 'h2']);
        $pulse = $pulses->of(['h1'], 'handled', false, ['handled', 'handled'], self::PROBLEMS, 'Handled');

        static::assertSame([[Period::OneHour, self::NOW, ['handled', 'failed', 'retried'], ['h1', 'h2']]], $reader->keyTimelineRequests);
        static::assertSame([10 => 4, 58 => 12, 59 => 1], array_filter($pulse->values));
        static::assertCount(60, $pulse->values);
        static::assertSame([10 => 'warn', 58 => 'bad'], $pulse->tones);
        static::assertSame([
            10 => '4 handled · 2 retried · 49 min ago',
            58 => '12 handled · 1 failed · 3 retried · 1 min ago',
            59 => '1 handled · 50 s ago',
        ], $pulse->texts);
        static::assertSame('Handled in 3 of 60 intervals', $pulse->spoken);
        static::assertSame('minute', $pulses->interval());
    }

    public function testATimedBarIsTheAverageDurationOfItsBucket(): void
    {
        $reader = new FixedReader();
        $reader->keyTimelines = [
            'runs' => [new KeyTimeline('h1', 'app:a', [5 => 1, 40 => 3], 0.0, [5 => 2400.0, 40 => 930.0])],
            'failed' => [new KeyTimeline('h1', 'app:a', [40 => 1], 0.0)],
        ];

        $pulse = Pulses::read($reader, Period::SixHours, self::NOW, ['runs', 'failed'], ['h1'])->of(['h1'], 'runs', true, ['run', 'runs'], ['failed' => ['bad', 'failed']], 'Ran');

        static::assertSame([5 => 2400.0, 40 => 310.0], array_filter($pulse->values));
        static::assertSame([40 => 'bad'], $pulse->tones);
        static::assertSame([5 => '1 run · 2.4 s · 5 h ago', 40 => '3 runs · avg 310 ms · 1 failed · 1 h ago'], $pulse->texts);
        static::assertSame('Ran in 2 of 60 intervals', $pulse->spoken);
    }

    public function testARowOfSeveralKeysAddsThem(): void
    {
        $reader = new FixedReader();
        $reader->keyTimelines = ['runs' => [
            new KeyTimeline('h1', 'app:a', [3 => 1, 7 => 1], 0.0, [3 => 100.0, 7 => 300.0]),
            new KeyTimeline('h2', 'app:a', [7 => 1], 0.0, [7 => 500.0]),
        ]];

        $pulse = Pulses::read($reader, Period::OneHour, self::NOW, ['runs'], ['h1', 'h2'])->of(['h1', 'h2'], 'runs', true, ['run', 'runs'], [], 'Ran');

        static::assertSame([3 => 100.0, 7 => 400.0], array_filter($pulse->values));
        static::assertSame('2 runs · avg 400 ms · 52 min ago', $pulse->texts[7]);
    }

    public function testNothingIsReadWithoutAKeyAndARowWithoutKeyHasNoBar(): void
    {
        $reader = new FixedReader();

        $pulses = Pulses::read($reader, Period::OneDay, self::NOW, ['runs'], []);
        $pulse = $pulses->of([], 'runs', true, ['run', 'runs'], [], 'Ran');

        static::assertSame([], $reader->keyTimelineRequests);
        static::assertSame([array_fill(0, 60, 0.0), [], [], 'Ran in 0 of 60 intervals'], [$pulse->values, $pulse->tones, $pulse->texts, $pulse->spoken]);
        static::assertSame('24 minutes', $pulses->interval());
        static::assertSame(['bar' => 'Run, by duration'], $pulses->scale(['bar' => 'Run, by duration'])->keys);
    }
}
