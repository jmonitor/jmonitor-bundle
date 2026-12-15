<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;

/** A screen whose activity over the period is drawn in the Activity card of the page, under the title of its digest. */
interface ActivitySourceInterface extends DigestSourceInterface
{
    /** Its tone is the one of its curve, never of its value. */
    public function activity(DigestContext $context): DigestFigure;
}
