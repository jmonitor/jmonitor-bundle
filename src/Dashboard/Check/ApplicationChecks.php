<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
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
            return new RaisedChecks([], [], $period);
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

        return new RaisedChecks($raised, $totals, $period);
    }

    /**
     * @param ?list<string> $ids the checks wanted among those of the screen, all of them when null
     *
     * @return list<CardMessage> the headline of each check of the screen that is raised, the critical ones first
     */
    public function messages(RaisedChecks $raised, string $screen, ?array $ids = null): array
    {
        $critical = [];
        $others = [];

        foreach ($this->checks as $id => $check) {
            if ($check->screen() !== $screen || !$raised->has($id) || ($ids !== null && !\in_array($id, $ids, true))) {
                continue;
            }

            $message = new CardMessage($check->headline($raised->totals($id)), $check->severity()->tone());

            if ($check->severity() === Severity::Critical) {
                $critical[] = $message;
            } else {
                $others[] = $message;
            }
        }

        return [...$critical, ...$others];
    }
}
