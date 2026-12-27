<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * Counts by range drawn as bars side by side on one scale, each over the bound its range ends on.
 */
final class Histogram
{
    public const HEIGHT = 156;
    private const MARKS = 12;
    private const LIMIT = 27;
    private const TOP = 48;
    private const BASE = 132;
    private const BAR_SHARE = 0.82;
    private const BAR_MIN = 2.0;

    /**
     * @param string                       $label      what it counts, read aloud
     * @param non-empty-list<HistogramBar> $bars       the lowest range first
     * @param ?int                         $limitAfter the rank of the bar whose bound is a limit, marked by a dashed line after it
     * @param ?string                      $note       what its bounds mean, written under it
     */
    public function __construct(
        public readonly string $label,
        public readonly array $bars,
        public readonly ?int $limitAfter = null,
        public readonly string $limitLabel = '',
        public readonly ?string $note = null,
    ) {}

    /**
     * Its bars in a box HEIGHT high, the widths in percent of its width: a bar that counts at least one stays visible.
     *
     * @return list<array{bar: HistogramBar, middle: float, left: float, width: float, top: float, height: float}>
     */
    public function columns(): array
    {
        $slot = 100 / \count($this->bars);
        $peak = max(1, ...array_map(static fn(HistogramBar $bar): int => $bar->count, $this->bars));
        $columns = [];

        foreach ($this->bars as $rank => $bar) {
            $height = $bar->count > 0 ? max(self::BAR_MIN, round($bar->count / $peak * (self::BASE - self::TOP), 2)) : 0.0;
            $columns[] = [
                'bar' => $bar,
                'middle' => round(($rank + 0.5) * $slot, 3),
                'left' => round(($rank + (1 - self::BAR_SHARE) / 2) * $slot, 3),
                'width' => round($slot * self::BAR_SHARE, 3),
                'top' => self::BASE - $height,
                'height' => $height,
            ];
        }

        return $columns;
    }

    /** Where the limit stands along the width, in percent, null without one. */
    public function limitAt(): ?float
    {
        return $this->limitAfter === null || !isset($this->bars[$this->limitAfter]) ? null : round(($this->limitAfter + 1) * 100 / \count($this->bars), 3);
    }

    /** @return array{marks: int, limit: int, base: int, bounds: int} where its lines of text and its baseline stand, from the top */
    public function levels(): array
    {
        return ['marks' => self::MARKS, 'limit' => self::LIMIT, 'base' => self::BASE, 'bounds' => self::BASE + 17];
    }
}
