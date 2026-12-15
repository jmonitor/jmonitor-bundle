<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** A card the page does not have because the application lacks what it needs. */
final class AbsentDigest
{
    /**
     * @param string $reason  what the application lacks
     * @param bool   $enabled whether its recording option is on: the page does not mention a card that was turned off
     */
    public function __construct(
        public readonly string $title,
        public readonly string $reason,
        public readonly bool $enabled,
    ) {}
}
