<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * Keys shown one card each: a figure drawn bucket by bucket over the period, above a strip that tells the state of each bucket,
 * or bars that stack what each bucket counts.
 */
final class Sheets
{
    public const STRIP_HEIGHT = 10;
    public const CELL = 8.0;
    public const HEIGHTS = ['ok' => 4, 'warn' => 7, 'bad' => self::STRIP_HEIGHT];
    private const TIMES = 3;

    /**
     * @param list<Sheet>                           $sheets
     * @param array<string, string>                 $sorts      sort id => its label
     * @param string                                $figure     what the main figure of a sheet and its curve are: "Average time"
     * @param string                                $unit       that figure in a word, written after it: "avg"
     * @param 'count'|'duration'                    $measure    durations are in ms
     * @param array{}|array{ok: string, warn: string, bad: string} $states what a cell of each tone means, none without a strip
     * @param int                                   $lastBucket Unix timestamp of the start of the last bucket
     * @param int<1, max>                           $length     how many buckets the period holds
     * @param string                                $stacked    what the bars of a sheet count together: "Reads"
     * @param list<string>                          $idle       the keys without a sheet, for want of anything in the period
     * @param string                                $idleLabel  what they did not do, written before the period: "Not read"
     * @param array<string, string>                 $notes      name of a key => what is written after it, on its sheet or among the idle ones
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly array $sheets,
        public readonly array $sorts,
        public readonly string $figure,
        public readonly string $unit,
        public readonly string $measure,
        public readonly array $states,
        public readonly int $lastBucket,
        public readonly int $bucketSeconds,
        public readonly int $length,
        public readonly string $stacked = '',
        public readonly array $idle = [],
        public readonly string $idleLabel = '',
        public readonly array $notes = [],
    ) {}

    public function plot(Sheet $sheet): Plot
    {
        if ($sheet->parts !== []) {
            return new Plot(
                $this->id . '-' . $sheet->key,
                $this->stacked . ' of ' . $sheet->name,
                Plot::BARS,
                array_map(fn(PlotSeries $part): PlotSeries => new PlotSeries($part->kind, $part->label, array_pad(\array_slice($part->values, 0, $this->length), $this->length, 0), hint: $part->hint), $sheet->parts),
                $this->lastBucket,
                $this->bucketSeconds,
            );
        }

        return new Plot(
            $this->id . '-' . $sheet->key,
            $this->figure . ' of ' . $sheet->name,
            Plot::AREA,
            [new PlotSeries('average', $this->figure, array_pad(\array_slice($sheet->values, 0, $this->length), $this->length, null), true)],
            $this->lastBucket,
            $this->bucketSeconds,
            $this->measure,
        );
    }

    /** @return list<array{float, string}|null> for each bucket, where its value stands from the top and what it holds, with what went wrong in it */
    public function points(Sheet $sheet): array
    {
        $points = [];

        foreach ($this->plot($sheet)->points() as $rank => $point) {
            $problem = $sheet->problems[$rank]['text'] ?? null;
            $points[] = $point === null || $problem === null ? $point : [$point[0], $point[1] . ' · ' . $problem];
        }

        return $points;
    }

    /** @return list<array{x: float, y: int|float, height: int, tone: 'ok'|'warn'|'bad'}> the cells of the buckets that hold a value, the taller the worse */
    public function cells(Sheet $sheet): array
    {
        $slot = $this->slot();
        $cells = [];

        foreach (\array_slice($sheet->values, 0, $this->length) as $rank => $value) {
            if ($value !== null) {
                $tone = $sheet->problems[$rank]['tone'] ?? 'ok';
                $cells[] = ['x' => round($rank * $slot - self::CELL / 2, 2), 'y' => (self::STRIP_HEIGHT - self::HEIGHTS[$tone]) / 2, 'height' => self::HEIGHTS[$tone], 'tone' => $tone];
            }
        }

        return $cells;
    }

    /** @return list<PlotKey> what the bars of its sheets stack, named once for all of them */
    public function keys(): array
    {
        foreach ($this->sheets as $sheet) {
            if ($sheet->parts !== []) {
                return $this->plot($sheet)->keys();
            }
        }

        return [];
    }

    /** What separates the cells of a strip, each centred on its bucket. */
    public function gap(): float
    {
        return round($this->slot() - self::CELL, 4);
    }

    /** @return list<int> the instants written under a curve, evenly spread from the first bucket to the last */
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
        return Plot::WIDTH / max(1, $this->length - 1);
    }
}
