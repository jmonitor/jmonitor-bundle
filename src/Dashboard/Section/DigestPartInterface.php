<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;

interface DigestPartInterface extends SectionInterface
{
    /** Whether the section records something, and so has its part of the digest. */
    public function hasDigest(): bool;

    /** @return DigestFace::* the kind of the face of its card, known before it is read */
    public function digestFace(): string;

    /** @param string $card what the sort chosen for its table is kept under */
    public function digestPart(DigestContext $context, string $card): DigestPart;
}
