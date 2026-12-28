<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\Format;

/**
 * Values per bucket of a period drawn from 0 on one scale: an area, lines, or bars stacked on each other, over a strip of the buckets where something went wrong.
 */
final class Plot
{
    public const WIDTH = 600;
    public const HEIGHT = 100;
    public const AREA = 'area';
    public const LINES = 'lines';
    public const BARS = 'bars';
    private const INTERVALS = 3;
    private const TIMES = 5;
    private const BAR_SHARE = 0.56;
    private const BAR_GAP = 1.5;
    private const BAR_MIN = 2.0;

    /**
     * @param string                    $id         unique on the page, it makes the identifiers of its legend
     * @param string                    $label      what it draws, read aloud
     * @param 'area'|'lines'|'bars'     $kind       bars are stacked in the order of the series, the first at the bottom
     * @param non-empty-list<PlotSeries> $series    each with a value per bucket
     * @param int                       $lastBucket Unix timestamp of the start of the last bucket
     * @param 'count'|'duration'        $unit       durations are in ms
     * @param ?float                    $limit      a value marked by a dashed line while the scale reaches it
     * @param ?string                   $parameter  the query parameter that lists the kinds of the hidden series: the legend then hides and shows them
     * @param bool                      $tall       it stands beside a card taller than a plot
     * @param array<int, array{tone: 'warn'|'bad', text: string}> $problems rank of the bucket => what went wrong in it
     * @param array<'warn'|'bad', string> $problemKeys what a cell of each tone means, named in the legend
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $kind,
        public readonly array $series,
        public readonly int $lastBucket,
        public readonly int $bucketSeconds,
        public readonly string $unit = 'count',
        public readonly ?float $limit = null,
        public readonly string $limitLabel = '',
        public readonly ?string $parameter = null,
        public readonly bool $tall = false,
        public readonly array $problems = [],
        public readonly array $problemKeys = [],
    ) {}

    /** The value at the top of the plot: a round one, above every value drawn. */
    public function top(): float
    {
        $step = $this->step();

        return max(1, ceil(round($this->highest() / $step, 6))) * $step;
    }

    /** @return list<array{at: float, text: string}> the values written along the scale, evenly spread from 0 to the top, each with its height in the plot */
    public function ticks(): array
    {
        $top = $this->top();
        $step = $this->step();
        $ticks = [];

        for ($value = 0.0; $value <= $top + $step / 2; $value += $step) {
            $ticks[] = ['at' => self::height($value, $top), 'text' => $value <= 0 ? '0' : $this->written($value)];
        }

        return $ticks;
    }

    /** The height of the limit in the plot, null when it is not drawn. */
    public function limitAt(): ?float
    {
        return $this->limit === null || $this->limit <= 0 || $this->limit > $this->top() ? null : self::height($this->limit, $this->top());
    }

    /** @return list<array{kind: string, line: string, area: ?string}> the series drawn as lines, the first one last so that it stands above */
    public function lines(): array
    {
        if ($this->kind === self::BARS) {
            return [];
        }

        $top = $this->top();
        $lines = [];

        foreach ($this->shown() as $series) {
            [$line, $area] = Polyline::paths(array_map(static fn(int|float|null $value): ?float => $value === null ? null : self::height($value, $top), $series->values), self::WIDTH, self::HEIGHT);
            $lines[] = ['kind' => $series->kind, 'line' => $line, 'area' => $series->filled ? $area : null];
        }

        return array_reverse($lines);
    }

    /** @return list<array{kind: string, x: float, y: float, width: float, height: float}> the parts of each bar, a part that counts at least one staying visible */
    public function bars(): array
    {
        if ($this->kind !== self::BARS) {
            return [];
        }

        $top = $this->top();
        $shown = $this->shown();
        $slot = self::WIDTH / max(1, $this->length() - 1);
        $width = round($slot * self::BAR_SHARE, 2);
        $bars = [];

        for ($rank = 0, $length = $this->length(); $rank < $length; ++$rank) {
            $floor = (float) self::HEIGHT;
            $stacked = false;

            foreach ($shown as $series) {
                $value = $series->values[$rank] ?? 0;

                if ($value <= 0) {
                    continue;
                }

                $gap = $stacked ? self::BAR_GAP : 0.0;
                $height = max(self::BAR_MIN + $gap, $value / $top * self::HEIGHT);
                $bars[] = ['kind' => $series->kind, 'x' => round($rank * $slot - $width / 2, 2), 'y' => round($floor - $height, 2), 'width' => $width, 'height' => round($height - $gap, 2)];
                $floor -= $height;
                $stacked = true;
            }
        }

        return $bars;
    }

    /** @return list<array{float, string}|null> for each bucket, where its highest value stands from the top and what it holds, null without a value */
    public function points(): array
    {
        $top = $this->top();
        $shown = $this->shown();
        $points = [];

        for ($rank = 0, $length = $this->length(); $rank < $length; ++$rank) {
            $values = [];

            foreach ($shown as $series) {
                $value = $series->values[$rank] ?? null;

                if ($value !== null) {
                    $values[$series->label] = $value;
                }
            }

            if ($values === []) {
                $points[] = null;

                continue;
            }

            $stacked = $this->kind === self::BARS;
            $told = $stacked ? array_filter($values, static fn(int|float $value): bool => $value > 0) : $values;
            $text = match (true) {
                $told === [] => '0',
                \count($this->series) === 1 => $this->written(reset($told)),
                default => implode(' · ', array_map(fn(string $label, int|float $value): string => $label . ' ' . $this->written($value), array_keys($told), $told)),
            };
            $points[] = [self::height($stacked ? array_sum($values) : max($values), $top), isset($this->problems[$rank]) ? $text . ' · ' . $this->problems[$rank]['text'] : $text];
        }

        return $points;
    }

    /** @return list<array{x: float, y: int|float, height: int, tone: 'warn'|'bad'}> the cells of its strip, each centred on its bucket, the taller the worse */
    public function cells(): array
    {
        $slot = self::WIDTH / max(1, $this->length() - 1);
        $cells = [];

        foreach ($this->problems as $rank => $problem) {
            if ($rank >= 0 && $rank < $this->length()) {
                $height = Sheets::HEIGHTS[$problem['tone']];
                $cells[] = ['x' => round($rank * $slot - Sheets::CELL / 2, 2), 'y' => (Sheets::STRIP_HEIGHT - $height) / 2, 'height' => $height, 'tone' => $problem['tone']];
            }
        }

        return $cells;
    }

    /** What separates the cells of its strip. */
    public function stripGap(): float
    {
        return round(self::WIDTH / max(1, $this->length() - 1) - Sheets::CELL, 4);
    }

    /** @return list<int> the instants written under the plot, evenly spread from its first bucket to its last */
    public function times(): array
    {
        $last = $this->length() - 1;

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

    /** @return list<PlotKey> what its legend names: nothing for one series alone, without a limit */
    public function keys(): array
    {
        $limited = $this->limitAt() !== null;

        if (\count($this->series) === 1 && !$limited) {
            return [];
        }

        $hidden = array_map(static fn(PlotSeries $series): string => $series->kind, array_values(array_filter($this->series, static fn(PlotSeries $series): bool => $series->hidden)));
        $keys = [];

        foreach ($this->series as $series) {
            $toggled = $series->hidden ? array_diff($hidden, [$series->kind]) : [...$hidden, $series->kind];
            $ordered = array_values(array_filter(array_map(static fn(PlotSeries $each): string => $each->kind, $this->series), static fn(string $kind): bool => \in_array($kind, $toggled, true)));
            $keys[] = new PlotKey($series->kind, $series->label, !$series->hidden, $this->parameter === null ? null : implode(',', $ordered), $series->hint);
        }

        if ($limited) {
            $keys[] = new PlotKey('limit', $this->limitLabel);
        }

        return $keys;
    }

    public function spoken(): string
    {
        $shown = $this->shown();
        $highest = $this->highest();

        return $this->label . ' over the period'
            . (\count($this->series) > 1 ? ': ' . ($shown === [] ? 'nothing shown' : implode(', ', array_map(static fn(PlotSeries $series): string => $series->label, $shown))) : '')
            . ($shown === [] ? '' : ', peak ' . ($highest <= 0 ? '0' : $this->written($highest)));
    }

    /** @return list<PlotSeries> */
    private function shown(): array
    {
        return array_values(array_filter($this->series, static fn(PlotSeries $series): bool => !$series->hidden));
    }

    private function length(): int
    {
        return \count($this->series[0]->values);
    }

    /** The highest value drawn: of one series, or of one bar when they are stacked. */
    private function highest(): float
    {
        $shown = $this->shown();
        $highest = 0.0;

        if ($this->kind !== self::BARS) {
            foreach ($shown as $series) {
                $highest = max($highest, ...array_map(static fn(int|float|null $value): float => (float) $value, $series->values));
            }

            return $highest;
        }

        for ($rank = 0, $length = $this->length(); $rank < $length; ++$rank) {
            $highest = max($highest, array_sum(array_map(static fn(PlotSeries $series): float => max(0.0, (float) ($series->values[$rank] ?? 0)), $shown)));
        }

        return $highest;
    }

    /** What separates two values written along the scale: 1, 2 or 5 times a power of ten, never under 1. */
    private function step(): float
    {
        $raw = $this->highest() / self::INTERVALS;

        if ($raw <= 1) {
            return 1.0;
        }

        $power = 10 ** floor(log10($raw));
        $fraction = $raw / $power;

        return match (true) {
            $fraction <= 1 => 1,
            $fraction <= 2 => 2,
            $fraction <= 5 => 5,
            default => 10,
        } * $power;
    }

    private static function height(int|float $value, float $top): float
    {
        return round(self::HEIGHT - max(0, $value) / $top * self::HEIGHT, 2);
    }

    private function written(int|float $value): string
    {
        return $this->unit === 'duration' ? Format::duration($value) : Format::number($value);
    }
}
