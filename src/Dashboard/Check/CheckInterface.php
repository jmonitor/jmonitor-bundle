<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;

interface CheckInterface
{
    public function id(): string;

    public function severity(): Severity;

    /** the id of the screen that details it, whose tab carries its badge */
    public function screen(): string;

    public function screenLabel(): string;

    /** @return non-empty-list<string> raised when one of these metric types counts an entry in the period */
    public function metrics(): array;

    /**
     * its title told by the totals alone
     *
     * @param array<string, MetricValue> $totals those of metrics()
     */
    public function headline(array $totals): string;
}
