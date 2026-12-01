<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class AbsentComponent
{
    /**
     * @param string $reason why it was not found, read on hover and by a screen reader
     */
    public function __construct(
        public readonly string $name,
        public readonly string $reason,
    ) {}
}
