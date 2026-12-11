<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** A raised check of the application, as the screen that counts it tells it. */
final class CheckLine
{
    /**
     * @param 'warn'|'bad' $tone
     * @param string       $severity the word of its tone
     */
    public function __construct(
        public readonly string $id,
        public readonly string $tone,
        public readonly string $severity,
        public readonly string $headline,
    ) {}
}
