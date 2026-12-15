<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSort;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\Read\Report;

/** What the digests of one display share: the reader, the period, the raised checks, the sorts chosen and the reads that serve several of them. */
final class DigestContext
{
    private const REPEATED = 'queries.repeated';

    private ?Report $repeats = null;
    private bool $repeatsRead = false;

    /** @var ?array<string, string> */
    private ?array $repeatedQueries = null;

    /** @param array<string, array{string, 'asc'|'desc'}> $sorts the sort chosen for each card, by the id of its screen */
    public function __construct(
        public readonly ReaderInterface $reader,
        public readonly Period $period,
        public readonly int $now,
        public readonly RaisedChecks $raised,
        private readonly ApplicationChecks $checks,
        private readonly array $sorts = [],
    ) {}

    /**
     * The sort chosen for the card of a screen while one of its columns has it, or else the default one.
     *
     * @param list<Column> $columns
     */
    public function sort(string $screen, array $columns, string $default): CardSort
    {
        [$sort, $direction] = $this->sorts[$screen] ?? [null, 'desc'];

        foreach ($columns as $column) {
            if ($sort !== null && $column->sort === $sort) {
                return new CardSort($sort, $direction, true);
            }
        }

        return new CardSort($default);
    }

    /** @return 'ok'|'warn'|'bad' the tone of the worst raised check of a screen */
    public function tone(string $screen): string
    {
        return $this->checks->tone($this->raised, $screen);
    }

    /**
     * The checks its tiles raise that belong to the screen, each leading to what raised it.
     *
     * @param list<Tile> $tiles
     * @param ?string    $anchor where they lead in its modal, in place of the table each tile names
     *
     * @return list<Alert>
     */
    public function alerts(string $screen, string $source, array $tiles, ?string $anchor = null): array
    {
        $alerts = [];

        foreach ($tiles as $tile) {
            $line = $tile->check;

            if ($line === null || $this->checks->screen($line->id) !== $screen) {
                continue;
            }

            $alerts[] = new Alert(
                $line->id,
                $line->tone,
                $line->headline,
                $source,
                $screen,
                $tile->sort === null ? [] : ['sort' => $tile->sort, 'dir' => 'desc'],
                $anchor ?? ($tile->table === null ? null : 'jm-' . $tile->table . '-wrap'),
            );
        }

        return $alerts;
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

    /** @return array<string, string> query id => SQL text of the repeated queries, read once */
    public function repeatedQueries(): array
    {
        $repeats = $this->repeats();

        return $this->repeatedQueries ??= $repeats === null ? [] : RepeatedQueriesCheck::texts($this->reader, $repeats);
    }
}
