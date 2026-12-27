<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\HidingScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Donut;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Heading;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareList;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * @internal the cards of the Queries screen: the queries by statement, where their time goes, the slow ones and the repeated ones
 */
final class QueriesDetail
{
    /** What is left once the four statements are counted, drawn after them. */
    public const OTHER = 'other';
    private const ENTRY_POINTS = 5;
    private const SQL_TIMES = [
        Family::Request->value => Metric::REQUEST_SQL_TIME,
        Family::Command->value => Metric::COMMAND_SQL_TIME,
        Family::Message->value => Metric::MESSAGE_SQL_TIME,
    ];

    public function __construct(
        private readonly int $slowThresholdMs,
        private readonly int $nPlusOneThreshold,
    ) {}

    /** @return list<string> the series its plot of the statements draws, in their order */
    public static function statements(): array
    {
        return [...array_keys(Entry::STATEMENT_ATTRIBUTES), self::OTHER];
    }

    /** @return non-empty-list<string> the metric types its plots read bucket by bucket */
    public static function metrics(): array
    {
        return [
            Metric::QUERY_DURATION,
            Metric::QUERY_SLOW,
            Metric::NPLUS1_CALLS,
            ...array_map(static fn(string $statement): string => Metric::STATEMENT_PREFIX . $statement, array_keys(Entry::STATEMENT_ATTRIBUTES)),
        ];
    }

    /**
     * @param Report       $report   the queries of the period
     * @param ?Report      $repeats  the repeated queries, null when none was found
     * @param Timeline     $timeline the values of metrics() in each bucket
     * @param list<string> $hidden   the statements left out of the plot
     * @param ?Mark        $slow     the mark of the check the slow queries raise
     * @param ?Mark        $repeated the mark of the check the repeated queries raise
     * @param string       $slowQueries how many different queries were slow, as it is written
     * @param ?Table       $slowest  the slow queries, null when none is listed
     * @param ?Table       $repeatedQueries the repeated queries, null when none is listed
     *
     * @return list<Heading|DetailRow|Table>
     */
    public function rows(ReaderInterface $reader, Report $report, ?Report $repeats, Timeline $timeline, Period $period, int $now, array $hidden, ?Mark $slow, ?Mark $repeated, string $slowQueries, ?Table $slowest, ?Table $repeatedQueries): array
    {
        $interval = DetailFigures::interval($timeline->bucketSeconds);
        $queries = $report->totals[Metric::QUERY_DURATION]->count ?? 0;
        $time = $report->totals[Metric::QUERY_DURATION]->sum ?? 0.0;

        return [
            new Heading('queries-activity', 'Activity'),
            new DetailRow([
                self::activity($timeline, $period, $interval),
                self::plotted('queries-activity-plot', 'Queries per ' . $interval, self::statementPlot($timeline, $hidden)),
            ]),
            new DetailRow([
                self::entryPoints($reader, $period, $now, $time),
                new DetailCard('queries-config', 'Config', [new DetailZone([new FigureList([
                    new Figure('sql.slow_threshold', Format::duration($this->slowThresholdMs), setting: true),
                    new Figure('sql.n_plus_one_threshold', Format::number($this->nPlusOneThreshold), setting: true),
                ])])], aside: true),
            ]),
            new Heading('queries-slow', 'Slow queries', $slow),
            new DetailRow([
                $this->slow($report, $queries, $slowQueries),
                self::plotted('queries-slow-plot', 'Slow queries per ' . $interval, new Plot(
                    'queries-slow',
                    'Slow queries',
                    Plot::BARS,
                    [new PlotSeries('slow', 'Slow queries', $timeline->counts(Metric::QUERY_SLOW))],
                    $timeline->lastBucket,
                    $timeline->bucketSeconds,
                )),
            ]),
            ...($slowest === null ? [] : [$slowest]),
            new Heading('queries-repeats', 'Repeated queries (N+1)', $repeated),
            new DetailRow([
                $this->repeated($repeats, $queries),
                self::plotted('queries-repeats-plot', 'Queries in repeats per ' . $interval, new Plot(
                    'queries-repeats',
                    'Queries in repeats',
                    Plot::BARS,
                    [new PlotSeries('repeats', 'Queries in repeats', self::sums($timeline, Metric::NPLUS1_CALLS))],
                    $timeline->lastBucket,
                    $timeline->bucketSeconds,
                )),
            ]),
            ...($repeatedQueries === null ? [] : [$repeatedQueries]),
        ];
    }

    /** @return array<string, list<int>> statement => its queries in each bucket, what the four statements leave under OTHER */
    private static function byStatement(Timeline $timeline): array
    {
        $counts = [];
        $rest = $timeline->counts(Metric::QUERY_DURATION);

        foreach (array_keys(Entry::STATEMENT_ATTRIBUTES) as $statement) {
            $counts[$statement] = $timeline->counts(Metric::STATEMENT_PREFIX . $statement);

            foreach ($counts[$statement] as $rank => $count) {
                $rest[$rank] = max(0, $rest[$rank] - $count);
            }
        }

        return $counts + [self::OTHER => $rest];
    }

    private static function activity(Timeline $timeline, Period $period, string $interval): DetailCard
    {
        $buckets = $timeline->counts(Metric::QUERY_DURATION);
        $queries = array_sum($buckets);
        $shares = [];

        foreach (self::byStatement($timeline) as $statement => $counts) {
            $count = array_sum($counts);

            if ($statement !== self::OTHER || $count > 0) {
                $percent = $count * 100 / max(1, $queries);
                $shares[] = new ShareLine($statement, self::name($statement), $count, Format::number($count), $percent, DetailFigures::share($percent), hint: $statement === self::OTHER ? 'Any other statement, and the queries whose text was not read.' : null);
            }
        }

        $peak = max(0, ...$buckets);

        return new DetailCard('queries-activity', 'Activity', [new DetailZone([new Donut('Queries', Format::number($queries), $queries === 1 ? 'query' : 'queries', $shares, [
            new Figure('Average rate', DetailFigures::perMinute($queries * 60 / $period->value), 'Over the whole period.'),
            new Figure('Peak', DetailFigures::perMinute($peak * 60 / $timeline->bucketSeconds), 'The busiest ' . $interval . '.'),
        ])])], untitled: true);
    }

    /** @param list<string> $hidden */
    private static function statementPlot(Timeline $timeline, array $hidden): Plot
    {
        $series = [];

        foreach (self::byStatement($timeline) as $statement => $counts) {
            if ($statement !== self::OTHER || array_sum($counts) > 0) {
                $series[] = new PlotSeries($statement, self::name($statement), $counts, hidden: \in_array($statement, $hidden, true));
            }
        }

        return new Plot('queries-statements', 'Queries by statement', Plot::LINES, $series, $timeline->lastBucket, $timeline->bucketSeconds, parameter: HidingScreenInterface::PARAMETER, tall: true);
    }

    /** @param float $time the SQL time of the period, in ms */
    private static function entryPoints(ReaderInterface $reader, Period $period, int $now, float $time): DetailCard
    {
        $times = [];

        foreach (self::SQL_TIMES as $family => $metric) {
            $report = $reader->read(new ReportQuery($period, $now, Family::from($family), metrics: [$metric]));

            foreach ($report->rows as $row) {
                if ($row->sum($metric) > 0) {
                    $times[] = [$row->key, $row->sum($metric)];
                }
            }
        }

        usort($times, static fn(array $a, array $b): int => $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]));
        $lines = [];

        foreach (\array_slice($times, 0, self::ENTRY_POINTS) as [$name, $spent]) {
            $percent = min(100.0, $spent * 100 / max(1.0, $time));
            $lines[] = new ShareLine('plain', $name, (int) ceil($spent), Format::duration($spent), $percent, DetailFigures::share($percent));
        }

        return new DetailCard(
            'queries-entry-points',
            'Where the SQL time goes',
            $lines === [] ? [] : [new DetailZone([new ShareList('SQL time by request, command and message', $lines)])],
            weight: 2,
            hint: 'The requests, commands and messages that spent the most time in SQL, each with its share of the SQL time.',
        );
    }

    private function slow(Report $report, int $queries, string $slowQueries): DetailCard
    {
        $slow = $report->totals[Metric::QUERY_SLOW]->count ?? 0;

        return new DetailCard('queries-slow', 'Slow queries', [new DetailZone([
            new BigValue(Format::duration($this->slowThresholdMs) . ' or more', Format::number($slow), labelled: true),
            new FigureList([
                new Figure('Share of the queries', DetailFigures::share($slow * 100 / max(1, $queries))),
                new Figure('Distinct queries', $slowQueries, 'How many different queries were slow at least once.'),
                new Figure('Slowest', Format::duration($report->totals[Metric::QUERY_DURATION]->max ?? 0.0)),
            ]),
        ])], untitled: true);
    }

    private function repeated(?Report $repeats, int $queries): DetailCard
    {
        $count = $repeats === null ? 0 : RepeatedQueriesCheck::count($repeats);
        $run = 0.0;
        $most = 0.0;

        foreach ($repeats === null ? [] : [...$repeats->rows, ...($repeats->other === null ? [] : [$repeats->other])] as $row) {
            $run += $row->sum(Metric::NPLUS1_CALLS);
            $most = max($most, $row->max(Metric::NPLUS1_CALLS));
        }

        return new DetailCard('queries-repeats', 'Repeated queries', [new DetailZone([
            new BigValue('repeated ' . ($count === 1 ? 'query' : 'queries'), Format::number($count), labelled: true, hint: 'The same SELECT ' . $this->nPlusOneThreshold . ' times or more in one request, command, message or task.'),
            new FigureList([
                new Figure('Share of the queries', DetailFigures::share($run * 100 / max(1, $queries)), 'The queries run by those repeats.'),
                new Figure('Queries run', Format::number($run), 'By those repeats.'),
                new Figure('Most repeats at once', Format::number($most), 'In one request, command, message or task.'),
            ]),
        ])], untitled: true);
    }

    /** @return list<float> */
    private static function sums(Timeline $timeline, string $type): array
    {
        $sums = [];

        for ($rank = 0; $rank < $timeline->length; ++$rank) {
            $sums[] = $timeline->at($type, $rank)->sum ?? 0.0;
        }

        return $sums;
    }

    private static function name(string $statement): string
    {
        return $statement === self::OTHER ? 'Other' : strtoupper($statement);
    }

    private static function plotted(string $key, string $title, Plot $plot): DetailCard
    {
        return new DetailCard($key, $title, [new DetailZone([$plot])], weight: 2);
    }
}
