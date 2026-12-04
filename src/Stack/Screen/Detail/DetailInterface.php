<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;

interface DetailInterface
{
    /**
     * @param list<Finding> $findings the checks raised on this instance
     * @param bool          $reading  false when nothing more will be read for now: what was never read is left out
     *
     * @return list<FigureBox|Notice|Table|DetailRow> the sections of the component, in their order
     */
    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array;
}
