<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Figure
{
    /**
     * @param ?string $hint    read on hover; a screen reader hears it in place of a missing value
     * @param ?Mark   $mark    the severity of the check that judges it: "bad", "warn" or "info"
     * @param ?float  $share   the part of a limit it takes, drawn between 0 and 100
     * @param bool    $setting whether its label is the name of a setting
     * @param ?string $badge   the value is written in a badge of this tone: "ok", "warn", "bad", or "neutral" for a value
     *                         that is neither good nor bad
     * @param bool    $cut     its value holds on one line, cut to its width and whole on hover
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value = Tile::NO_VALUE,
        public readonly ?string $hint = null,
        public readonly ?Mark $mark = null,
        public readonly ?float $share = null,
        public readonly bool $setting = false,
        public readonly ?string $badge = null,
        public readonly bool $cut = false,
    ) {}

    public function isMissing(): bool
    {
        return $this->value === Tile::NO_VALUE;
    }

    public function isMuted(): bool
    {
        return $this->value === '0' || $this->isMissing();
    }

    /**
     * The tone that colours its bar and may frame its box.
     *
     * @return 'bad'|'warn'|null
     */
    public function tone(): ?string
    {
        return match ($this->mark?->tone) {
            'bad' => 'bad',
            'warn' => 'warn',
            default => null,
        };
    }
}
