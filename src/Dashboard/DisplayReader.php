<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/** The reader of one display: a report or totals asked twice are read once, and a read that threw is remembered. */
final class DisplayReader implements ReaderInterface
{
    /** @var array<string, Report> */
    private array $reports = [];

    /** @var array<string, Totals> */
    private array $totals = [];

    private bool $failed = false;

    public function __construct(private readonly ReaderInterface $reader) {}

    public function read(ReportQuery $query): Report
    {
        return $this->reports[serialize($query)] ??= $this->guarded(fn(): Report => $this->reader->read($query));
    }

    public function labels(array $keys): array
    {
        return $this->guarded(fn(): array => $this->reader->labels($keys));
    }

    public function totals(Period $period, int $now, array $metricTypes, array $keyed = []): Totals
    {
        return $this->totals[serialize([$period, $now, $metricTypes, $keyed])] ??= $this->guarded(fn(): Totals => $this->reader->totals($period, $now, $metricTypes, $keyed));
    }

    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function guarded(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            $this->failed = true;

            throw $e;
        }
    }
}
