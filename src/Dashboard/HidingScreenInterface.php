<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/** A screen whose plots leave out the series its reader hid. */
interface HidingScreenInterface extends StorageScreenInterface
{
    /** The query parameter that lists the hidden series, separated by commas. */
    public const PARAMETER = 'hide';

    /** @param list<string> $hidden the series asked hidden, whatever they name: those the screen draws are told by the query of its view */
    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, array $hidden = []): ScreenView;
}
