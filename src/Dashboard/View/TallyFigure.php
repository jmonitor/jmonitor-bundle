<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class TallyFigure
{
    /**
     * @param ?string $hint read on hover; a screen reader hears it in place of a missing value
     */
    public function __construct(
        public readonly string $name,
        public readonly string $value = Tile::NO_VALUE,
        public readonly ?string $hint = null,
    ) {}

    public function isMissing(): bool
    {
        return $this->value === Tile::NO_VALUE;
    }

    public function isMuted(): bool
    {
        return $this->value === '0' || $this->isMissing();
    }
}
