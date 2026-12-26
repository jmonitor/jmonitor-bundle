<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Storage\Dbal\AggregatesTable;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class ApplicationChecks
{
    /** @var array<string, CheckInterface> by id */
    private readonly array $checks;

    /** @var array<string, true> */
    private readonly array $ignored;

    /**
     * @param iterable<CheckInterface> $checks
     * @param list<string>             $ignored ids of the checks to silence, or "id:name" for one name of a check
     */
    public function __construct(iterable $checks, array $ignored = [])
    {
        $byId = [];

        foreach ($checks as $check) {
            $byId[$check->id()] = $check;
        }

        $this->checks = $byId;
        $this->ignored = array_fill_keys($ignored, true);
    }

    /** @param ?string $name what the check judges, a cache pool for instance; null for the check as a whole */
    public function isIgnored(string $id, ?string $name = null): bool
    {
        return isset($this->ignored[$id]) || ($name !== null && isset($this->ignored[$id . ':' . $name]));
    }

    /** null when no check has this id, or when it is silenced */
    public function severity(string $id): ?Severity
    {
        return isset($this->checks[$id]) && !$this->isIgnored($id) ? $this->checks[$id]->severity() : null;
    }

    /** the id of the screen that details it, null when no check has this id */
    public function screen(string $id): ?string
    {
        return isset($this->checks[$id]) ? $this->checks[$id]->screen() : null;
    }

    /** The line of a check that a count of the screen raises; null at zero, when no check has this id or when it is silenced. */
    public function line(string $id, int $count): ?CheckLine
    {
        if ($count <= 0 || !isset($this->checks[$id]) || $this->isIgnored($id)) {
            return null;
        }

        $check = $this->checks[$id];

        return new CheckLine($id, $check->severity()->tone(), $check->severity()->label(), $check->headline($count));
    }

    /**
     * @param list<string> $more metric types read in the same statement, whose totals the result gives too
     */
    public function raised(ReaderInterface $reader, Period $period, int $now, array $more = []): RaisedChecks
    {
        $metrics = [];
        $keyed = [];

        foreach ($this->checks as $check) {
            array_push($metrics, ...$check->metrics());

            if ($check instanceof KeyedCheckInterface) {
                array_push($keyed, ...$check->metrics());
            }
        }

        array_push($metrics, ...$more);

        if ($metrics === []) {
            return new RaisedChecks([], []);
        }

        $read = $reader->totals($period, $now, array_values(array_unique($metrics)), array_values(array_unique($keyed)));
        $totals = $read->types;
        $raised = [];

        foreach ($this->checks as $id => $check) {
            if ($check instanceof KeyedCheckInterface) {
                if ($check->raisedBy($this->withoutIgnored($id, array_intersect_key($read->keys, array_flip($check->metrics()))))) {
                    $raised[$id] = $check;
                }

                continue;
            }

            foreach ($check->metrics() as $metric) {
                if (($totals[$metric]->count ?? 0) > 0) {
                    $raised[$id] = $check;

                    break;
                }
            }
        }

        return new RaisedChecks(array_diff_key($raised, $this->ignored), $totals, array_intersect_key($raised, $this->ignored));
    }

    /**
     * @param array<string, array<string, MetricValue>> $keys metric type => key hash => total
     *
     * @return array<string, array<string, MetricValue>>
     */
    private function withoutIgnored(string $id, array $keys): array
    {
        $hashes = [];

        foreach (array_map('strval', array_keys($this->ignored)) as $ignored) {
            if (str_starts_with($ignored, $id . ':')) {
                $hashes[AggregatesTable::keyHash(substr($ignored, \strlen($id) + 1))] = true;
            }
        }

        return $hashes === [] ? $keys : array_map(static fn(array $values): array => array_diff_key($values, $hashes), $keys);
    }

    /**
     * @return 'ok'|'warn'|'bad' the tone of the worst check of the screen that is raised
     */
    public function tone(RaisedChecks $raised, string $screen): string
    {
        $tone = 'ok';

        foreach ($this->checks as $id => $check) {
            if ($check->screen() !== $screen || !$raised->has($id)) {
                continue;
            }

            if ($check->severity() === Severity::Critical) {
                return 'bad';
            }

            $tone = 'warn';
        }

        return $tone;
    }
}
