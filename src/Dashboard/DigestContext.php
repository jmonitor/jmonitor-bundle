<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\Report;

/** What the digests of one display share: the reader, the period, the raised checks and the reads that serve several of them. */
final class DigestContext
{
    private const REPEATED = 'queries.repeated';

    private ?Report $repeats = null;
    private bool $repeatsRead = false;

    public function __construct(
        public readonly ReaderInterface $reader,
        public readonly Period $period,
        public readonly int $now,
        public readonly RaisedChecks $raised,
        private readonly ApplicationChecks $checks,
    ) {}

    /** @return 'ok'|'warn'|'bad' the tone of the worst raised check of a screen */
    public function tone(string $screen): string
    {
        return $this->checks->tone($this->raised, $screen);
    }

    /** The report of the repeated queries, read once and only while their check is raised. */
    public function repeats(): ?Report
    {
        if (!$this->repeatsRead) {
            $this->repeatsRead = true;
            $this->repeats = $this->raised->has(self::REPEATED) ? $this->reader->read(RepeatedQueriesCheck::query($this->period, $this->now)) : null;
        }

        return $this->repeats;
    }
}
