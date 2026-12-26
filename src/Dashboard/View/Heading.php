<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A title between the rows of a detail, over the cards it names.
 */
final class Heading
{
    /**
     * @param string $id   unique on the page
     * @param ?Mark  $mark the severity of the check raised on what it names
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly ?Mark $mark = null,
    ) {}
}
