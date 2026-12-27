<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/** A screen whose tables show their first rows until their reader asks for the others. */
interface ExpandingScreenInterface extends HidingScreenInterface
{
    /** The query parameter that lists the tables shown whole, separated by commas. */
    public const WHOLE = 'all';

    /**
     * @param list<string> $hidden
     * @param list<string> $whole  the tables asked whole, whatever they name: those the screen folds are told by the query of its view
     */
    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, array $hidden = [], array $whole = []): ScreenView;
}
