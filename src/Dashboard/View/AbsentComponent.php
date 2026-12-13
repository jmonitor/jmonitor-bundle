<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class AbsentComponent
{
    /**
     * @param string $id     the component, or `web-server` when no web server was found
     * @param string $reason why it was not found
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $reason,
    ) {}
}
