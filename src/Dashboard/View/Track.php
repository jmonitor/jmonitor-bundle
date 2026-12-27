<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * When a key was there over a period: a band over each run of buckets that hold an entry, a mark on each bucket where something went wrong.
 */
final class Track
{
    public const WIDTH = 600;
    public const HEIGHT = 18;
    public const BAND = 8;
    public const HEIGHTS = ['warn' => 12, 'bad' => self::HEIGHT];
    private const MARK_SHARE = 0.8;

    /**
     * @param list<bool>                                          $active   whether each bucket holds an entry, the oldest first
     * @param array<int, array{tone: 'warn'|'bad', text: string}> $problems rank of the bucket => what went wrong in it
     * @param string                                              $spoken   what it draws, read aloud
     */
    public function __construct(
        public readonly array $active,
        public readonly array $problems,
        public readonly string $spoken,
    ) {}

    /** @return list<array{x: float, width: float}> one band per run of buckets that hold an entry */
    public function bands(): array
    {
        $slot = $this->slot();
        $bands = [];
        $from = null;

        foreach ([...$this->active, false] as $rank => $active) {
            if ($active) {
                $from ??= $rank;
            } elseif ($from !== null) {
                $bands[] = ['x' => round($from * $slot, 2), 'width' => round(($rank - $from) * $slot, 2)];
                $from = null;
            }
        }

        return $bands;
    }

    /** @return list<array{x: float, y: int, width: float, height: int, tone: 'warn'|'bad', text: string}> the marks of the buckets it holds, the taller the worse */
    public function marks(): array
    {
        $slot = $this->slot();
        $width = round($slot * self::MARK_SHARE, 2);
        $marks = [];

        foreach ($this->problems as $rank => $mark) {
            if ($rank >= 0 && $rank < \count($this->active)) {
                $height = self::HEIGHTS[$mark['tone']];
                $marks[] = ['x' => round($rank * $slot + ($slot - $width) / 2, 2), 'y' => (self::HEIGHT - $height) / 2, 'width' => $width, 'height' => $height, 'tone' => $mark['tone'], 'text' => $mark['text']];
            }
        }

        return $marks;
    }

    private function slot(): float
    {
        return self::WIDTH / max(1, \count($this->active));
    }
}
