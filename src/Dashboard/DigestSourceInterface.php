<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\Digest;

interface DigestSourceInterface extends ScreenInterface
{
    /** The name of its card on the page, known before its digest is read. */
    public function digestTitle(): string;

    /** @return list<list<string>> the labels of the figures of its card, in groups, known before its digest is read */
    public function digestFigures(): array;

    public function digest(DigestContext $context): Digest;
}
