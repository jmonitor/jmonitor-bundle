<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class ApplicationChecks
{
    /** @var array<string, CheckInterface> by id */
    private readonly array $checks;

    /** @param iterable<CheckInterface> $checks */
    public function __construct(iterable $checks)
    {
        $byId = [];

        foreach ($checks as $check) {
            $byId[$check->id()] = $check;
        }

        $this->checks = $byId;
    }

    /** null when no check has this id */
    public function severity(string $id): ?Severity
    {
        return isset($this->checks[$id]) ? $this->checks[$id]->severity() : null;
    }

    /** the id of the screen that details it, null when no check has this id */
    public function screen(string $id): ?string
    {
        return isset($this->checks[$id]) ? $this->checks[$id]->screen() : null;
    }

    /** The line of a check that a count of the screen raises; null at zero, or when no check has this id. */
    public function line(string $id, int $count): ?CheckLine
    {
        if ($count <= 0 || !isset($this->checks[$id])) {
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
                if ($check->raisedBy(array_intersect_key($read->keys, array_flip($check->metrics())))) {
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

        return new RaisedChecks($raised, $totals);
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
