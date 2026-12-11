<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;

/**
 * @internal what the Overview read of the application in a period
 */
final class OverviewRead
{
    /**
     * @param list<Digest> $digests
     */
    public function __construct(
        public readonly RaisedChecks $raised,
        public readonly array $digests,
    ) {}

    public function isEmpty(): bool
    {
        if ($this->raised->any()) {
            return false;
        }

        foreach ($this->digests as $digest) {
            if (!$digest->empty) {
                return false;
            }
        }

        return true;
    }
}
