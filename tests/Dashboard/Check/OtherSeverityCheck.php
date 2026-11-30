<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\CheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\Finding;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;

/**
 * A check that is another one with a severity of its own.
 */
final class OtherSeverityCheck implements CheckInterface
{
    public function __construct(
        private readonly CheckInterface $check,
        private readonly Severity $severity,
    ) {}

    public function id(): string
    {
        return $this->check->id();
    }

    public function severity(): Severity
    {
        return $this->severity;
    }

    public function screen(): string
    {
        return $this->check->screen();
    }

    public function screenLabel(): string
    {
        return $this->check->screenLabel();
    }

    public function metrics(): array
    {
        return $this->check->metrics();
    }

    public function query(Period $period, int $now): ReportQuery
    {
        return $this->check->query($period, $now);
    }

    public function headline(array $totals): string
    {
        return $this->check->headline($totals);
    }

    public function finding(Report $report, array $totals, Period $period): Finding
    {
        return $this->check->finding($report, $totals, $period);
    }
}
