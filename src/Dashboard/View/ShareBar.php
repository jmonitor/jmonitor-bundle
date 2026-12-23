<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A whole drawn as one bar cut into its parts, each named and counted under it.
 */
final class ShareBar
{
    public const WIDTH = 400;

    /** A part that counts at least one stays visible, however large the whole. */
    private const MIN_PART = 8.0;
    public const TICK_WIDTH = 3.0;

    /**
     * @param non-empty-list<SharePart> $parts in the order they are drawn
     * @param 'ok'|'warn'|'bad'|'info'  $tone  of its used part: ok when a check judges it and lets it pass, info when none says it is fine
     * @param ?string                   $hint  read on hover
     * @param ?ShareTick                $tick  a count marked on the bar, named in the legend before what is free
     */
    public function __construct(
        public readonly string $label,
        public readonly array $parts,
        public readonly string $tone,
        public readonly ?string $hint = null,
        public readonly ?ShareTick $tick = null,
    ) {}

    /**
     * Where the tick starts in a box WIDTH wide, null when nothing is drawn: it ends where its count does, never
     * before the end of a part kept visible, nor past the end of the bar.
     */
    public function tickAt(): ?float
    {
        $total = array_sum(array_map(static fn(SharePart $part): int => max(0, $part->count), $this->parts));

        if ($this->tick === null || $this->tick->count <= 0 || $total <= 0) {
            return null;
        }

        return round(min((float) self::WIDTH, max(self::MIN_PART, self::WIDTH * $this->tick->count / $total)) - self::TICK_WIDTH, 2);
    }

    /**
     * @return list<array{kind: string, x: float, width: float}> the parts that count at least one, filling a box WIDTH wide; the largest gives up what the others need to stay visible
     */
    public function segments(): array
    {
        $drawn = array_values(array_filter($this->parts, static fn(SharePart $part): bool => $part->count > 0));
        $total = array_sum(array_map(static fn(SharePart $part): int => $part->count, $drawn));

        if ($total <= 0) {
            return [];
        }

        $widths = array_map(static fn(SharePart $part): float => max(self::MIN_PART, round(self::WIDTH * $part->count / $total, 2)), $drawn);
        $largest = (int) array_search(max($widths), $widths, true);
        $widths[$largest] = round(self::WIDTH - array_sum($widths) + $widths[$largest], 2);
        $segments = [];
        $x = 0.0;

        foreach ($drawn as $index => $part) {
            $segments[] = ['kind' => $part->kind, 'x' => round($x, 2), 'width' => $widths[$index]];
            $x += $widths[$index];
        }

        return $segments;
    }
}
