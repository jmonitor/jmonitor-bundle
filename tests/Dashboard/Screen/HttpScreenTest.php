<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Screen\HttpScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheet;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\Check\OtherSeverityCheck;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\TestCase;

final class HttpScreenTest extends TestCase
{
    private const NOW = 1800000000;
    private const CLIENT_ERRORS = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const SERVER_ERRORS = Metric::HTTP_STATUS_PREFIX . '5xx';

    public function testTheScreenDeclaresItself(): void
    {
        $screen = self::screen();

        static::assertSame('http', $screen->id());
        static::assertSame('HTTP', $screen->label());
        static::assertTrue($screen->isAvailable());
        static::assertSame(
            ['problems' => 'desc', 'calls' => 'desc', 'total' => 'desc', 'avg' => 'desc', 'max' => 'desc'],
            $screen->sorts(),
        );
    }

    public function testTheScreenIsUnavailableWithoutTheCapture(): void
    {
        static::assertFalse((new HttpScreen(false, new ApplicationChecks([])))->isAvailable());
    }

    public function testEverySortIsComputedByTheDatabaseWithoutACurve(): void
    {
        $sorts = [
            'problems' => [Metric::HTTP_FAILED, 'count'],
            'calls' => [Metric::HTTP_DURATION, 'count'],
            'total' => [Metric::HTTP_DURATION, 'sum'],
            'avg' => [Metric::HTTP_DURATION, 'avg'],
            'max' => [Metric::HTTP_DURATION, 'max'],
        ];

        static::assertSame(array_keys(self::screen()->sorts()), array_keys($sorts));

        foreach ($sorts as $sort => [$metric, $field]) {
            foreach (['desc' => true, 'asc' => false] as $direction => $descending) {
                $reader = new FixedReader();
                self::screen()->build($reader, Period::SixHours, self::NOW, $sort, $direction);

                static::assertCount(1, $reader->queries);
                $query = $reader->queries[0];
                static::assertSame(Family::Http, $query->family);
                static::assertSame(Period::SixHours, $query->period);
                static::assertSame(self::NOW, $query->now);
                static::assertSame($metric, $query->sortMetric, $sort);
                static::assertSame($field, $query->sortField, $sort);
                static::assertSame($descending, $query->descending, $sort . ' ' . $direction);
                static::assertSame(50, $query->limit);
                static::assertSame($sort === 'problems' ? [[Metric::HTTP_STATUS_PREFIX . '5xx', 'count'], [Metric::HTTP_STATUS_PREFIX . '4xx', 'count']] : [], $query->then, $sort);
                static::assertSame([Metric::HTTP_DURATION, 'avg'], $query->tie, $sort);
                static::assertNull($query->seriesMetric);
                static::assertSame([], $reader->labelRequests);
                static::assertSame([], $reader->totalRequests);
                static::assertSame([], $reader->keyTimelineRequests, 'no host, no bucket to read');
            }
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        foreach (['4xx', '5xx', 'failed', 'unknown'] as $sort) {
            $reader = new FixedReader();
            self::screen()->build($reader, Period::OneHour, self::NOW, $sort, 'desc');

            static::assertSame([Metric::HTTP_FAILED, 'count', true], [$reader->queries[0]->sortMetric, $reader->queries[0]->sortField, $reader->queries[0]->descending], $sort);
        }
    }

    public function testAHostIsASheet(): void
    {
        $view = $this->build([self::host('h1', 'api.example.com:8443', 12, 3000.0, 900.0, 2, 1, 3)]);
        $sheets = self::sheets($view);
        $sheet = $sheets->sheets[0];

        static::assertSame([], $view->tables);
        static::assertSame(['hosts', 'Hosts', 'Average time of a call', 'avg', 'duration'], [$sheets->id, $sheets->title, $sheets->figure, $sheets->unit, $sheets->measure]);
        static::assertSame(['calls' => 'Calls', 'total' => 'Total time', 'avg' => 'Avg', 'max' => 'Max', 'problems' => 'Problems'], $sheets->sorts);
        static::assertSame(['ok' => 'Answered', 'warn' => '4xx or 5xx', 'bad' => 'No answer'], $sheets->states);
        static::assertSame([Period::OneHour->bucketFor(self::NOW), 60, 60], [$sheets->lastBucket, $sheets->bucketSeconds, $sheets->length]);
        static::assertSame(['h1', 'api.example.com:8443', 'bad', '250 ms'], [$sheet->key, $sheet->name, $sheet->tone, $sheet->value]);
        static::assertSame(['data-jm-host' => 'api.example.com:8443', 'data-jm-calls' => '12'], $sheet->attributes);
        static::assertSame(
            [['Calls', '12', null], ['Max', '900 ms', 'The slowest call.'], ['Total', '3.0 s', 'Time your code waited for this host.']],
            array_map(static fn(Figure $fact): array => [$fact->label, $fact->value, $fact->hint], $sheet->facts),
        );
        static::assertSame(
            [['3 no answer', 'bad'], ['1 × 5xx', 'warn'], ['2 × 4xx', 'warn']],
            array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $sheet->tags),
        );
    }

    public function testASheetDrawsTheAverageOfEachBucketAndTellsWhatWentWrongInIt(): void
    {
        $reader = new FixedReader(self::report([self::host('h1', 'a.example', 6, 900.0, 400.0, 2, 1, 1), self::host('h2', 'b.example', 3, 30.0)]));
        $reader->keyTimelines = [
            Metric::HTTP_DURATION => [new KeyTimeline('h1', 'a.example', [57 => 2, 59 => 4], 400.0, [57 => 100.0, 59 => 800.0]), new KeyTimeline('h2', 'b.example', [0 => 3], 10.0, [0 => 30.0])],
            Metric::HTTP_FAILED => [new KeyTimeline('h1', 'a.example', [59 => 1], 0.0)],
            self::SERVER_ERRORS => [new KeyTimeline('h1', 'a.example', [57 => 1], 0.0)],
            self::CLIENT_ERRORS => [new KeyTimeline('h1', 'a.example', [59 => 2], 0.0)],
        ];

        [$first, $second] = self::sheets(self::screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc'))->sheets;

        static::assertSame([57 => 50.0, 59 => 200.0], array_filter($first->values, static fn(?float $value): bool => $value !== null));
        static::assertCount(60, $first->values);
        static::assertSame([57 => ['tone' => 'warn', 'text' => '1 × 5xx'], 59 => ['tone' => 'bad', 'text' => '1 no answer · 2 × 4xx']], $first->problems);
        static::assertSame([[0 => 10.0], []], [array_filter($second->values, static fn(?float $value): bool => $value !== null), $second->problems]);
    }

    public function testOnlyTheBucketsOfTheHostsShownAsSheetsAreRead(): void
    {
        $hosts = array_map(static fn(int $rank): ReportRow => self::host('h' . $rank, 'host-' . $rank . '.example'), range(1, 8));
        $reader = new FixedReader(self::report($hosts));

        self::screen()->build($reader, Period::SixHours, self::NOW, 'total', 'desc');

        static::assertSame(
            [[Period::SixHours, self::NOW, [Metric::HTTP_DURATION, Metric::HTTP_FAILED, self::SERVER_ERRORS, self::CLIENT_ERRORS], ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']]],
            $reader->keyTimelineRequests,
        );
    }

    public function testAHostWithoutProblemsIsHealthy(): void
    {
        $sheet = self::sheets($this->build([self::host('h1', 'api.example.com')]))->sheets[0];

        static::assertSame(['ok', []], [$sheet->tone, $sheet->tags]);
    }

    public function testEachKindOfProblemIsTaggedAlone(): void
    {
        $sheets = self::sheets($this->build([
            self::host('h1', 'a.example', 5, 50.0, failures: 1),
            self::host('h2', 'b.example', 5, 40.0, serverErrors: 1200),
            self::host('h3', 'c.example', 5, 30.0, clientErrors: 4),
        ]))->sheets;

        static::assertSame(
            [['bad', [['1 no answer', 'bad']]], ['warn', [['1,200 × 5xx', 'warn']]], ['warn', [['4 × 4xx', 'warn']]]],
            array_map(static fn(Sheet $sheet): array => [$sheet->tone, array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $sheet->tags)], $sheets),
        );
    }

    public function testAnIgnoredCheckLeavesNeitherTagNorToneNorProblem(): void
    {
        $reader = new FixedReader(self::report([self::host('h1', 'a.example', 5, 50.0, 20.0, 1, 1, 1)]));
        $reader->keyTimelines = [
            Metric::HTTP_DURATION => [new KeyTimeline('h1', 'a.example', [59 => 5], 20.0, [59 => 50.0])],
            Metric::HTTP_FAILED => [new KeyTimeline('h1', 'a.example', [59 => 1], 0.0)],
            self::SERVER_ERRORS => [new KeyTimeline('h1', 'a.example', [59 => 1], 0.0)],
            self::CLIENT_ERRORS => [new KeyTimeline('h1', 'a.example', [59 => 1], 0.0)],
        ];
        $build = static fn(array $ignored): Sheet => self::sheets((new HttpScreen(true, new ApplicationChecks([new HttpFailuresCheck(), new HttpErrorsCheck()], $ignored)))->build($reader, Period::OneHour, self::NOW, 'total', 'desc'))->sheets[0];

        $calm = $build(['http.failures', 'http.errors']);
        static::assertSame(['ok', [], []], [$calm->tone, $calm->tags, $calm->problems]);

        $failures = $build(['http.errors']);
        static::assertSame(['bad', [59 => ['tone' => 'bad', 'text' => '1 no answer']]], [$failures->tone, $failures->problems]);

        $errors = $build(['http.failures']);
        static::assertSame(['warn', [59 => ['tone' => 'warn', 'text' => '1 × 5xx · 1 × 4xx']]], [$errors->tone, $errors->problems]);
    }

    public function testTheHostsBeyondTheSheetsAreListedInATable(): void
    {
        $hosts = array_map(static fn(int $rank): ReportRow => self::host('h' . $rank, 'host-' . $rank . '.example', 10, 5000.0), range(1, 6));
        $other = self::host('ho', Aggregator::OTHER, 40, 4000.0, 300.0, 1, 0, 2);
        $view = $this->build([...$hosts, self::host('h7', 'a.example', 10, 1000.0), self::host('h8', 'b.example', 2, 3000.0)], other: $other, keyCount: 75);
        $table = $view->tables[0];

        static::assertSame(['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], array_map(static fn(Sheet $sheet): string => $sheet->key, self::sheets($view)->sheets));
        static::assertSame(['more-hosts', 'More hosts', 'host', true], [$table->id, $table->title, $table->noun, $table->titled]);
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
        static::assertSame(['h7', 'h8', 'ho'], array_map(static fn(Row $row): string => $row->key, $table->rows));
        static::assertSame(['25', '75', '100'], array_map(static fn(Row $row): string => $row->cells['total']->data['share'], $table->rows), 'a share of the largest total the table shows');
        static::assertSame(
            ['host' => 'a.example', 'calls' => '10', 'total' => '1.0 s', 'avg' => '100 ms', 'max' => '20 ms', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $table->rows[0]->cells),
        );
        static::assertSame(['data-jm-host' => 'a.example', 'data-jm-calls' => '10'], $table->rows[0]->attributes);
        $last = $table->rows[2];
        static::assertTrue($last->muted);
        static::assertSame('Other hosts', $last->cells['host']->text);
        static::assertSame(['data-jm-host' => Aggregator::OTHER, 'data-jm-calls' => '40'], $last->attributes);
        static::assertSame(
            [['2 no answer', 'bad'], ['1 × 4xx', 'warn']],
            array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $last->cells['problems']->tags),
        );
        foreach ($last->cells['problems']->tags as $tag) {
            static::assertSame([null, null], [$tag->path, $tag->table]);
        }
        static::assertSame(67, $table->remaining);
    }

    public function testTheHostsThatAreNotTrackedOneByOneAreListedWithoutASheet(): void
    {
        $reader = new FixedReader(self::report([], self::host('ho', Aggregator::OTHER, 40, 4000.0), 51));

        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'total', 'desc');

        static::assertSame([], $view->detail);
        static::assertSame(['hosts', ['Other hosts'], 51], [$view->tables[0]->id, array_map(static fn(Row $row): string => $row->cells['host']->text, $view->tables[0]->rows), $view->tables[0]->remaining]);
        static::assertSame([], $reader->keyTimelineRequests);
    }

    public function testTheSortsShowTheAverageWhileNoHostHasAProblem(): void
    {
        $other = self::host('ho', Aggregator::OTHER, failures: 50);
        $calm = array_map(static fn(int $rank): ReportRow => self::host('h' . $rank, 'host-' . $rank . '.example'), range(1, 6));

        static::assertSame('avg', $this->build([self::host('h1', 'a.example')], other: $other, sort: 'problems')->sort, 'the other hosts are not told one by one');
        static::assertNull($this->build([self::host('h1', 'a.example', clientErrors: 1)], sort: 'problems')->sort);
        static::assertNull($this->build([...$calm, self::host('h7', 'a.example', clientErrors: 1)], sort: 'problems')->sort, 'a host of the table has one');
        static::assertNull($this->build([self::host('h1', 'a.example')], sort: 'calls')->sort);
    }

    public function testTheSheetsKeepTheOrderOfTheDatabase(): void
    {
        $rows = [self::host('h1', 'z.example', failures: 3), self::host('h2', 'a.example')];

        static::assertSame(['z.example', 'a.example'], array_map(static fn(Sheet $sheet): string => $sheet->name, self::sheets($this->build($rows, sort: 'calls', direction: 'asc'))->sheets));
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
            new Tile('Error responses', '10', 'Answers with a 4xx or 5xx status.', new Tag('Warning', 'warn'), sort: 'problems', table: 'hosts', check: new CheckLine('http.errors', 'warn', 'Warning', '10 error responses')),
            new Tile('No answer', '5', 'Timeouts and network errors.', new Tag('Critical', 'bad'), sort: 'problems', table: 'hosts', check: new CheckLine('http.failures', 'bad', 'Critical', '5 calls without an answer')),
        ], $view->tiles);
    }

    public function testTheProblemTilesCarryTheSeverityOfTheirChecks(): void
    {
        $screen = new HttpScreen(true, new ApplicationChecks([
            new OtherSeverityCheck(new HttpFailuresCheck(), Severity::Warning),
            new OtherSeverityCheck(new HttpErrorsCheck(), Severity::Critical),
        ]));
        $reader = new FixedReader(self::report([self::host('h1', 'a.example', 5, clientErrors: 1, failures: 1)]));

        $tiles = $screen->build($reader, Period::OneHour, self::NOW, 'total', 'desc')->tiles;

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

    public function testTheViewIsTilesAndSheetsWithoutACard(): void
    {
        $view = $this->build([self::host('h1', 'a.example', 5, failures: 2, serverErrors: 1)]);

        static::assertSame([], $view->tables);
        static::assertCount(1, $view->detail);
        static::assertFalse($view->hasCards(), 'the tiles stay told as totals');
        static::assertCount(4, $view->tiles);
    }

    public function testTheScreenReadsItsHostsThenTheirBuckets(): void
    {
        foreach (array_keys(self::screen()->sorts()) as $sort) {
            $reader = new FixedReader(self::report([self::host('h1', 'a.example', 5, failures: 2, serverErrors: 1)]));

            self::screen()->build($reader, Period::OneHour, self::NOW, $sort, 'desc');

            static::assertCount(1, $reader->queries, $sort);
            static::assertCount(1, $reader->keyTimelineRequests, $sort);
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
        static::assertFalse($this->build([self::host('h1', 'a.example')])->isEmpty());
    }

    private static function sheets(ScreenView $view): Sheets
    {
        static::assertCount(1, $view->detail);
        static::assertInstanceOf(Sheets::class, $view->detail[0]);

        return $view->detail[0];
    }

    private static function screen(): HttpScreen
    {
        return new HttpScreen(true, new ApplicationChecks([new HttpFailuresCheck(), new HttpErrorsCheck()]));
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
    ): ScreenView {
        return self::screen()->build(new FixedReader(self::report($rows, $other, $keyCount, $totals)), Period::OneHour, self::NOW, $sort, $direction);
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

        return new Report($rows, $other, $keyCount ?? \count($rows), null, $all === [] ? [] : $totals);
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
