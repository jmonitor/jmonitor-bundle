<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * The one value of a card, such as a version: its label is the title of the card.
 */
final class BigValue
{
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly ?string $note = null,
    ) {}
}
