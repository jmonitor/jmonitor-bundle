<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ExceptionsScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Lane;
use Jmonitor\JmonitorBundle\Dashboard\View\Lanes;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExceptionsScreenTest extends TestCase
{
    private const NOW = 1800000000;

    /** @var array<string, string> check id => the metric that raises it */
    private const RAISING = [
        'requests.server_errors' => Metric::REQUEST_STATUS_PREFIX . '5xx',
        'messages.failed' => Metric::MESSAGE_FAILED,
        'tasks.failed' => Metric::TASK_FAILED,
        'commands.failed' => Metric::COMMAND_FAILED,
    ];

    public function testTheScreenDeclaresItself(): void
    {
        $screen = self::screen();

        static::assertSame('exceptions', $screen->id());
        static::assertSame('Exceptions', $screen->label());
        static::assertSame('Errors per exception class', $screen->heading());
        static::assertTrue($screen->isAvailable());
        static::assertSame(['count' => 'desc', 'last' => 'desc', 'class' => 'asc'], $screen->sorts());
    }

    public function testTheScreenIsUnavailableWithoutTheCapture(): void
    {
        static::assertFalse((new ExceptionsScreen(false, self::checks()))->isAvailable());
    }

    public function testTheScreenReadsItsTimelinesOnceThenWhatCameBeforeAndItsChecks(): void
    {
        foreach (array_keys(self::screen()->sorts()) as $sort) {
            $reader = self::reader([self::exception('h1', \RuntimeException::class)]);
            self::screen()->build($reader, Period::SixHours, self::NOW, $sort, 'desc');

            static::assertSame([[Period::SixHours, self::NOW, [Metric::EXCEPTION_COUNT, Metric::EXCEPTION_WHERE_COUNT], []]], $reader->keyTimelineRequests, $sort);
            static::assertSame([[Period::SixHours, self::NOW, Metric::EXCEPTION_COUNT, ['h1']]], $reader->seenRequests);
            static::assertSame([[Period::SixHours, self::NOW, [Metric::EXCEPTION_COUNT]]], $reader->beforeRequests);
            static::assertSame([[Period::SixHours, self::NOW]], array_map(static fn(array $request): array => [$request[0], $request[1]], $reader->totalRequests));
            static::assertSame([], $reader->queries);
            static::assertSame([], $reader->labelRequests);
        }
    }

    public function testAnEmptyScreenComparesNothingAndShowsItsTilesAtZero(): void
    {
        $reader = self::reader([], totals: self::raising(...array_keys(self::RAISING)));
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'count', 'desc');

        static::assertTrue($view->isEmpty());
        static::assertSame([], $reader->seenRequests);
        static::assertSame([], $reader->beforeRequests);
        static::assertTrue($view->raised?->has('requests.server_errors'));
        static::assertSame([], $view->tables);
        static::assertSame([], $view->detail);
        static::assertNull($view->emptyState);
        static::assertSame([['Exceptions', '0'], ['Classes', '0'], ['Last one', '—']], array_map(static fn(Tile $tile): array => [$tile->label, $tile->value], $view->tiles));
        static::assertSame([true, true, true], array_map(static fn(Tile $tile): bool => $tile->isMuted(), $view->tiles));
        static::assertSame([null, null, null], array_map(static fn(Tile $tile): ?Tag => $tile->tag, $view->tiles));
    }

    public function testTheLanes(): void
    {
        $view = self::build([self::exception('h1', \RuntimeException::class, 3, self::NOW - 42, [57 => 1, 59 => 2])], period: Period::SixHours);
        $lanes = self::lanes($view);
        $lane = $lanes->lanes[0];

        static::assertFalse($view->isEmpty());
        static::assertSame([], $view->tables);
        static::assertSame([], $view->tiles);
        static::assertSame('exceptions', $lanes->id);
        static::assertSame('Exceptions by class', $lanes->title);
        static::assertSame(
            [['exception', 'Exception', false, 'class'], ['count', 'Count', true, 'count'], ['last', 'Last seen', true, 'last']],
            array_map(static fn(Column $column): array => [$column->id, $column->label, $column->numeric, $column->sort], $lanes->columns),
        );
        static::assertSame(['class', 'classes'], [$lanes->nounFor(1), $lanes->nounFor(3)]);
        static::assertSame(['Per 6 minutes', Period::SixHours->bucketFor(self::NOW), 360, 60], [$lanes->unit, $lanes->lastBucket, $lanes->bucketSeconds, $lanes->length]);

        static::assertSame('h1', $lane->key);
        static::assertFalse($lane->muted);
        static::assertFalse($lane->nested);
        static::assertNull($lane->mark);
        static::assertSame(['data-jm-exception' => \RuntimeException::class, 'data-jm-count' => '3'], $lane->attributes);
        static::assertSame(['exception' => \RuntimeException::class, 'count' => '3', 'last' => '42 s ago'], self::texts($lane));
        static::assertSame('code', $lane->cells['exception']->kind);
        static::assertSame([57 => 1, 59 => 2], $lane->counts);
    }

    public function testTheTotalLaneAddsEveryClassBucketByBucket(): void
    {
        $classes = [];
        for ($i = 1; $i <= 52; ++$i) {
            $classes[] = self::exception('h' . $i, sprintf('App\E%03dException', $i), 1, self::NOW - 600, [10 => 1]);
        }
        $classes[] = self::exception('ho', Aggregator::OTHER, 5, self::NOW - 30, [10 => 2, 59 => 3]);

        $total = self::lanes(self::build($classes))->total;

        static::assertSame([10 => 54, 59 => 3], $total->counts, 'the classes that are not listed and the other ones count');
        static::assertSame(['exception' => 'All exceptions', 'count' => '57', 'last' => '30 s ago'], self::texts($total));
        static::assertSame(['data-jm-count' => '57'], $total->attributes);
        static::assertFalse($total->nested);
    }

    public function testTheSortsOrderTheClassesAndThePlacesFollowTheirClass(): void
    {
        $rows = [
            self::exception('h1', 'RuntimeException', 5, self::NOW - 100),
            self::exception('h2', 'LogicException', 2, self::NOW - 10),
            self::exception('h3', 'App\FooException', 5, self::NOW - 3000),
        ];
        $where = [
            self::where('w1', 'GET app_a', 'RuntimeException', 5),
            self::where('w2', 'GET app_b', 'LogicException', 2),
            self::where('w3', 'GET app_c', 'App\FooException', 5),
        ];

        $expected = [
            'count desc' => ['App\FooException', 'RuntimeException', 'LogicException'],
            'count asc' => ['LogicException', 'App\FooException', 'RuntimeException'],
            'last desc' => ['LogicException', 'RuntimeException', 'App\FooException'],
            'last asc' => ['App\FooException', 'RuntimeException', 'LogicException'],
            'class asc' => ['App\FooException', 'LogicException', 'RuntimeException'],
            'class desc' => ['RuntimeException', 'LogicException', 'App\FooException'],
        ];

        foreach ($expected as $order => $classes) {
            [$sort, $direction] = explode(' ', $order);
            $lanes = self::lanes(self::screen()->build(self::reader($rows, $where), Period::OneHour, self::NOW, $sort, $direction))->lanes;

            static::assertSame($classes, array_map(static fn(Lane $lane): string => $lane->attributes['data-jm-exception'], array_values(array_filter($lanes, static fn(Lane $lane): bool => !$lane->nested))), $order);
            static::assertSame(
                array_merge(...array_map(static fn(string $class): array => [$class, $class], $classes)),
                array_map(static fn(Lane $lane): string => $lane->attributes['data-jm-exception'], $lanes),
                $order,
            );
            static::assertSame([false, true, false, true, false, true], array_map(static fn(Lane $lane): bool => $lane->nested, $lanes), $order);
        }
    }

    public function testOtherExceptionsComeLastAndTheRestIsCounted(): void
    {
        $rows = [];
        for ($i = 1; $i <= 102; ++$i) {
            $rows[] = self::exception('h' . $i, sprintf('App\E%03dException', $i), $i, self::NOW - 60);
        }
        $rows[] = self::exception('ho', Aggregator::OTHER, 7, self::NOW - 600, [3 => 7]);

        $lanes = self::lanes(self::build($rows));

        static::assertCount(51, $lanes->lanes);
        static::assertSame('App\E102Exception', $lanes->lanes[0]->cells['exception']->text);
        static::assertSame('App\E053Exception', $lanes->lanes[49]->cells['exception']->text);
        $last = $lanes->lanes[50];
        static::assertTrue($last->muted);
        static::assertFalse($last->nested);
        static::assertNull($last->mark);
        static::assertSame('ho', $last->key);
        static::assertSame(['data-jm-exception' => Aggregator::OTHER, 'data-jm-count' => '7'], $last->attributes);
        static::assertSame(['exception' => 'Other exceptions', 'count' => '7', 'last' => '10 min ago'], self::texts($last));
        static::assertSame('text', $last->cells['exception']->kind);
        static::assertSame([3 => 7], $last->counts);
        static::assertSame(52, $lanes->remaining);
    }

    public function testThePlacesOfAClassAreNestedUnderItTheMostCountedFirst(): void
    {
        $lanes = self::lanes(self::build([self::exception('h1', \RuntimeException::class, 7, self::NOW - 5)], [
            self::where('w1', 'GET app_boom', \RuntimeException::class, 1, self::NOW - 3600, counts: [0 => 1]),
            self::where('w2', 'POST app_save', \RuntimeException::class, 3, self::NOW - 5),
            self::where('w3', 'GET app_list', \RuntimeException::class, 3, self::NOW - 60),
        ]))->lanes;

        static::assertSame(['h1', 'w3', 'w2', 'w1'], array_map(static fn(Lane $lane): string => $lane->key, $lanes));

        $lane = $lanes[3];
        static::assertTrue($lane->nested);
        static::assertFalse($lane->muted);
        static::assertSame(['data-jm-exception' => \RuntimeException::class, 'data-jm-place' => 'request GET app_boom', 'data-jm-count' => '1'], $lane->attributes);
        static::assertSame(['exception' => 'app_boom', 'count' => '1', 'last' => '1 h ago'], self::texts($lane));
        static::assertSame('route', $lane->cells['exception']->kind);
        static::assertSame(['method' => 'GET'], $lane->cells['exception']->data);
        static::assertSame([0 => 1], $lane->counts);
    }

    public function testAPlaceMayBeARequestACommandAMessageOrATask(): void
    {
        $task = (new TaskKey('default', '28af6db0', 'app:cleanup', 'every 1 hour'))->toString();
        $lanes = self::lanes(self::build([self::exception('h1', \RuntimeException::class, 10)], [
            self::where('w1', 'app:work', \RuntimeException::class, 4, unitType: Entry::TYPE_COMMAND),
            self::where('w2', 'App\Message\SendInvoice', \RuntimeException::class, 3, unitType: Entry::TYPE_MESSAGE),
            self::where('w3', $task, \RuntimeException::class, 2, unitType: Entry::TYPE_TASK),
            self::where('w4', 'GET app_boom', \RuntimeException::class, 1),
        ]))->lanes;
        $place = static fn(Lane $lane): array => [$lane->cells['exception']->text, $lane->cells['exception']->kind, $lane->cells['exception']->data, $lane->attributes['data-jm-place']];

        static::assertSame(['h1', 'w1', 'w2', 'w3', 'w4'], array_map(static fn(Lane $lane): string => $lane->key, $lanes));
        static::assertSame(['app:work', 'route', ['method' => 'CLI'], 'command app:work'], $place($lanes[1]));
        static::assertSame(['App\Message\SendInvoice', 'route', ['method' => 'MSG'], 'message App\Message\SendInvoice'], $place($lanes[2]));
        static::assertSame(['app:cleanup', 'route', ['method' => 'TASK'], 'task app:cleanup'], $place($lanes[3]));
        static::assertSame(['app_boom', 'route', ['method' => 'GET'], 'request GET app_boom'], $place($lanes[4]));
    }

    public function testOnlyThePlacesOfTheListedClassesAreShown(): void
    {
        $rows = [];
        for ($i = 1; $i <= 101; ++$i) {
            $rows[] = self::exception('h' . $i, sprintf('App\E%03dException', $i), $i + 1);
        }
        $rows[] = self::exception('ho', Aggregator::OTHER, 1);
        $where = [
            self::where('w1', 'GET app_listed', 'App\E101Exception', 2),
            self::where('w2', 'GET app_unlisted', 'App\E001Exception', 2),
            self::where('w3', 'GET app_unknown', 'App\NeverReadException', 2),
            self::where('w4', 'GET app_other', Aggregator::OTHER, 2),
            new KeyTimeline('w5', 'malformed', [59 => 9], (float) self::NOW),
            new KeyTimeline('wo', Aggregator::OTHER, [59 => 4], (float) self::NOW),
        ];

        $lanes = self::lanes(self::build($rows, $where));
        $nested = array_values(array_filter($lanes->lanes, static fn(Lane $lane): bool => $lane->nested));

        static::assertSame(['w1'], array_map(static fn(Lane $lane): string => $lane->key, $nested));
        static::assertSame('h101', $lanes->lanes[0]->key);
        static::assertSame('w1', $lanes->lanes[1]->key);
        static::assertSame('h100', $lanes->lanes[2]->key);
        static::assertSame('ho', $lanes->lanes[\count($lanes->lanes) - 1]->key);
        static::assertCount(52, $lanes->lanes);
        static::assertSame(51, $lanes->remaining);
    }

    public function testOnlyTheMostCountedPlacesAreShown(): void
    {
        $where = [];
        for ($i = 1; $i <= 120; ++$i) {
            $where[] = self::where('w' . $i, sprintf('GET app_%03d', $i), \RuntimeException::class, $i);
        }

        $lanes = self::lanes(self::build([self::exception('h1', \RuntimeException::class, 7260)], $where))->lanes;

        static::assertCount(101, $lanes);
        static::assertSame(['w120', 'w21'], [$lanes[1]->key, $lanes[100]->key]);
    }

    public function testAClassWithoutPlaceStandsAlone(): void
    {
        $lanes = self::lanes(self::build([
            self::exception('h1', \RuntimeException::class, 2),
            self::exception('h2', \LogicException::class, 1),
        ], [self::where('w1', 'GET app_boom', \LogicException::class)]))->lanes;

        static::assertSame(['h1', 'h2', 'w1'], array_map(static fn(Lane $lane): string => $lane->key, $lanes));
        static::assertSame([false, false, true], array_map(static fn(Lane $lane): bool => $lane->nested, $lanes));
    }

    public function testAClassNotSeenBeforeThePeriodIsMarkedNew(): void
    {
        $classes = [self::exception('h1', \RuntimeException::class, 2), self::exception('h2', \LogicException::class, 1), self::exception('ho', Aggregator::OTHER, 1)];
        $where = [self::where('w1', 'GET app_boom', \LogicException::class)];

        $lanes = self::lanes(self::build($classes, $where, seen: ['h1']))->lanes;

        static::assertSame(['h1', 'h2', 'w1', 'ho'], array_map(static fn(Lane $lane): string => $lane->key, $lanes));
        static::assertSame([null, 'New', null, null], array_map(static fn(Lane $lane): ?string => $lane->mark?->label, $lanes));
        static::assertSame('info', $lanes[1]->mark?->tone);
        static::assertSame('Not seen in the days kept before.', $lanes[1]->hint);
        static::assertNull($lanes[0]->hint);
    }

    public function testNoClassIsMarkedNewWhenWhatCameBeforeIsNotKnown(): void
    {
        $lanes = self::lanes(self::build([self::exception('h1', \RuntimeException::class, 2)]))->lanes;

        static::assertNull($lanes[0]->mark);
    }

    public function testOnlyTheListedClassesAreAskedAbout(): void
    {
        $rows = [];
        for ($i = 1; $i <= 60; ++$i) {
            $rows[] = self::exception('h' . $i, sprintf('App\E%03dException', $i), $i);
        }
        $rows[] = self::exception('ho', Aggregator::OTHER, 1);
        $reader = self::reader($rows);

        self::screen()->build($reader, Period::OneHour, self::NOW, 'count', 'desc');

        static::assertCount(50, $reader->seenRequests[0][3]);
        static::assertSame(['h60', 'h11'], [$reader->seenRequests[0][3][0], $reader->seenRequests[0][3][49]]);
    }

    public function testTheFigures(): void
    {
        $view = self::build([
            self::exception('h1', \RuntimeException::class, 3, self::NOW - 300),
            self::exception('h2', \LogicException::class, 2, self::NOW - 90),
            self::exception('ho', Aggregator::OTHER, 4, self::NOW - 7200),
        ], period: Period::OneDay);

        static::assertSame([['Exceptions', '9', null], ['Classes', '3+', null], ['Last one', '1 min ago', null]], self::figures($view));
        static::assertSame(
            ['Errors your code did not recover from. The trace is in your logs.', 'Distinct kinds of error.', 'When the most recent one was thrown.'],
            array_map(static fn(Figure $figure): ?string => $figure->hint, self::totals($view)->figures),
        );
        static::assertTrue(self::totals($view)->tiles);
    }

    public function testTheExceptionsFigureCountsTheOtherLine(): void
    {
        static::assertSame('1,202', self::figures(self::build([self::exception('h1', \RuntimeException::class, 2), self::exception('ho', Aggregator::OTHER, 1200)]))[0][1]);
        static::assertSame('1,200', self::figures(self::build([self::exception('ho', Aggregator::OTHER, 1200)]))[0][1]);
    }

    public function testTheLastOneMayBeAnOtherException(): void
    {
        $view = self::build([self::exception('h1', \RuntimeException::class, 1, self::NOW - 600), self::exception('ho', Aggregator::OTHER, 1, self::NOW - 120)]);

        static::assertSame('2 min ago', self::figures($view)[2][1]);
    }

    public function testTheClassesFigureCountsTheClassesBehindTheOtherLine(): void
    {
        static::assertSame('2', self::figures(self::build([self::exception('h1', 'A'), self::exception('h2', 'B')]))[1][1]);
        static::assertSame('3+', self::figures(self::build([self::exception('h1', 'A'), self::exception('h2', 'B'), self::exception('ho', Aggregator::OTHER)]))[1][1]);
        static::assertSame('1+', self::figures(self::build([self::exception('ho', Aggregator::OTHER, 2)]))[1][1]);
    }

    /**
     * @param list<array{string, string, ?string}> $expected label, value, label of its mark
     */
    #[DataProvider('stretchesBefore')]
    public function testTheStretchBeforeIsCountedBesideThePeriod(Period $period, int $count, int $before, array $expected, ?string $tone, string $hint): void
    {
        $view = self::build([self::exception('h1', \RuntimeException::class, $count)], period: $period, before: $before);

        static::assertSame($expected, \array_slice(self::figures($view), 0, 2));
        static::assertSame($tone, self::totals($view)->figures[0]->mark?->tone);
        static::assertSame($hint, self::totals($view)->figures[0]->hint);
    }

    /** @return iterable<string, array{Period, int, int, list<array{string, string, ?string}>, ?string, string}> */
    public static function stretchesBefore(): iterable
    {
        $definition = 'Errors your code did not recover from. The trace is in your logs.';

        yield 'more' => [Period::OneHour, 92, 58, [['Exceptions', '92', '↑ 59 %'], ['Hour before', '58', null]], 'bad', '59 % more than the hour before.'];
        yield 'fewer' => [Period::SixHours, 30, 1200, [['Exceptions', '30', '↓ 98 %'], ['6 hours before', '1,200', null]], 'ok', '98 % fewer than the 6 hours before.'];
        yield 'many more' => [Period::OneHour, 2400, 2, [['Exceptions', '2,400', '↑ 119,900 %'], ['Hour before', '2', null]], 'bad', '119,900 % more than the hour before.'];
        yield 'as many' => [Period::OneHour, 7, 7, [['Exceptions', '7', null], ['Hour before', '7', null]], null, $definition];
        yield 'nearly as many' => [Period::OneHour, 1000, 1001, [['Exceptions', '1,000', null], ['Hour before', '1,001', null]], null, $definition];
        yield 'none before' => [Period::OneHour, 7, 0, [['Exceptions', '7', null], ['Hour before', '0', null]], null, $definition];
    }

    public function testTheStretchBeforeIsLeftOutWhenItIsNotKnown(): void
    {
        static::assertSame(['Exceptions', 'Classes', 'Last one'], array_column(self::figures(self::build([self::exception('h1', 'A')])), 0));
        static::assertSame('What the hour before counted.', self::totals(self::build([self::exception('h1', 'A')], before: 3))->figures[1]->hint);
    }

    public function testTheOriginsSplitTheExceptionsByTheKindOfTheirEntryPoint(): void
    {
        $task = (new TaskKey('default', '28af6db0', 'app:cleanup', 'every 1 hour'))->toString();
        $bar = self::origins(self::build([self::exception('h1', 'A', 9), self::exception('h2', 'B', 2), self::exception('ho', Aggregator::OTHER, 1)], [
            self::where('w1', 'GET app_boom', 'A', 4),
            self::where('w2', 'POST app_save', 'B', 2),
            self::where('w3', 'App\Message\Send', 'A', 3, unitType: Entry::TYPE_MESSAGE),
            self::where('w4', $task, 'A', 2, unitType: Entry::TYPE_TASK),
            self::where('w5', 'GET app_unlisted', 'App\NotListedException', 0),
        ]));

        static::assertSame('info', $bar->tone);
        static::assertSame(
            [['first', 'Requests', 6, '6'], ['second', 'Messages', 3, '3'], ['third', 'Commands', 0, '0'], ['fourth', 'Scheduled tasks', 2, '2'], ['free', 'Other', 1, '1']],
            array_map(static fn(SharePart $part): array => [$part->kind, $part->label, $part->count, $part->value], $bar->parts),
        );
    }

    public function testTheOriginsHaveNoRestWhenEveryEntryPointIsKnown(): void
    {
        $bar = self::origins(self::build([self::exception('h1', 'A', 4)], [self::where('w1', 'app:work', 'A', 4, unitType: Entry::TYPE_COMMAND)]));

        static::assertSame(['Requests', 'Messages', 'Commands', 'Scheduled tasks'], array_map(static fn(SharePart $part): string => $part->label, $bar->parts));
        static::assertSame([0, 0, 4, 0], array_map(static fn(SharePart $part): int => $part->count, $bar->parts));
    }

    public function testTheCardsStandOverTheLanes(): void
    {
        $view = self::build([self::exception('h1', 'A')]);

        static::assertCount(2, $view->detail);
        static::assertInstanceOf(DetailRow::class, $view->detail[0]);
        static::assertSame(
            [['exceptions-totals', 'Totals', 2, true, false], ['exceptions-origin', 'Thrown from', 2, true, false]],
            array_map(static fn(DetailCard $card): array => [$card->key, $card->title, $card->weight, $card->untitled, $card->aside], self::cards($view)),
        );
        static::assertInstanceOf(Lanes::class, $view->detail[1]);
    }

    public function testNoCheckShowsEvenWhenEveryCheckIsRaised(): void
    {
        $reader = self::reader([self::exception('h1', \RuntimeException::class, 4)], [
            self::where('w1', 'app:work', \RuntimeException::class, 1, unitType: Entry::TYPE_COMMAND),
            self::where('w2', 'App\Message\Send', \RuntimeException::class, 1, unitType: Entry::TYPE_MESSAGE),
            self::where('w3', 'GET app_boom', \RuntimeException::class, 2),
        ], totals: self::raising(...array_keys(self::RAISING)));
        $view = self::screen()->build($reader, Period::OneHour, self::NOW, 'count', 'desc');

        static::assertSame([], $reader->queries);
        static::assertCount(1, $reader->totalRequests);
        static::assertSame([], $view->tiles);
        static::assertNull(self::totals($view)->figures[0]->mark);
    }

    public function testTheViewCarriesTheRaisedChecks(): void
    {
        $view = self::screen()->build(self::reader([self::exception('h1', 'A')], totals: self::raising('tasks.failed')), Period::OneHour, self::NOW, 'count', 'desc');

        static::assertNotNull($view->raised);
        static::assertTrue($view->raised->has('tasks.failed'));
    }

    public function testAScreenWithOnlyTheOtherLineIsNotEmpty(): void
    {
        $view = self::build([self::exception('ho', Aggregator::OTHER, 3)], [self::where('w1', 'GET app_boom', Aggregator::OTHER, 3)]);

        static::assertFalse($view->isEmpty());
        static::assertSame([['ho', false]], array_map(static fn(Lane $lane): array => [$lane->key, $lane->nested], self::lanes($view)->lanes));
        static::assertSame(['3', '1+'], [self::figures($view)[0][1], self::figures($view)[1][1]]);
        static::assertTrue(self::build([])->isEmpty());
    }

    private static function lanes(ScreenView $view): Lanes
    {
        $lanes = $view->detail[1] ?? null;
        static::assertInstanceOf(Lanes::class, $lanes);

        return $lanes;
    }

    /** @return list<DetailCard> */
    private static function cards(ScreenView $view): array
    {
        $row = $view->detail[0] ?? null;
        static::assertInstanceOf(DetailRow::class, $row);
        $cards = [];
        foreach ($row->items as $card) {
            static::assertInstanceOf(DetailCard::class, $card);
            $cards[] = $card;
        }

        return $cards;
    }

    private static function totals(ScreenView $view): FigureList
    {
        $list = self::cards($view)[0]->zones[0]->parts[0];
        static::assertInstanceOf(FigureList::class, $list);

        return $list;
    }

    private static function origins(ScreenView $view): ShareBar
    {
        $bar = self::cards($view)[1]->zones[0]->parts[0];
        static::assertInstanceOf(ShareBar::class, $bar);

        return $bar;
    }

    /** @return list<array{string, string, ?string}> label, value, label of its mark */
    private static function figures(ScreenView $view): array
    {
        return array_map(static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->mark?->label], self::totals($view)->figures);
    }

    /** @return array<string, string> */
    private static function texts(Lane $lane): array
    {
        return array_map(static fn(Cell $cell): string => $cell->text, $lane->cells);
    }

    /**
     * @param list<KeyTimeline> $classes
     * @param list<KeyTimeline> $where
     * @param ?list<string>     $seen
     */
    private static function build(array $classes, array $where = [], Period $period = Period::OneHour, ?array $seen = null, ?int $before = null): ScreenView
    {
        return self::screen()->build(self::reader($classes, $where, seen: $seen, before: $before), $period, self::NOW, 'count', 'desc');
    }

    /**
     * @param list<KeyTimeline>          $classes
     * @param list<KeyTimeline>          $where
     * @param array<string, MetricValue> $totals metric type => total, for the checks
     * @param ?list<string>              $seen
     */
    private static function reader(array $classes, array $where = [], array $totals = [], ?array $seen = null, ?int $before = null): FixedReader
    {
        $reader = new FixedReader(totals: $totals);
        $reader->keyTimelines = array_filter([Metric::EXCEPTION_COUNT => $classes, Metric::EXCEPTION_WHERE_COUNT => $where]);
        $reader->seen = $seen;
        $reader->before = $before === null ? null : array_filter([Metric::EXCEPTION_COUNT => $before === 0 ? null : new MetricValue($before, 0.0, 0.0)]);

        return $reader;
    }

    /** @return array<string, MetricValue> */
    private static function raising(string ...$checks): array
    {
        $totals = [];
        foreach ($checks as $check) {
            $totals[self::RAISING[$check]] = new MetricValue(2, 0.0, 0.0);
        }

        return $totals;
    }

    private static function screen(): ExceptionsScreen
    {
        return new ExceptionsScreen(true, self::checks());
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([
            new ServerErrorsCheck(),
            new SlowRequestsCheck(),
            new SlowQueriesCheck(),
            new RepeatedQueriesCheck(),
            new HttpFailuresCheck(),
            new HttpErrorsCheck(),
            new CacheHitRateCheck(),
            new FailedMessagesCheck(),
            new FailedTasksCheck(),
            new FailedCommandsCheck(),
        ]);
    }

    /** @param ?array<int, int> $counts rank of the bucket => its count, the whole count in the last bucket by default */
    private static function exception(string $hash, string $class, int $count = 1, int $last = self::NOW, ?array $counts = null): KeyTimeline
    {
        return new KeyTimeline($hash, $class, $counts ?? array_filter([59 => $count]), (float) $last);
    }

    /** @param ?array<int, int> $counts */
    private static function where(string $hash, string $entryPoint, string $class, int $count = 1, int $last = self::NOW, string $unitType = Entry::TYPE_REQUEST, ?array $counts = null): KeyTimeline
    {
        return new KeyTimeline($hash, $unitType . Entry::KEY_SEPARATOR . $entryPoint . Entry::KEY_SEPARATOR . $class, $counts ?? array_filter([59 => $count]), (float) $last);
    }
}
