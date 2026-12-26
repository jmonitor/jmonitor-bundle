<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;

/**
 * What runs the application, as a screen outside the stack shows it.
 */
interface StackGlanceInterface
{
    /**
     * @param bool          $refresh the screen is asked again for a page already shown: the slow reads may start
     * @param ?RecentMemory $memory  null when the storage cannot be read
     */
    public function glance(bool $refresh = false, ?RecentMemory $memory = null): StackGlance;
}
