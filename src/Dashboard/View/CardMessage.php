<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class CardMessage
{
    /** @param 'warn'|'bad'|'unknown' $tone a warning or a critical point in its colour, anything else in grey */
    public function __construct(
        public readonly string $text,
        public readonly string $tone,
    ) {}
}
