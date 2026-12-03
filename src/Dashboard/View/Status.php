<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The title of a page. */
final class Status
{
    public function __construct(
        public readonly string $title,
    ) {}
}
