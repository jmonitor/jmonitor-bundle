<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Figure
{
    /**
     * @param ?string $hint    read on hover; a screen reader hears it in place of a missing value
     * @param ?Mark   $mark    the severity of the check that judges it: "bad", "warn" or "info"
     * @param bool    $setting whether its label is the name of a setting
     * @param ?string $badge   the value is written in a badge of this tone: "ok", "warn", "bad", or "neutral" for a value
     *                         that is neither good nor bad
     * @param bool    $cut     its value holds on one line, cut to its width and whole on hover
     * @param ?string $link    the address its mark leads to, out of the page
     * @param ?string $recommended the value advised for it, written beside its own in a list that compares them
     * @param bool    $path    its value is a path, which breaks after a slash, and elsewhere only when a name alone is too long
     * @param ?string $detail  what its value is made of, written smaller beside it, such as the counts behind a share
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value = Tile::NO_VALUE,
        public readonly ?string $hint = null,
        public readonly ?Mark $mark = null,
        public readonly bool $setting = false,
        public readonly ?string $badge = null,
        public readonly bool $cut = false,
        public readonly ?string $link = null,
        public readonly ?string $recommended = null,
        public readonly bool $path = false,
        public readonly ?string $detail = null,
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
