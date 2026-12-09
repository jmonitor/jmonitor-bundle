<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A few words in a card, in place of the values it could not show.
 */
final class DetailNote
{
    /**
     * @param ?string $cause the error as it was given, written before the text
     */
    public function __construct(
        public readonly string $text,
        public readonly ?string $cause = null,
    ) {}
}
