<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\DigestContext;

interface DigestPartInterface extends SectionInterface
{
    /** @return list<string> the labels of its figures, none when the section records nothing */
    public function digestFigures(): array;

    /** null when the section records nothing */
    public function digestPart(DigestContext $context): ?DigestPart;
}
