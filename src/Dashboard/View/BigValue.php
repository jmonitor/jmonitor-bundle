<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One value set large, such as a version: its label is the title of its card, or is written under it.
 */
final class BigValue
{
    /**
     * @param bool    $labelled its label is written under it, for a value among the zones of a card
     * @param ?Mark   $mark     the severity of the check that judges it
     * @param ?string $hint     read on hover; a screen reader hears it in place of a missing value
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly ?string $note = null,
        public readonly bool $labelled = false,
        public readonly ?Mark $mark = null,
        public readonly ?string $hint = null,
    ) {}

    public function isMissing(): bool
    {
        return $this->value === Tile::NO_VALUE;
    }
}
