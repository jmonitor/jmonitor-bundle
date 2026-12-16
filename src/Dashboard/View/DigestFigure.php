<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Storage\Read\Series;

final class DigestFigure
{
    /**
     * @param string            $definition what the figure means, read on hover
     * @param ?Series           $series     its count in each bucket of the period, drawn under it
     * @param 'warn'|'bad'|null $tone       of its curve while it has one, or else of its value
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly string $definition = '',
        public readonly ?Series $series = null,
        public readonly ?string $tone = null,
    ) {}

    /**
     * A count and its curve, the ground alone without a series.
     *
     * @param 'warn'|'bad'|null $tone
     */
    public static function curved(string $label, int $count, ?Series $series, string $definition = '', ?string $tone = null): self
    {
        return new self($label, Format::number($count), $definition, $series ?? new Series([], 0, 1), $tone);
    }

    /**
     * The figure of the tile of a screen that carries this label, in the tone of its tag.
     *
     * @param list<Tile> $tiles
     * @param ?string    $as    in place of the label of the tile
     */
    public static function ofTile(array $tiles, string $label, ?string $as = null): self
    {
        foreach ($tiles as $tile) {
            if ($tile->label !== $label) {
                continue;
            }

            $tone = $tile->tag?->tone;

            return new self(
                $as ?? $label,
                $tile->value,
                $tile->definition,
                tone: $tone === 'warn' || $tone === 'bad' ? $tone : null,
            );
        }

        throw new \LogicException(sprintf('No tile is labelled "%s".', $label));
    }

    public function isMuted(): bool
    {
        return $this->value === '0' || $this->value === Tile::NO_VALUE;
    }
}
