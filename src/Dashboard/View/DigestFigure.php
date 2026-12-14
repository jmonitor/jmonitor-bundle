<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Storage\Read\Series;

final class DigestFigure
{
    /**
     * @param string            $definition what the figure means, read on hover
     * @param ?Series           $series     its count in each bucket of the period
     * @param ?float            $share      from 0 to 1, drawn as a bar under the value
     * @param 'warn'|'bad'|null $tone
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly string $definition = '',
        public readonly ?Series $series = null,
        public readonly ?float $share = null,
        public readonly ?string $tone = null,
    ) {}

    /**
     * The figure of the tile of a screen that carries this label, in the tone of its tag.
     *
     * @param list<Tile> $tiles
     * @param ?string    $as    in place of the label of the tile
     */
    public static function ofTile(array $tiles, string $label, ?string $as = null, ?float $share = null): self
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
                $tile->series,
                $share === null || !is_finite($share) ? null : max(0.0, min(1.0, $share)),
                $tone === 'warn' || $tone === 'bad' ? $tone : null,
            );
        }

        throw new \LogicException(sprintf('No tile is labelled "%s".', $label));
    }

    public function isMuted(): bool
    {
        return $this->value === '0' || $this->value === Tile::NO_VALUE;
    }

    public function percent(): ?int
    {
        return $this->share === null ? null : (int) round($this->share * 100);
    }
}
