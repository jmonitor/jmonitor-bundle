<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\DigestContext;

interface DigestPartInterface extends SectionInterface
{
    /** null when the section records nothing */
    public function digestPart(DigestContext $context): ?DigestPart;
}
