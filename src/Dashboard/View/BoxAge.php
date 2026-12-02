<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class BoxAge
{
    /**
     * @param string      $text   such as "read 2 min ago"
     * @param 'warn'|null $tone   set when the values could not be read again
     * @param ?string     $reason read on hover and by a screen reader
     */
    public function __construct(
        public readonly string $text,
        public readonly ?string $tone = null,
        public readonly ?string $reason = null,
    ) {}
}
