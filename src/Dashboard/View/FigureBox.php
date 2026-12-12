<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * The box of a detail that says a collector other than the main one was never read.
 */
final class FigureBox
{
    /**
     * @param string $title only heard by a screen reader
     */
    private function __construct(
        public readonly string $title,
    ) {}

    public static function beingRead(string $title): self
    {
        return new self($title);
    }
}
