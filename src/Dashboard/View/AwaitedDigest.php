<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The frame of a digest that the page shows before the digest is read. */
final class AwaitedDigest
{
    /**
     * @param string             $id      the id of the screen it opens
     * @param bool               $curve   whether it draws a curve under its figures
     * @param list<list<string>> $figures the labels of the figures shown before its rows, in groups
     * @param list<CardPart>     $parts   the cards it is made of, without their tables
     * @param ?DigestFace        $face    the one its card will show, without its items
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly bool $curve = false,
        public readonly array $figures = [],
        public readonly array $parts = [],
        public readonly ?DigestFace $face = null,
    ) {}
}
