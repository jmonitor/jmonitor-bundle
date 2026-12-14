<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\Confirmation;

/** A screen whose actions ask before they run, in the head of its modal. */
interface ConfirmedActionScreenInterface extends ActionScreenInterface
{
    /** @return ?Confirmation null when the action runs at once */
    public function confirmation(string $action): ?Confirmation;
}
