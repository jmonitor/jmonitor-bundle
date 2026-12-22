<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A page out of the bundle that a card takes what it says from.
 */
final class Reference
{
    /**
     * @param string $text what the link says, the address without its scheme
     * @param string $href starts with https://
     */
    public function __construct(
        public readonly string $text,
        public readonly string $href,
    ) {}
}
