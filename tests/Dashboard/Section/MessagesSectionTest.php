<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Percentile;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\BlockSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\Section\LastRuns;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessagesSectionTest extends TestCase
{
    private const NOW = 1800000000;
    private const HISTOGRAM = ['10' => 10, '25' => 6, '100' => 4];

    public function testTheSectionDeclaresItself(): void
    {
        $screen = self::section();

        static::assertSame('messages', $screen->id());
        static::assertSame('Messages', $screen->title());
        static::assertTrue($screen->isAvailable());
        static::assertSame(
            ['handled' => 'desc', 'message' => 'asc', 'sent' => 'desc', 'avg' => 'desc', 'p95' => 'desc', 'last' => 'desc', 'problems' => 'desc'],
            $screen->sorts(),
        );
    }

    public function testTheScreenFollowsItsAvailability(): void
    {
        static::assertFalse((new MessagesSection(false, true, null, self::checks()))->isAvailable());
        static::assertTrue((new MessagesSection(true, true, null, self::checks()))->isAvailable());
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function presence(): iterable
    {
        foreach ([true, false] as $messenger) {
            foreach ([true, false] as $recorded) {
                foreach ([true, false] as $counted) {
                    $name = sprintf('%s, %s, %s', $messenger ? 'messenger' : 'no messenger', $recorded ? 'recorded' : 'not recorded', $counted ? 'counted' : 'not counted');

                    yield $name => [$messenger, $recorded, $counted, $messenger && ($recorded || $counted)];
                }
            }
        }
    }

    #[DataProvider('presence')]
    public function testItIsThereWhenMessengerIsAndSomethingIsShown(bool $messenger, bool $recorded, bool $counted, bool $available): void
    {
        static::assertSame($available, (new MessagesSection($messenger, $recorded, $counted ? self::queues() : null, self::checks()))->isAvailable());
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public function testWithoutRecordingItReadsNoStorageAndBringsNeitherTileNorTable(): void
    {
        $reader = new FixedReader();
        $screen = new MessagesSection(true, false, self::queues(), self::checks());

        $view = $screen->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raised());

        static::assertSame([], $reader->queries);
        static::assertSame([], $reader->totalRequests);
        static::assertTrue($view->isEmpty());
        static::assertSame([[], []], [$view->tiles, $view->tables]);
        static::assertSame(array_keys(self::section()->sorts()), array_keys($screen->sorts()));
    }

    public function testItsBlocksAreThoseOfItsSource(): void
    {
        $request = new ScreenRequest(self::NOW, true);
        $notice = Block::notice(new Notice('info', 'No transport to count'));
        $queues = self::queues($notice);

        static::assertSame([$notice], (new MessagesSection(true, true, $queues, self::checks()))->blocks($request));
        static::assertSame([$request], $queues->requests);
        static::assertSame([], self::section()->blocks($request));
    }

    public function testTheScreenReadsTheMessageFamilyOfThePeriodThenWhenEachLastRanOverAllThatIsKept(): void
    {
        foreach (array_keys(self::section()->sorts()) as $sort) {
            $reader = new FixedReader();
            self::section()->build($reader, Period::SixHours, self::NOW, $sort, 'asc', self::raised());

            static::assertCount(2, $reader->queries, $sort);
            [$query, $last] = $reader->queries;
            static::assertSame([Family::Message, Period::SixHours, self::NOW, null], [$query->family, $query->period, $query->now, $query->seriesMetric]);
            static::assertSame([Family::Message, Period::SevenDays, self::NOW, null, [Metric::MESSAGE_LAST_RUN]], [$last->family, $last->period, $last->now, $last->seriesMetric, $last->metrics]);
            static::assertSame([], $reader->labelRequests);
            static::assertSame([], $reader->totalRequests);
        }
    }

    public function testTheCellsOfAHandledMessage(): void
    {
        $table = $this->table($this->build([self::message('h1', 'App\Message\SendInvoice', 20, 1000.0, 95.0, self::HISTOGRAM, sent: 25, failed: 2, retried: 1, last: self::NOW - 120, sqlHandled: 20, sqlTime: 200.0, sqlCount: 30.0, httpHandled: 5, httpTime: 100.0)]));
        $row = $table->rows[0];

        static::assertSame('messages', $table->id);
        static::assertSame('Messages', $table->title);
        static::assertSame('message', $table->noun);
        static::assertFalse($table->titled);
        static::assertSame(
            [
                ['message', 'Message', false, 'message', null, false],
                ['track', 'Activity', false, null, null, false],
                ['sent', 'Sent', true, 'sent', 'Messages put in a transport.', false],
                ['handled', 'Handled', true, 'handled', 'Times a worker handled a message, failed and retried attempts included.', false],
                ['avg', 'Avg', true, 'avg', null, false],
                ['p95', 'p95', true, 'p95', '95 % of the messages are faster.', false],
                ['last', 'Last run', true, 'last', 'When a worker last handled one.', false],
                ['split', 'Where the average goes', false, null, null, true],
                ['problems', 'Problems', false, 'problems', null, false],
            ],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort, $column->definition, $column->legend], $table->columns),
        );
        static::assertSame('h1', $row->key);
        static::assertFalse($row->muted);
        static::assertSame(['data-jm-message' => 'App\Message\SendInvoice', 'data-jm-handled' => '20', 'data-jm-sent' => '25'], $row->attributes);
        static::assertSame(Format::duration(Percentile::estimate(self::HISTOGRAM, 0.95, 95.0)), $row->cells['p95']->text);
        static::assertSame(
            ['message' => 'App\Message\SendInvoice', 'track' => 'Handled in 0 of 60 intervals', 'sent' => '25', 'handled' => '20', 'avg' => '50 ms', 'p95' => '88 ms', 'last' => '2 min ago', 'split' => 'SQL 10 ms', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame('code', $row->cells['message']->kind);
        static::assertSame(['split', ['php' => 35.0, 'sql' => 10.0, 'http' => 5.0]], [$row->cells['split']->kind, $row->cells['split']->parts]);
        static::assertSame('PHP 35 ms, SQL 10 ms, HTTP out 5 ms', $row->cells['split']->data['spoken']);
        static::assertSame([['2 failed', 'bad'], ['1 retried', 'warn']], self::tags($row));
    }

    /**
     * @return iterable<string, array{ReportRow, string, array{php: float, sql: float, http: float}}>
     */
    public static function splits(): iterable
    {
        yield 'SQL and HTTP longer than the average' => [self::message('h', 'App\A', 2, 40.0, sqlHandled: 2, sqlTime: 30.0, sqlCount: 4.0, httpHandled: 2, httpTime: 50.0), 'HTTP 25 ms', ['php' => 0.0, 'sql' => 15.0, 'http' => 25.0]];
        yield 'neither SQL nor an outgoing call' => [self::message('h', 'App\A', 4, 80.0), '', ['php' => 20.0, 'sql' => 0.0, 'http' => 0.0]];
        yield 'an outgoing call only' => [self::message('h', 'App\A', 4, 80.0, httpHandled: 1, httpTime: 40.0), 'HTTP 10 ms', ['php' => 10.0, 'sql' => 0.0, 'http' => 10.0]];
        yield 'SQL only' => [self::message('h', 'App\A', 4, 80.0, sqlHandled: 4, sqlTime: 20.0, sqlCount: 48.0), 'SQL 5 ms', ['php' => 15.0, 'sql' => 5.0, 'http' => 0.0]];
        yield 'SQL as long as the outgoing calls' => [self::message('h', 'App\A', 2, 100.0, sqlHandled: 2, sqlTime: 40.0, sqlCount: 2.0, httpHandled: 2, httpTime: 40.0), 'SQL 20 ms', ['php' => 10.0, 'sql' => 20.0, 'http' => 20.0]];
        yield 'queries that took no time' => [self::message('h', 'App\A', 2, 100.0, sqlHandled: 2, sqlTime: 0.0, sqlCount: 2.0), '', ['php' => 50.0, 'sql' => 0.0, 'http' => 0.0]];
    }

    /**
     * @param array{php: float, sql: float, http: float} $parts
     */
    #[DataProvider('splits')]
    public function testWhereTheAverageMessageGoes(ReportRow $message, string $text, array $parts): void
    {
        $split = $this->table($this->build([$message]))->rows[0]->cells['split'];

        static::assertSame(['split', $text, $parts], [$split->kind, $split->text, $split->parts]);
    }

    public function testAMessageOnlySentHasNoDurationNorSplit(): void
    {
        $row = $this->table($this->build([self::message('h1', 'App\Message\Notify', 0, sent: 4)]))->rows[0];

        static::assertSame(
            ['message' => 'App\Message\Notify', 'track' => 'Handled in 0 of 60 intervals', 'sent' => '4', 'handled' => '0', 'avg' => '—', 'p95' => '—', 'last' => '—', 'split' => '', 'problems' => ''],
            array_map(static fn(Cell $cell): string => $cell->text, $row->cells),
        );
        static::assertSame(['zero', 'zero'], array_map(static fn(string $id): ?string => $row->cells[$id]->tone, ['avg', 'p95']));
        static::assertSame(['text', []], [$row->cells['split']->kind, $row->cells['split']->parts]);
        static::assertSame([], self::tags($row));
        static::assertSame(['data-jm-message' => 'App\Message\Notify', 'data-jm-handled' => '0', 'data-jm-sent' => '4'], $row->attributes);
    }

    public function testTheBarsOfAMessageCountWhatWasHandledAndMarkWhatFailedOrWasRetried(): void
    {
        $reader = $this->reader([self::message('h1', 'App\A', 16, failed: 1, retried: 2), self::message('h2', 'App\B', 3)], self::message('ho', Aggregator::OTHER, 5));
        $reader->keyTimelines = [
            Metric::MESSAGE_DURATION => [new KeyTimeline('h1', 'App\A', [10 => 4, 58 => 12], 0.0), new KeyTimeline('ho', Aggregator::OTHER, [3 => 5], 0.0)],
            Metric::MESSAGE_FAILED => [new KeyTimeline('h1', 'App\A', [58 => 1], 0.0)],
            Metric::MESSAGE_RETRIED => [new KeyTimeline('h1', 'App\A', [10 => 2], 0.0)],
        ];

        $table = $this->table(self::section()->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raised()));
        $pulses = array_map(static fn(Row $row): array => [$row->cells['track']->kind, $row->cells['track']->pulse?->tones, array_filter($row->cells['track']->pulse->values ?? []), $row->cells['track']->text], $table->rows);

        static::assertSame([[Period::OneHour, self::NOW, [Metric::MESSAGE_DURATION, Metric::MESSAGE_FAILED, Metric::MESSAGE_RETRIED], ['h1', 'h2', 'ho']]], $reader->keyTimelineRequests);
        static::assertSame([
            ['pulse', [10 => 'warn', 58 => 'bad'], [10 => 4, 58 => 12], 'Handled in 2 of 60 intervals'],
            ['pulse', [], [], 'Handled in 0 of 60 intervals'],
            ['pulse', [], [3 => 5], 'Handled in 1 of 60 intervals'],
        ], $pulses);
        static::assertSame('12 handled · 1 failed · 1 min ago', $table->rows[0]->cells['track']->pulse?->texts[58]);
        static::assertSame(['bar' => 'Handled per minute', 'warn' => 'Retried', 'bad' => 'Failed'], $table->columns[1]->scale?->keys);
    }

    public function testTheFlowSetsWhatWasSentBesideWhatWasHandledAndMarksTheBucketsWhereSomethingWentWrong(): void
    {
        $reader = self::flowing();

        $view = self::section()->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raised());

        static::assertSame([[Period::OneHour, self::NOW, [Metric::MESSAGE_SENT, Metric::MESSAGE_DURATION, Metric::MESSAGE_FAILED, Metric::MESSAGE_RETRIED]]], $reader->timelineRequests);
        static::assertCount(1, $view->detail);
        $card = $view->detail[0];
        static::assertInstanceOf(DetailCard::class, $card);
        static::assertSame(['messages-flow', 'Messages sent and handled', [1, 3]], [$card->key, $card->title, array_column($card->zones, 'weight')]);

        [$big, $figures] = $card->zones[0]->parts;
        static::assertInstanceOf(BigValue::class, $big);
        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame(['Handled', '20', true], [$big->label, $big->value, $big->labelled]);
        static::assertSame(
            [['Sent', '25', null, null], ['Peak', '16 sent', null, '1 min ago'], ['Failed', '2', 'bad', null], ['Retried', '3', 'warn', null]],
            array_map(static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->badge, $figure->detail], $figures->figures),
        );

        $plot = $card->zones[1]->parts[0];
        static::assertInstanceOf(Plot::class, $plot);
        static::assertSame([['handled', 'Handled', true], ['sent', 'Sent', false]], array_map(static fn(PlotSeries $series): array => [$series->kind, $series->label, $series->filled], $plot->series));
        static::assertSame([[10 => 8, 59 => 12], [10 => 9, 58 => 16]], array_map(static fn(PlotSeries $series): array => array_filter($series->values), $plot->series));
        static::assertSame([10 => ['tone' => 'warn', 'text' => '1 retried'], 58 => ['tone' => 'bad', 'text' => '2 failed · 2 retried']], $plot->problems);
        static::assertSame(['warn' => 'Retried', 'bad' => 'Failed'], $plot->problemKeys);
    }

    public function testWithoutTheCheckTheFlowAndTheBarsOnlyMarkWhatWasRetried(): void
    {
        $reader = self::flowing();
        $reader->keyTimelines = [Metric::MESSAGE_FAILED => [new KeyTimeline('h1', 'App\A', [58 => 2], 0.0)], Metric::MESSAGE_RETRIED => [new KeyTimeline('h1', 'App\A', [58 => 2], 0.0)]];

        $view = (new MessagesSection(true, true, null, new ApplicationChecks([new FailedMessagesCheck()], ['messages.failed'])))->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raised());

        $card = $view->detail[0];
        static::assertInstanceOf(DetailCard::class, $card);
        $figures = $card->zones[0]->parts[1];
        $plot = $card->zones[1]->parts[0];
        static::assertInstanceOf(FigureList::class, $figures);
        static::assertInstanceOf(Plot::class, $plot);
        static::assertSame(['Failed', '2', null], [$figures->figures[2]->label, $figures->figures[2]->value, $figures->figures[2]->badge]);
        static::assertSame([10 => ['tone' => 'warn', 'text' => '1 retried'], 58 => ['tone' => 'warn', 'text' => '2 retried']], $plot->problems);
        static::assertSame(['warn' => 'Retried'], $plot->problemKeys);
        static::assertSame([Metric::MESSAGE_SENT, Metric::MESSAGE_DURATION, Metric::MESSAGE_RETRIED], $reader->timelineRequests[0][2]);
        static::assertSame([58 => 'warn'], $this->table($view)->rows[0]->cells['track']->pulse?->tones);
        static::assertSame(['bar' => 'Handled per minute', 'warn' => 'Retried'], $this->table($view)->columns[1]->scale?->keys);
    }

    public function testNothingSentNorHandledLeavesNoFlowAndReadsNoTimeline(): void
    {
        $reader = $this->reader([]);

        $view = self::section()->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raised());

        static::assertSame([[], [], []], [$view->detail, $reader->timelineRequests, $reader->keyTimelineRequests]);
    }

    public function testEachProblemHasItsOwnTagAndAFailureLeadsToTheExceptions(): void
    {
        $rows = $this->table($this->build([
            self::message('h1', 'App\A', 3, failed: 3),
            self::message('h2', 'App\B', 6, retried: 6),
            self::message('h3', 'App\C', 2, failed: 1, retried: 1),
        ], 'message', 'asc'))->rows;

        static::assertSame([[['3 failed', 'bad']], [['6 retried', 'warn']], [['1 failed', 'bad'], ['1 retried', 'warn']]], array_map(self::tags(...), $rows));
        static::assertSame(
            [[['exceptions', null]], [[null, null]], [['exceptions', null], [null, null]]],
            array_map(static fn(Row $row): array => array_map(static fn(Tag $tag): array => [$tag->path, $tag->table], $row->cells['problems']->tags), $rows),
        );
    }

    public function testEverySortKey(): void
    {
        $rows = [
            self::message('ha', 'App\A', 10, 500.0, 90.0, ['100' => 10], sent: 1, failed: 1, retried: 2, last: self::NOW - 5),
            self::message('hb', 'App\B', 0, sent: 30),
            self::message('hc', 'App\C', 4, 800.0, 400.0, ['500' => 4], sent: 5, failed: 3, retried: 1, last: self::NOW - 90),
            self::message('hd', 'App\D', 2, 10.0, 6.0, ['10' => 2], sent: 2, failed: 1, retried: 5, last: self::NOW - 30),
        ];
        $descending = [
            'handled' => ['App\A', 'App\C', 'App\D', 'App\B'],
            'message' => ['App\D', 'App\C', 'App\B', 'App\A'],
            'sent' => ['App\B', 'App\C', 'App\D', 'App\A'],
            'avg' => ['App\C', 'App\A', 'App\D', 'App\B'],
            'p95' => ['App\C', 'App\A', 'App\D', 'App\B'],
            'last' => ['App\A', 'App\D', 'App\C', 'App\B'],
            'problems' => ['App\C', 'App\D', 'App\A', 'App\B'],
        ];

        static::assertSame(array_keys(self::section()->sorts()), array_keys($descending));

        foreach ($descending as $sort => $expected) {
            static::assertSame($expected, $this->names($this->build($rows, $sort, 'desc')), $sort . ' desc');
            static::assertSame(array_reverse($expected), $this->names($this->build($rows, $sort, 'asc')), $sort . ' asc');
        }
    }

    public function testARemovedSortFallsBackToTheDefault(): void
    {
        $rows = [
            self::message('ha', 'App\A', 1, failed: 5, retried: 5, sqlHandled: 1, sqlTime: 90.0, sqlCount: 9.0),
            self::message('hb', 'App\B', 7),
        ];

        foreach (['max', 'failed', 'retried', 'sql', 'unknown'] as $sort) {
            static::assertSame(['App\B', 'App\A'], $this->names($this->build($rows, $sort, 'desc')), $sort);
        }
    }

    public function testOtherMessagesComeLastMutedWithTheirCells(): void
    {
        $other = self::message('ho', Aggregator::OTHER, 9, 90.0, 20.0, ['25' => 9], sent: 3, failed: 2, retried: 4, sqlHandled: 9, sqlTime: 27.0, sqlCount: 9.0);

        foreach ([['handled', 'desc'], ['handled', 'asc'], ['message', 'asc'], ['problems', 'desc']] as [$sort, $direction]) {
            $table = $this->table($this->build([self::message('h1', 'App\A'), self::message('h2', 'App\B', failed: 9)], $sort, $direction, $other));
            $last = $table->rows[2];

            static::assertCount(3, $table->rows);
            static::assertTrue($last->muted);
            static::assertSame('ho', $last->key);
            static::assertSame('Other messages', $last->cells['message']->text);
            static::assertSame('text', $last->cells['message']->kind);
            static::assertSame('SQL 3 ms', $last->cells['split']->text);
            static::assertSame([['2 failed', 'bad'], ['4 retried', 'warn']], self::tags($last));
            static::assertSame(['data-jm-message' => Aggregator::OTHER, 'data-jm-handled' => '9', 'data-jm-sent' => '3'], $last->attributes);
        }
    }

    public function testTheTableShowsFiftyMessagesAndCountsTheOthers(): void
    {
        $rows = [];
        for ($i = 1; $i <= 55; ++$i) {
            $rows[] = self::message('h' . $i, sprintf('App\M%03d', $i), $i);
        }

        $table = $this->table($this->build($rows));

        static::assertCount(50, $table->rows);
        static::assertSame(5, $table->remaining);
        static::assertSame('App\M055', $table->rows[0]->attributes['data-jm-message']);
        static::assertSame('App\M006', $table->rows[49]->attributes['data-jm-message']);
    }

    public function testTheViewIsTilesAndOneTable(): void
    {
        $view = $this->build([self::message('h1', 'App\A', 20, 1000.0, 95.0, self::HISTOGRAM, sent: 25, failed: 2)], other: self::message('ho', Aggregator::OTHER, 0, sent: 1));

        static::assertNull($view->raised);
        static::assertCount(1, $view->tables);
        static::assertCount(3, $view->tiles);
    }

    public function testTheTilesCountThePeriodInTheTotalsOfTheReport(): void
    {
        $view = $this->build([self::message('h1', 'App\A', 1200, sent: 1000)], other: self::message('ho', Aggregator::OTHER, 34, sent: 1));

        static::assertSame(
            [
                ['Sent', '1,001', 'Messages put in a transport. Above Handled, the workers do not keep up.', null, null, null],
                ['Handled', '1,234', 'Times a worker handled a message, failed and retried attempts included.', null, null, null],
                ['Failed', '0', 'Messages that failed for good, without a retry left.', null, null, null],
            ],
            array_map(static fn(Tile $tile): array => [$tile->label, $tile->value, $tile->definition, $tile->tag, $tile->sort, $tile->table], $view->tiles),
        );
        static::assertSame([false, false, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
        static::assertSame([null, null, null], array_map(static fn(Tile $tile): ?Series => $tile->series, $view->tiles));
    }

    public function testTheTilesReadTheTotalsRatherThanTheRowsListed(): void
    {
        $report = new Report([self::message('h1', 'App\A', 3, sent: 2, failed: 1)], null, 1, null, [
            Metric::MESSAGE_SENT => new MetricValue(70, 0.0, 0.0),
            Metric::MESSAGE_DURATION => new MetricValue(60, 600.0, 10.0),
            Metric::MESSAGE_FAILED => new MetricValue(5, 5.0, 1.0),
        ]);

        $view = self::section()->build(new FixedReader($report), Period::OneHour, self::NOW, 'handled', 'desc', self::raised());

        static::assertSame(['70', '60', '5'], array_map(static fn(Tile $tile): string => $tile->value, $view->tiles));
    }

    public function testAFailedMessageRaisesItsTileWithTheSeverityOfTheCheckTheOtherMessagesCounted(): void
    {
        foreach ([[1, 0, '1'], [1, 1, '2'], [0, 1200, '1,200']] as [$listed, $others, $value]) {
            $failed = $this->build([self::message('h1', 'App\A', 5, sent: 5, failed: $listed)], other: self::message('ho', Aggregator::OTHER, 2000, failed: $others))->tiles[2];

            static::assertSame(['Failed', $value, 'messages.problems', 'messages'], [$failed->label, $failed->value, $failed->sort, $failed->table]);
            static::assertEquals(new Tag('Critical', 'bad'), $failed->tag);
            static::assertFalse($failed->isMuted());
        }
    }

    public function testOnlyTheFailedTileCarriesATag(): void
    {
        $tiles = $this->build([self::message('h1', 'App\A', 5, sent: 9, failed: 5, retried: 4)])->tiles;

        static::assertSame([null, null, 'Critical'], array_map(static fn(Tile $tile): ?string => $tile->tag?->text, $tiles));
        static::assertSame([null, null], [$tiles[0]->sort, $tiles[1]->sort]);
    }

    public function testWithoutTheCheckAFailedMessageRaisesNothing(): void
    {
        $section = new MessagesSection(true, true, null, new ApplicationChecks([]));

        $failed = $section->build($this->reader([self::message('h1', 'App\A', 5, failed: 2)]), Period::OneHour, self::NOW, 'handled', 'desc', self::raised())->tiles[2];

        static::assertSame(['2', null, null, null], [$failed->value, $failed->tag, $failed->sort, $failed->table]);
    }

    public function testNoCulpritIsReadEvenWithTheCheckRaised(): void
    {
        $reader = $this->reader([self::message('h1', 'App\Message\SendInvoice', 4, failed: 1), self::message('h2', 'App\Message\Resize', 6, failed: 3)]);

        $view = self::section()->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raisedBy(4));

        static::assertCount(2, $reader->queries);
        static::assertSame([], $reader->totalRequests);
        static::assertSame([], $reader->labelRequests);
    }

    public function testAnEmptyPeriodShowsItsTilesAtZeroAndATableWithoutRow(): void
    {
        $view = $this->build([]);

        static::assertTrue($view->isEmpty());
        static::assertCount(1, $view->tables);
        static::assertSame([], $view->tables[0]->rows);
        static::assertSame([['Sent', '0'], ['Handled', '0'], ['Failed', '0']], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value], $view->tiles));
        static::assertSame([null, null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, $view->tiles));
        static::assertSame([null, null], [$view->tiles[2]->sort, $view->tiles[2]->table]);
        static::assertFalse($this->build([], other: self::message('ho', Aggregator::OTHER, 0, sent: 1))->isEmpty());
    }

    public function testAMessageThatDidNotRunInThePeriodStaysListedWithItsLastRun(): void
    {
        $report = new Report([self::message('h1', 'App\Message\Often', 4, last: self::NOW - 20)], null, 1);
        $kept = new Report([self::message('h1', 'App\Message\Often', 0, last: self::NOW - 20), self::message('h2', 'App\Message\Rare', 0, last: self::NOW - 7200)], null, 2);
        $reader = new FixedReader(static fn(ReportQuery $query): Report => $query->period === Period::OneHour ? $report : $kept);

        $view = self::section()->build($reader, Period::OneHour, self::NOW, 'handled', 'desc', self::raised());

        static::assertSame(['App\Message\Often', 'App\Message\Rare'], $this->names($view));
        static::assertSame(['0', '—', '—', '2 h ago', ''], array_map(fn(string $id): string => $this->table($view)->rows[1]->cells[$id]->text, ['handled', 'avg', 'p95', 'last', 'split']));

        $alone = new FixedReader(static fn(): Report => $report);
        (new MessagesSection(true, true, null, self::checks(), new LastRuns(3600)))->build($alone, Period::OneHour, self::NOW, 'handled', 'desc', self::raised());
        static::assertCount(1, $alone->queries, 'the period shown is all that is kept');
    }

    private static function flowing(): FixedReader
    {
        $count = static fn(int $count): MetricValue => new MetricValue($count, 0.0, 0.0);
        $rows = [self::message('h1', 'App\A', 20, sent: 25, failed: 2, retried: 3)];
        $totals = [Metric::MESSAGE_SENT => $count(25), Metric::MESSAGE_DURATION => $count(20), Metric::MESSAGE_FAILED => $count(2), Metric::MESSAGE_RETRIED => $count(3)];
        $reader = new FixedReader(static fn(ReportQuery $query): Report => new Report($rows, null, 1, null, $totals));
        $reader->timeline = [
            Metric::MESSAGE_SENT => [10 => $count(9), 58 => $count(16)],
            Metric::MESSAGE_DURATION => [10 => $count(8), 59 => $count(12)],
            Metric::MESSAGE_FAILED => [58 => $count(2)],
            Metric::MESSAGE_RETRIED => [10 => $count(1), 58 => $count(2)],
        ];

        return $reader;
    }

    private static function section(): MessagesSection
    {
        return new MessagesSection(true, true, null, self::checks());
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new FailedMessagesCheck()]);
    }

    private static function raised(): RaisedChecks
    {
        return new RaisedChecks([], []);
    }

    private static function raisedBy(int $failed): RaisedChecks
    {
        $check = new FailedMessagesCheck();

        return new RaisedChecks([$check->id() => $check], [Metric::MESSAGE_FAILED => new MetricValue($failed, (float) $failed, 1.0)]);
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function build(array $rows, string $sort = 'handled', string $direction = 'desc', ?ReportRow $other = null): ScreenView
    {
        return self::section()->build($this->reader($rows, $other), Period::OneHour, self::NOW, $sort, $direction, self::raised());
    }

    /**
     * @param list<ReportRow> $rows
     */
    private function reader(array $rows, ?ReportRow $other = null): FixedReader
    {
        $totals = [];
        foreach ([...$rows, ...($other === null ? [] : [$other])] as $row) {
            foreach ([Metric::MESSAGE_SENT, Metric::MESSAGE_DURATION, Metric::MESSAGE_FAILED] as $metric) {
                $count = ($totals[$metric]->count ?? 0) + $row->count($metric);
                $totals[$metric] = new MetricValue($count, 0.0, 0.0);
            }
        }

        return new FixedReader(static fn(ReportQuery $query): Report => new Report($rows, $other, \count($rows), null, $totals));
    }

    /**
     * @return BlockSourceInterface&object{requests: list<ScreenRequest>}
     */
    private static function queues(Block ...$blocks): BlockSourceInterface
    {
        return new class (array_values($blocks)) implements BlockSourceInterface {
            /** @var list<ScreenRequest> */
            public array $requests = [];

            /** @param list<Block> $blocks */
            public function __construct(
                private readonly array $blocks,
            ) {}

            public function blocks(ScreenRequest $request): array
            {
                $this->requests[] = $request;

                return $this->blocks;
            }
        };
    }

    private function table(ScreenView $view): Table
    {
        return $view->tables[0];
    }

    /** @return list<string> */
    private function names(ScreenView $view): array
    {
        return array_map(static fn(Row $row): string => $row->cells['message']->text, $this->table($view)->rows);
    }

    /** @return list<array{string, string}> */
    private static function tags(Row $row): array
    {
        return array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone], $row->cells['problems']->tags);
    }

    /**
     * @param array<string, int> $histogram
     */
    private static function message(
        string $hash,
        string $class,
        int $handled = 1,
        float $totalMs = 10.0,
        float $maxMs = 10.0,
        array $histogram = [],
        int $sent = 0,
        int $failed = 0,
        int $retried = 0,
        int $last = 0,
        int $sqlHandled = 0,
        float $sqlTime = 0.0,
        float $sqlCount = 0.0,
        int $httpHandled = 0,
        float $httpTime = 0.0,
    ): ReportRow {
        $metrics = [];
        if ($handled > 0) {
            $metrics[Metric::MESSAGE_DURATION] = new MetricValue($handled, $totalMs, $maxMs);
            foreach ($histogram === [] ? ['10' => $handled] : $histogram as $bound => $count) {
                $metrics[Metric::MESSAGE_DURATION_LE_PREFIX . $bound] = new MetricValue($count, (float) $count, 1.0);
            }
        }
        if ($last > 0) {
            $metrics[Metric::MESSAGE_LAST_RUN] = new MetricValue($handled, 0.0, (float) $last);
        }
        if ($sent > 0) {
            $metrics[Metric::MESSAGE_SENT] = new MetricValue($sent, 0.0, 0.0);
        }
        if ($failed > 0) {
            $metrics[Metric::MESSAGE_FAILED] = new MetricValue($failed, (float) $failed, 1.0);
        }
        if ($retried > 0) {
            $metrics[Metric::MESSAGE_RETRIED] = new MetricValue($retried, (float) $retried, 1.0);
        }
        if ($sqlHandled > 0) {
            $metrics[Metric::MESSAGE_SQL_TIME] = new MetricValue($sqlHandled, $sqlTime, $sqlTime);
            $metrics[Metric::MESSAGE_SQL_COUNT] = new MetricValue($sqlHandled, $sqlCount, $sqlCount);
        }
        if ($httpHandled > 0) {
            $metrics[Metric::MESSAGE_HTTP_TIME] = new MetricValue($httpHandled, $httpTime, $httpTime);
        }

        return new ReportRow($hash, $class, $class, $metrics);
    }
}
