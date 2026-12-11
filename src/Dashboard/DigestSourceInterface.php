<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\Digest;

interface DigestSourceInterface extends ScreenInterface
{
    public function digest(DigestContext $context): Digest;
}
