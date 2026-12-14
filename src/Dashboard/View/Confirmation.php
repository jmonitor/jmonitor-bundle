<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** What is asked before an action runs. */
final class Confirmation
{
    public function __construct(
        public readonly string $title,
        public readonly string $text,
        public readonly string $button,
    ) {}
}
