<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

/**
 * A screen that takes the place of the Overview under the top bar, as a page of its own.
 */
interface TabScreenInterface extends ScreenInterface
{
    /** Whether what it shows changes with the period of the page. */
    public function readsPeriod(): bool;
}
