<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Metric;

enum RateSource
{
    case Delta;
    case SinceStart;
    case Unavailable;
    /** No value yet: a later sample gives it. */
    case Pending;
}
