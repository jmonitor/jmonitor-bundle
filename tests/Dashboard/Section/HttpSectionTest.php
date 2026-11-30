<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Section\HttpSection;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\Check\OtherSeverityCheck;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\TestCase;

final class HttpSectionTest extends TestCase
{
    private const NOW = 1800000000;
    private const CLIENT_ERRORS = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const SERVER_ERRORS = Metric::HTTP_STATUS_PREFIX . '5xx';

    public function testTheSectionDeclaresItself(): void
    {
        $screen = self::section();

        static::assertSame('http', $screen->id());
        static::assertSame('HTTP', $screen->title());
        static::assertSame('Calls your code makes to other sites and APIs through the Symfony HTTP client.', $screen->summary());
        static::assertTrue($screen->isAvailable());
        static::assertSame(
            ['total' => 'desc', 'calls' => 'desc', 'avg' => 'desc', 'max' => 'desc', 'problems' => 'desc'],
            $screen->sorts(),
        );
        static::assertSame(
            ['title' => 'No outgoing call in the last hour.', 'text' => 'Calls made through the http_client service or a scoped client show up here within a few seconds.'],
            $screen->emptyState(Period::OneHour),
        );
        static::assertSame('No outgoing call in the last 24 hours.', $screen->emptyState(Period::OneDay)['title']);
    }

    public function testTheScreenIsUnavailableWithoutTheCapture(): void
    {
        static::assertFalse((new HttpSection(false, new ApplicationChecks([])))->isAvailable());
    }

    public function testEverySortIsComputedByTheDatabaseWithoutACurve(): void
    {
        $sorts = [
            'total' => [Metric::HTTP_DURATION, 'sum'],
            'calls' => [Metric::HTTP_DURATION, 'count'],
            'avg' => [Metric::HTTP_DURATION, 'avg'],
            'max' => [Metric::HTTP_DURATION, 'max'],
            'problems' => [Metric::HTTP_FAILED, 'count'],
        ];

        static::assertSame(array_keys(self::section()->sorts()), array_keys($sorts));

        foreach ($sorts as $sort => [$metric, $field]) {
            foreach (['desc' => true, 'asc' => false] as $direction => $descending) {
                $reader = new FixedReader();
                self::section()->build($reader, Period::SixHours, self::NOW, $sort, $direction, self::raised());

                static::assertCount(1, $reader->queries);
                $query = $reader->queries[0];
                static::assertSame(Family::Http, $query->family);
                static::assertSame(Period::SixHours, $query->period);
                static::assertSame(self::NOW, $query->now);
                static::assertSame($metric, $query->sortMetric, $sort);
                static::assertSame($field, $query->sortField, $sort);
                static::assertSame($descending, $query->descending, $sort . ' ' . $direction);
                static::assertSame(100, $query->limit);
                static::assertNull($query->seriesMetric);
                static::assertSame([], $reader->labelRequests);
                static::assertSame([], $reader->totalRequests);
            }
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        foreach (['4xx', '5xx', 'failed', 'unknown'] as $sort) {
            $reader = new FixedReader();
            self::section()->build($reader, Period::OneHour, self::NOW, $sort, 'desc', self::raised());

            static::assertSame([Metric::HTTP_DURATION, 'sum', true], [$reader->queries[0]->sortMetric, $reader->queries[0]->sortField, $reader->queries[0]->descending], $sort);
        }
    }

    public function testTheCellsOfAHost(): void
    {
        $table = $this->build([self::host('h1', 'api.example.com:8443', 12, 3000.0, 900.0, 2, 1, 3)])->tables[0];
        $row = $table->rows[0];

        static::assertSame(['hosts', 'Hosts', 'host', false], [$table->id, $table->title, $table->noun, $table->titled]);
        static::assertSame(
            [
                ['host', 'Host', false, null, null],
                ['calls', 'Calls', true, 'calls', null],
                ['total', 'Total time', true, 'total', null],
                ['avg', 'Avg', true, 'avg', null],
                ['max', 'Max', true, 'max', 'The slowest call.'],
                ['problems', 'Problems', false, 'problems', null],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition], $table->columns),
        );
        static::assertSame('h1', $row->key);
        static::assertFalse($row->muted);
        static::assertSame(['data-jm-host' => 'api.example.com:8443', 'data-jm-calls' => '12'], $row->attributes);
        static::assertSame(
            ['host' => 'api.example.com:8443', 'calls' => '12', 'total' => '3.0 s', 'avg' => '250 ms', 'max' => '900 ms', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame(['bar', ['share' => '100']], [$row->cells['total']->kind, $row->cells['total']->data]);
        static::assertSame(
            [['3 no answer', 'bad'], ['1 × 5xx', 'warn'], ['2 × 4xx', 'warn']],
            array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $row->cells['problems']->tags),
        );
    }

    public function testAHostWithoutProblemsHasNoTag(): void
    {
        $row = $this->build([self::host('h1', 'api.example.com')])->tables[0]->rows[0];

        static::assertSame(['tags', []], [$row->cells['problems']->kind, $row->cells['problems']->tags]);
    }

    public function testEachKindOfProblemIsTaggedAloneWithoutLink(): void
    {
        $rows = $this->build([
            self::host('h1', 'a.example', 5, 50.0, failures: 1),
            self::host('h2', 'b.example', 5, 40.0, serverErrors: 1200),
            self::host('h3', 'c.example', 5, 30.0, clientErrors: 4),
        ])->tables[0]->rows;

        static::assertSame(
            [[['1 no answer', 'bad']], [['1,200 × 5xx', 'warn']], [['4 × 4xx', 'warn']]],
            array_map(static fn(Row $row): array => array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $row->cells['problems']->tags), $rows),
        );
        foreach ($rows as $row) {
            foreach ($row->cells['problems']->tags as $tag) {
                static::assertSame([null, null], [$tag->path, $tag->table]);
            }
        }
    }

    public function testTheBarIsAShareOfTheLargestTotalShownOtherHostsIncluded(): void
    {
        $other = self::host('ho', Aggregator::OTHER, 40, 4000.0, 300.0, 1, 0, 2);
        $table = $this->build([self::host('h1', 'a.example', 10, 1000.0), self::host('h2', 'b.example', 2, 3000.0)], other: $other, keyCount: 75)->tables[0];

        static::assertSame(['h1', 'h2', 'ho'], array_map(static fn(Row $row): string => $row->key, $table->rows));
        static::assertSame(['25', '75', '100'], array_map(static fn(Row $row): string => $row->cells['total']->data['share'], $table->rows));
        $last = $table->rows[2];
        static::assertTrue($last->muted);
        static::assertSame('Other hosts', $last->cells['host']->text);
        static::assertSame('40', $last->cells['calls']->text);
        static::assertSame(['data-jm-host' => Aggregator::OTHER, 'data-jm-calls' => '40'], $last->attributes);
        static::assertSame(
            [['2 no answer', 'bad'], ['1 × 4xx', 'warn']],
            array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $last->cells['problems']->tags),
        );
        static::assertSame(73, $table->remaining);
    }

    public function testTheTableHasNeitherHeaderNorNotes(): void
    {
        $rows = [self::host('h1', 'a.example')];

        foreach (['total desc', 'total asc', 'calls desc', 'problems desc'] as $order) {
            [$sort, $direction] = explode(' ', $order);
            $table = $this->build($rows, sort: $sort, direction: $direction)->tables[0];

            static::assertSame([false, null, null], [$table->titled, $table->note, $table->footnote], $order);
        }
    }

    public function testSortingByProblemsReordersTheHostsRead(): void
    {
        $rows = [
            self::host('h1', 'a.example', clientErrors: 9),
            self::host('h2', 'b.example', serverErrors: 1),
            self::host('h3', 'c.example', failures: 1),
            self::host('h4', 'd.example', failures: 1, clientErrors: 1),
            self::host('h5', 'e.example'),
            self::host('h6', 'f.example', serverErrors: 1, clientErrors: 3),
            self::host('h0', 'g.example', failures: 1),
        ];
        $other = self::host('ho', Aggregator::OTHER, failures: 50);

        $descending = $this->build($rows, other: $other, sort: 'problems', direction: 'desc')->tables[0]->rows;
        $ascending = $this->build($rows, other: $other, sort: 'problems', direction: 'asc')->tables[0]->rows;

        $hosts = static fn(array $rows): array => array_map(static fn(Row $row): string => $row->cells['host']->text, $rows);
        static::assertSame(['d.example', 'c.example', 'g.example', 'f.example', 'b.example', 'a.example', 'e.example', 'Other hosts'], $hosts($descending));
        static::assertSame(['e.example', 'a.example', 'b.example', 'f.example', 'c.example', 'g.example', 'd.example', 'Other hosts'], $hosts($ascending));
    }

    public function testHostsEqualByProblemsAreSortedByName(): void
    {
        $rows = [
            self::host('h1', 'c.example', failures: 1),
            self::host('h2', 'b.example', serverErrors: 2),
            self::host('h3', 'a.example', failures: 1),
            self::host('h4', 'd.example', serverErrors: 2),
        ];

        $hosts = fn(string $direction): array => array_map(static fn(Row $row): string => $row->cells['host']->text, $this->build($rows, sort: 'problems', direction: $direction)->tables[0]->rows);
        static::assertSame(['a.example', 'c.example', 'b.example', 'd.example'], $hosts('desc'));
        static::assertSame(['b.example', 'd.example', 'a.example', 'c.example'], $hosts('asc'));
    }

    public function testTheOtherSortsKeepTheOrderOfTheDatabase(): void
    {
        $rows = [self::host('h1', 'z.example', failures: 3), self::host('h2', 'a.example')];

        static::assertSame(['z.example', 'a.example'], array_map(static fn(Row $row): string => $row->cells['host']->text, $this->build($rows, sort: 'calls', direction: 'asc')->tables[0]->rows));
    }

    public function testTheTilesAtZero(): void
    {
        $view = $this->build([self::host('h1', 'a.example')], totals: self::totals(0, 0.0, 0, 0, 0));

        static::assertEquals([
            new Tile('Calls', '0', 'Calls your code makes to other sites and APIs through the Symfony HTTP client.'),
            new Tile('Time in calls', '0', 'Time your code waited for other sites.'),
            new Tile('Error responses', '0', 'Answers with a 4xx or 5xx status.'),
            new Tile('No answer', '0', 'Timeouts and network errors.'),
        ], $view->tiles);
    }

    public function testTheTilesOfACalmPeriod(): void
    {
        $view = $this->build([self::host('h1', 'a.example', 68, 6188.0), self::host('h2', 'b.example', 20, 0.4)]);

        static::assertSame([['Calls', '88', null], ['Time in calls', '6.2 s', null], ['Error responses', '0', null], ['No answer', '0', null]], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->tag], $view->tiles));
        static::assertSame('<1 ms', $this->build([self::host('h1', 'a.example', 2, 0.4)])->tiles[1]->value);
    }

    public function testTheProblemsLeadToTheTableSortedByProblemsWithTheSeverityOfTheirCheck(): void
    {
        $view = $this->build(
            [self::host('h1', 'a.example', 12, 3000.0, 900.0, 2, 1, 3)],
            other: self::host('ho', Aggregator::OTHER, 4, 100.0, 50.0, 1, 0, 1),
            keyCount: 4,
            totals: self::totals(250, 10000.0, 6, 4, 5),
        );

        static::assertEquals([
            new Tile('Calls', '250', 'Calls your code makes to other sites and APIs through the Symfony HTTP client.'),
            new Tile('Time in calls', '10 s', 'Time your code waited for other sites.'),
            new Tile('Error responses', '10', 'Answers with a 4xx or 5xx status.', new Tag('Warning', 'warn'), sort: 'http.problems', table: 'hosts'),
            new Tile('No answer', '5', 'Timeouts and network errors.', new Tag('Critical', 'bad'), sort: 'http.problems', table: 'hosts'),
        ], $view->tiles);
    }

    public function testTheProblemTilesCarryTheSeverityOfTheirChecks(): void
    {
        $section = new HttpSection(true, new ApplicationChecks([
            new OtherSeverityCheck(new HttpFailuresCheck(), Severity::Warning),
            new OtherSeverityCheck(new HttpErrorsCheck(), Severity::Critical),
        ]));
        $reader = new FixedReader(self::report([self::host('h1', 'a.example', 5, clientErrors: 1, failures: 1)]));

        $tiles = $section->build($reader, Period::OneHour, self::NOW, 'total', 'desc', self::raised())->tiles;

        static::assertEquals([new Tag('Critical', 'bad'), new Tag('Warning', 'warn')], [$tiles[2]->tag, $tiles[3]->tag]);
    }

    public function testTheOtherHostsCountInTheTiles(): void
    {
        $view = $this->build([self::host('h1', 'a.example', 2)], other: self::host('ho', Aggregator::OTHER, 3, 40.0, 20.0, 1, 1, 1));

        static::assertSame(['5', '60 ms', '2', '1'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
        static::assertSame(['Warning', 'Critical'], [$view->tiles[2]->tag?->text, $view->tiles[3]->tag?->text]);
    }

    public function testEachProblemTileIsRaisedAlone(): void
    {
        $errors = $this->build([self::host('h1', 'a.example', 5, clientErrors: 1)]);
        $failures = $this->build([self::host('h1', 'a.example', 5, failures: 1)]);

        static::assertSame(['Warning', null], [$errors->tiles[2]->tag?->text, $errors->tiles[3]->tag]);
        static::assertSame([null, null], [$errors->tiles[3]->sort, $errors->tiles[3]->table]);
        static::assertSame([null, 'Critical'], [$failures->tiles[2]->tag, $failures->tiles[3]->tag?->text]);
        static::assertSame([null, null], [$failures->tiles[2]->sort, $failures->tiles[2]->table]);
    }

    public function testTheViewIsTilesAndOneTableWithoutCardsBriefChecksNorGuide(): void
    {
        $view = $this->build([self::host('h1', 'a.example', 5, failures: 2, serverErrors: 1)], raised: self::raised(failures: true, errors: true));

        static::assertSame([], $view->cards);
        static::assertCount(1, $view->tables);
        static::assertCount(4, $view->tiles);
        static::assertSame([null, null, null, null], [$view->brief, $view->checks, $view->guide, $view->lead]);
    }

    public function testTheSectionReadsNothingMore(): void
    {
        foreach (array_keys(self::section()->sorts()) as $sort) {
            $reader = new FixedReader(self::report([self::host('h1', 'a.example', 5, failures: 2, serverErrors: 1)]));

            self::section()->build($reader, Period::OneHour, self::NOW, $sort, 'desc', self::raised(failures: true, errors: true));

            static::assertCount(1, $reader->queries, $sort);
            static::assertSame([], $reader->totalRequests, $sort);
            static::assertSame([], $reader->labelRequests, $sort);
        }
    }

    public function testAnEmptyPeriodShowsItsTilesAndATableWithoutRow(): void
    {
        $view = $this->build([]);

        static::assertTrue($view->isEmpty());
        static::assertSame([], $view->tables[0]->rows);
        static::assertSame([['Calls', '0'], ['Time in calls', '0'], ['Error responses', '0'], ['No answer', '0']], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value], $view->tiles));
        static::assertSame([null, null, null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, $view->tiles));
        static::assertNull($view->brief);
        static::assertFalse($this->build([self::host('h1', 'a.example')])->isEmpty());
    }

    private static function section(): HttpSection
    {
        return new HttpSection(true, new ApplicationChecks([new HttpFailuresCheck(), new HttpErrorsCheck()]));
    }

    private static function raised(bool $failures = false, bool $errors = false): RaisedChecks
    {
        $checks = array_filter(['http.failures' => $failures ? new HttpFailuresCheck() : null, 'http.errors' => $errors ? new HttpErrorsCheck() : null]);

        return new RaisedChecks($checks, self::totals(10, 0.0, 3, 1, 2), Period::OneHour);
    }

    /**
     * @param list<ReportRow>                 $rows
     * @param array<string, MetricValue>|null $totals null for the totals of the rows
     */
    private function build(
        array $rows,
        ?ReportRow $other = null,
        ?int $keyCount = null,
        ?array $totals = null,
        string $sort = 'total',
        string $direction = 'desc',
        ?RaisedChecks $raised = null,
    ): ScreenView {
        return self::section()->build(new FixedReader(self::report($rows, $other, $keyCount, $totals)), Period::OneHour, self::NOW, $sort, $direction, $raised ?? self::raised());
    }

    /**
     * @param list<ReportRow>                 $rows
     * @param array<string, MetricValue>|null $totals null for the totals of the rows
     */
    private static function report(array $rows, ?ReportRow $other = null, ?int $keyCount = null, ?array $totals = null): Report
    {
        $all = [...$rows, ...($other === null ? [] : [$other])];
        $totals ??= self::totals(
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::HTTP_DURATION), $all)),
            array_sum(array_map(static fn(ReportRow $row): float => $row->sum(Metric::HTTP_DURATION), $all)),
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(self::CLIENT_ERRORS), $all)),
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(self::SERVER_ERRORS), $all)),
            array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::HTTP_FAILED), $all)),
        );

        return new Report($rows, $other, $keyCount ?? \count($rows), [], $all === [] ? [] : $totals);
    }

    /** @return array<string, MetricValue> */
    private static function totals(int $calls, float $totalMs, int $clientErrors, int $serverErrors, int $failures): array
    {
        return [
            Metric::HTTP_DURATION => new MetricValue($calls, $totalMs, 0.0),
            self::CLIENT_ERRORS => new MetricValue($clientErrors, 0.0, 0.0),
            self::SERVER_ERRORS => new MetricValue($serverErrors, 0.0, 0.0),
            Metric::HTTP_FAILED => new MetricValue($failures, 0.0, 0.0),
        ];
    }

    private static function host(
        string $hash,
        string $host,
        int $calls = 1,
        float $totalMs = 20.0,
        float $maxMs = 20.0,
        int $clientErrors = 0,
        int $serverErrors = 0,
        int $failures = 0,
    ): ReportRow {
        $metrics = [Metric::HTTP_DURATION => new MetricValue($calls, $totalMs, $maxMs)];
        foreach ([self::CLIENT_ERRORS => $clientErrors, self::SERVER_ERRORS => $serverErrors, Metric::HTTP_FAILED => $failures] as $metric => $count) {
            if ($count > 0) {
                $metrics[$metric] = new MetricValue($count, 0.0, 0.0);
            }
        }

        return new ReportRow($hash, $host, $host, $metrics);
    }
}
