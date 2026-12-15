<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The frame of a digest that the page shows before the digest is read. */
final class AwaitedDigest
{
    /**
     * @param string             $id       the id of the screen it opens
     * @param bool               $activity whether the Activity card draws a curve under its title
     * @param list<list<string>> $figures  the labels of the figures shown before its rows, in groups
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly bool $activity = false,
        public readonly array $figures = [],
    ) {}
}
