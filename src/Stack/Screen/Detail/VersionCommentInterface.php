<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;

/**
 * A detail whose component says more of its version than its number.
 */
interface VersionCommentInterface
{
    public function versionComment(InstanceState $instance, int $now): ?string;
}
