<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\Format;

/**
 * Keys listed one under the other, each with what it counts bucket by bucket as a strip of cells, darker as they
 * count more, under the bars of their total.
 */
final class Lanes
{
    public const WIDTH = 600;
    public const STRIP_HEIGHT = 10;
    public const BARS_HEIGHT = 100;
    public const CELL = 8.0;
    private const LEVELS = 4;
    private const TIMES = 3;
    private const BAR_MIN = 4.0;

    /**
     * @param non-empty-list<Column> $columns    the name of a lane, then the figures written after its strip
     * @param Lane                   $total      every key together, the ones that are not listed included
     * @param list<Lane>             $lanes
     * @param string                 $unit       what a cell counts: "Per minute"
     * @param int                    $lastBucket Unix timestamp of the start of the last bucket
     * @param int<1, max>            $length     how many buckets a strip holds
     * @param int                    $remaining  how many keys are not listed
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly array $columns,
        public readonly Lane $total,
        public readonly array $lanes,
        public readonly string $unit,
        public readonly int $lastBucket,
        public readonly int $bucketSeconds,
        public readonly int $length,
        public readonly int $remaining = 0,
        public readonly string $noun = 'row',
        public readonly ?string $pluralNoun = null,
    ) {}

    public function nounFor(int $count): string
    {
        return $count === 1 ? $this->noun : $this->pluralNoun ?? $this->noun . 's';
    }

    /** What separates the cells of a strip, each centred on its bucket. */
    public function gap(): float
    {
        return round($this->slot() - self::CELL, 4);
    }

    /** @return non-empty-list<int> the first count of each level, from the palest */
    public function steps(): array
    {
        $top = max([self::LEVELS, ...array_map(static fn(Lane $lane): int => $lane->peak(), $this->lanes)]);
        $steps = [];

        for ($level = 0; $level < self::LEVELS; ++$level) {
            $steps[] = intdiv($top * $level, self::LEVELS) + 1;
        }

        return $steps;
    }

    /** @return non-empty-list<string> the counts of each level, as its key writes them */
    public function scale(): array
    {
        $steps = $this->steps();
        $scale = [];

        foreach ($steps as $level => $first) {
            $last = isset($steps[$level + 1]) ? $steps[$level + 1] - 1 : null;
            $scale[] = Format::number($first) . match (true) {
                $last === null => '+',
                $last > $first => '–' . Format::number($last),
                default => '',
            };
        }

        return $scale;
    }

    /** @return list<array{x: float, level: int<1, 4>}> the cells of the buckets that count at least one */
    public function cells(Lane $lane): array
    {
        $steps = $this->steps();
        $slot = $this->slot();
        $cells = [];

        foreach ($this->counted($lane) as $rank => $count) {
            $level = 1;

            foreach ($steps as $index => $first) {
                if ($count >= $first) {
                    $level = $index + 1;
                }
            }

            $cells[] = ['x' => round($rank * $slot - self::CELL / 2, 2), 'level' => $level];
        }

        return $cells;
    }

    /** @return list<array{x: float, y: float, height: float}> the bars of the total, one that counts at least one staying visible */
    public function bars(): array
    {
        $top = max(1, $this->total->peak());
        $slot = $this->slot();
        $bars = [];

        foreach ($this->counted($this->total) as $rank => $count) {
            $height = round(max(self::BAR_MIN, $count / $top * self::BARS_HEIGHT), 2);
            $bars[] = ['x' => round($rank * $slot - self::CELL / 2, 2), 'y' => round(self::BARS_HEIGHT - $height, 2), 'height' => $height];
        }

        return $bars;
    }

    /** @return list<array{float, string}|null> for each bucket, where its mark stands from the top and what it counts, null when it counts nothing */
    public function points(Lane $lane): array
    {
        $counted = $this->counted($lane);
        $total = $lane === $this->total;
        $top = max(1, $this->total->peak());
        $points = [];

        for ($rank = 0; $rank < $this->length; ++$rank) {
            $count = $counted[$rank] ?? 0;
            $points[] = $count < 1 ? null : [
                $total ? round(self::BARS_HEIGHT - max(self::BAR_MIN, $count / $top * self::BARS_HEIGHT), 2) : self::STRIP_HEIGHT / 2,
                Format::number($count),
            ];
        }

        return $points;
    }

    /** What a strip says aloud. */
    public function spoken(Lane $lane): string
    {
        return 'At most ' . Format::number($lane->peak()) . ' ' . lcfirst($this->unit);
    }

    /** @return list<int> the instants written under the strips, evenly spread from the first bucket to the last */
    public function times(): array
    {
        $last = $this->length - 1;

        if ($last < 1) {
            return [];
        }

        $times = [];

        for ($mark = 0; $mark < self::TIMES; ++$mark) {
            $rank = (int) round($last * $mark / (self::TIMES - 1));
            $times[] = $this->lastBucket - ($last - $rank) * $this->bucketSeconds;
        }

        return $times;
    }

    private function slot(): float
    {
        return self::WIDTH / max(1, $this->length - 1);
    }

    /** @return array<int, int> the buckets of the strip that count at least one, the oldest first */
    private function counted(Lane $lane): array
    {
        $counted = array_filter($lane->counts, fn(int $count, int $rank): bool => $count > 0 && $rank >= 0 && $rank < $this->length, \ARRAY_FILTER_USE_BOTH);
        ksort($counted);

        return $counted;
    }
}
