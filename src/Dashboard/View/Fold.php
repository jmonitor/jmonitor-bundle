<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * The link under a table that shows its first rows, which shows the others, then hides them again.
 */
final class Fold
{
    /**
     * @param string $parameter the query parameter that lists the tables shown whole
     * @param string $toggle    the value of that parameter once the link is followed, empty to leave it out
     */
    public function __construct(
        public readonly string $parameter,
        public readonly string $toggle,
        public readonly bool $open,
        public readonly string $label,
    ) {}
}
