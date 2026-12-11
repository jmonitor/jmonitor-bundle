<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\CheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\Screen\CacheScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ExceptionsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\HttpScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewSettings;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\UsersScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedGlance;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use Jmonitor\JmonitorBundle\Tests\Dashboard\StubSection;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class OverviewScreenTest extends TestCase
{
    private const NOW = 1800000000;
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';
    private const HTTP_4XX = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const HTTP_5XX = Metric::HTTP_STATUS_PREFIX . '5xx';

    /** a total for each of the ten checks, enough to raise it */
    private const ALL_RAISED = [
        self::SERVER_ERRORS => 3,
        Metric::REQUEST_SLOW => 2,
        Metric::MESSAGE_FAILED => 1,
        Metric::TASK_FAILED => 1,
        Metric::COMMAND_FAILED => 1,
        Metric::QUERY_SLOW => 4,
        Metric::NPLUS1_CALLS => 1,
        Metric::HTTP_FAILED => 2,
        self::HTTP_4XX => 3,
        Metric::CACHE_MISS => 30,
    ];

    public function testTheScreenDeclaresItself(): void
    {
        $screen = $this->screen();

        static::assertSame('overview', $screen->id());
        static::assertSame('Overview', $screen->label());
        static::assertSame('The application, the components, the versions and the settings', $screen->heading());
        static::assertTrue($screen->isAvailable());
    }

    public function testBuildingOrReadingItLeavesTheStackAlone(): void
    {
        $stack = new FixedGlance(new StackGlance());
        $screen = $this->screen(stack: $stack);

        $screen->read(new FixedReader(), Period::OneHour, self::NOW);

        static::assertSame(0, $stack->calls);
        static::assertEquals(new StackGlance(), $screen->stack());
        static::assertSame(1, $stack->calls);
        static::assertNull($this->screen(withStack: false)->stack());
    }

    public function testItReadsTheTotalsOfTheChecksOnceThenTheReportsOfItsDigests(): void
    {
        $reader = new FixedReader();

        $this->screen()->read($reader, Period::SixHours, self::NOW);

        static::assertSame([[Period::SixHours, self::NOW, [
            self::SERVER_ERRORS,
            Metric::REQUEST_SLOW,
            Metric::QUERY_SLOW,
            Metric::NPLUS1_CALLS,
            Metric::HTTP_FAILED,
            self::HTTP_4XX,
            self::HTTP_5XX,
            Metric::CACHE_HIT,
            Metric::CACHE_MISS,
            Metric::MESSAGE_FAILED,
            Metric::TASK_FAILED,
            Metric::COMMAND_FAILED,
        ]]], $reader->totalRequests);
        static::assertSame(
            [Family::Request, Family::Query, Family::Exception, Family::Http, Family::User, Family::Message, Family::Task, Family::Command, Family::Cache],
            array_map(static fn(ReportQuery $query): Family => $query->family, $reader->queries),
        );
        static::assertSame([[Period::SixHours, self::NOW]], array_values(array_unique(array_map(static fn(ReportQuery $query): array => [$query->period, $query->now], $reader->queries), \SORT_REGULAR)));
        static::assertSame([], $reader->labelRequests);
    }

    public function testThePageIsTheWebServerThenTheDigestsThenTheComponentsBesideTheVersionsAndTheSettings(): void
    {
        $view = $this->view(new FixedReader(), stack: new StackGlance([self::row('php')], node: 'web-1'));

        static::assertSame('web-1', $view->server);
        static::assertSame(['requests', 'queries', 'exceptions', 'http', 'users', 'background', 'cache'], self::digestIds($view));
        static::assertSame([['components'], ['versions', 'configuration']], [self::ids($view->cards->main ?? []), self::ids($view->cards->side ?? [])]);
        static::assertSame(
            [['Components', Card::LIST, 'read now', false], ['Versions', Card::VERSIONS, null, false], ['Configuration', Card::SETTINGS, 'config/packages/jmonitor.yaml', true]],
            array_map(static fn(Card $card): array => [$card->title, $card->shape, $card->mention, $card->code], [...$view->cards->main ?? [], ...$view->cards->side ?? []]),
        );
        static::assertSame([], $view->tables);
        static::assertSame([], $view->tiles);
    }

    public function testEveryCheckOfTheApplicationTonesTheDigestOfItsScreen(): void
    {
        $view = $this->view(new FixedReader(totals: self::allRaised(), keyTotals: self::lowHitRate()));

        static::assertSame(
            ['Requests' => 'bad', 'Queries' => 'warn', 'Exceptions' => 'ok', 'HTTP calls' => 'bad', 'Users' => 'ok', 'Background' => 'bad', 'Cache' => 'warn'],
            array_combine(array_map(static fn(Digest $digest): string => $digest->title, $view->digests), array_map(static fn(Digest $digest): string => $digest->tone, $view->digests)),
        );
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function unavailable(): iterable
    {
        yield 'every screen' => [[], ['requests', 'queries', 'exceptions', 'http', 'users', 'background', 'cache']];
        yield 'no SQL recorded' => [['queries'], ['requests', 'exceptions', 'http', 'users', 'background', 'cache']];
        yield 'no exception recorded' => [['exceptions'], ['requests', 'queries', 'http', 'users', 'background', 'cache']];
        yield 'no user recorded' => [['users'], ['requests', 'queries', 'exceptions', 'http', 'background', 'cache']];
        yield 'the cache alone' => [['http'], ['requests', 'queries', 'exceptions', 'users', 'background', 'cache']];
        yield 'HTTP alone' => [['cache'], ['requests', 'queries', 'exceptions', 'http', 'users', 'background']];
        yield 'neither cache nor HTTP' => [['cache', 'http'], ['requests', 'queries', 'exceptions', 'users', 'background']];
        yield 'the commands alone' => [['messages', 'tasks'], ['requests', 'queries', 'exceptions', 'http', 'users', 'background', 'cache']];
        yield 'no background work' => [['messages', 'tasks', 'commands'], ['requests', 'queries', 'exceptions', 'http', 'users', 'cache']];
    }

    /**
     * @param list<string> $off
     * @param list<string> $ids
     */
    #[DataProvider('unavailable')]
    public function testADigestOnlyExistsWhileItsScreenIsAvailable(array $off, array $ids): void
    {
        $screen = $this->screen($off);
        $reader = new FixedReader();

        static::assertSame($ids, self::digestIds($screen->view($screen->read($reader, Period::OneHour, self::NOW), null)));
        static::assertCount(\count(array_diff(['requests', 'queries', 'exceptions', 'http', 'users', 'messages', 'tasks', 'commands', 'cache'], $off)), $reader->queries, 'a screen that is not available is not read');
    }

    public function testAScreenWithoutAFigureHasNoDigest(): void
    {
        $checks = self::checks();
        $screen = new OverviewScreen($checks, [
            new RequestsScreen($checks, 1000),
            new ComposedScreen('background', 'Background', 'Work', [new StubSection()]),
        ], self::versions(), self::settings());

        static::assertSame(['requests'], self::digestIds($screen->view($screen->read(new FixedReader(), Period::OneHour, self::NOW), null)));
    }

    public function testACardThatThrowsIsLeftOutAndLoggedWhileTheOthersStand(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = $level . ' ' . $message;
            }
        };
        $screen = new OverviewScreen(self::checks(), [self::source('requests'), self::source('queries', new \LogicException('Division by zero')), self::source('cache')], self::versions(), self::settings(), null, $logger);

        $read = $screen->read(new FixedReader(), Period::OneHour, self::NOW);

        static::assertSame(['requests', 'cache'], array_map(static fn(Digest $digest): string => $digest->id, $read->digests));
        static::assertSame(['error JMonitor could not display the "queries" card: Division by zero'], $logger->messages);
    }

    public function testAStorageThatFailsUnderACardStopsThePage(): void
    {
        $failure = new \RuntimeException('Gone');
        $reader = new FixedReader(static fn(): Report => throw $failure);
        $reading = self::source('queries', read: true);
        $after = self::source('cache');
        $screen = new OverviewScreen(self::checks(), [self::source('requests'), $reading, $after], self::versions(), self::settings());

        try {
            $screen->read($reader, Period::OneHour, self::NOW);
            static::fail('The read went on.');
        } catch (\RuntimeException $e) {
            static::assertSame($failure, $e);
        }

        static::assertCount(1, $reader->queries, 'the cards after the failure ask nothing');
        static::assertSame(0, $after->asked);
    }

    public function testWithoutReadTheDigestsAreLeftOutAndTheRestStands(): void
    {
        $stack = new StackGlance([self::row('php')], node: 'web-1');

        $view = $this->screen()->view(null, $stack);

        static::assertSame('web-1', $view->server);
        static::assertSame([], $view->digests);
        static::assertSame([['components'], ['versions', 'configuration']], [self::ids($view->cards->main ?? []), self::ids($view->cards->side ?? [])]);
        static::assertNull($view->raised);
    }

    public function testWithoutStackThereIsNeitherComponentsNorWebServer(): void
    {
        $view = $this->screen(withStack: false)->view(null, null);

        static::assertNull($view->server);
        static::assertSame([[], ['versions', 'configuration']], [self::ids($view->cards->main ?? []), self::ids($view->cards->side ?? [])]);

        $read = $this->view(new FixedReader(), withStack: false);

        static::assertNull($read->server);
        static::assertSame([], self::ids($read->cards->main ?? []));
        static::assertCount(7, $read->digests);
    }

    public function testTheComponentsAreTheRowsOfTheGlanceItsNoticeAndWhatItLeftOut(): void
    {
        $notice = new Notice('warn', 'The live stack needs a working cache');
        $rows = [self::row('php'), self::row('mysql.main')];

        $absent = [new AbsentComponent('PostgreSQL', 'No PostgreSQL Doctrine connection found.')];

        $card = self::components($this->view(new FixedReader(), stack: new StackGlance($rows, $notice, '2 more connections', 'web-1', $absent)));

        static::assertSame([$rows, $notice, '2 more connections', $absent], [$card->rows, $card->notice, $card->more, $card->absent]);
    }

    public function testWithoutAnyComponentTheCardSaysSoUnlessItsNoticeSaysWhy(): void
    {
        $none = self::components($this->view(new FixedReader(), stack: new StackGlance()));
        $failed = self::components($this->view(new FixedReader(), stack: new StackGlance(notice: new Notice('bad', 'The stack could not be read', 'Refused.'))));

        static::assertSame([[], null, 'No component of the stack is read.'], [$none->rows, $none->notice, $none->more]);
        static::assertSame([[], 'The stack could not be read', null], [$failed->rows, $failed->notice?->title, $failed->more]);
    }

    public function testAPageShowsTheVersionsOfTheCacheAndARefreshReadsTheReleases(): void
    {
        $source = new FakeReleaseSource(['jmonitor/jmonitor-bundle' => '3.0.0', 'jmonitor/collector' => '2.7.0']);
        $screen = $this->screen(source: $source);

        $page = self::versionsOf($screen->view(null, null));

        static::assertSame([], $source->asked);
        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0'), new CardSetting('jmonitor/collector', 'v2.6.0')], $page->rows);

        $refresh = self::versionsOf($screen->view(null, null, true));

        static::assertSame(['jmonitor/jmonitor-bundle', 'jmonitor/collector'], $source->asked);
        static::assertEquals([
            new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0', mark: new Mark('ok', 'Up to date')),
            new CardSetting('jmonitor/collector', 'v2.6.0', mark: new Mark('warn', '2.7.0 available'), link: 'https://github.com/jmonitor/collector/releases/tag/v2.7.0'),
        ], $refresh->rows);
        static::assertEquals($refresh->rows, self::versionsOf($screen->view(null, null))->rows, 'a page then shows what the refresh put in the cache');
        static::assertCount(2, $source->asked);
    }

    public function testTheConfigurationIsTheSettingsOfTheBundle(): void
    {
        $card = self::configuration($this->view(new FixedReader()));

        static::assertEquals(self::settings()->settings(), $card->rows);
        static::assertEquals(self::settings()->settings(false), self::configuration($this->screen()->view(null, null, storage: false))->rows, 'without a connection to store the metrics in');
    }

    /**
     * @return iterable<string, array{array<string, MetricValue>, ?Family, bool}>
     */
    public static function emptiness(): iterable
    {
        yield 'nothing' => [[], null, true];
        yield 'a request' => [[], Family::Request, false];
        yield 'a query' => [[], Family::Query, false];
        yield 'an exception' => [[], Family::Exception, false];
        yield 'an HTTP call' => [[], Family::Http, false];
        yield 'a user' => [[], Family::User, false];
        yield 'a message' => [[], Family::Message, false];
        yield 'a task' => [[], Family::Task, false];
        yield 'a command' => [[], Family::Command, false];
        yield 'a cache read' => [[], Family::Cache, false];
        yield 'server errors alone' => [[self::SERVER_ERRORS => self::counted(2)], null, false];
        yield 'a slow query alone' => [[Metric::QUERY_SLOW => self::counted(1)], null, false];
        yield 'a count at zero' => [[Metric::MESSAGE_FAILED => new MetricValue(0, 0.0, 0.0)], null, true];
    }

    /**
     * @param array<string, MetricValue> $totals
     */
    #[DataProvider('emptiness')]
    public function testTheReadIsEmptyWhenNoCheckIsRaisedAndNoDigestHasData(array $totals, ?Family $counted, bool $empty): void
    {
        $row = new ReportRow('hash', 'key', 'key', [
            Metric::REQUEST_DURATION => self::counted(1),
            Metric::QUERY_DURATION => self::counted(1),
            Metric::EXCEPTION_COUNT => self::counted(1),
            Metric::HTTP_DURATION => self::counted(1),
            Metric::USER_DURATION => self::counted(1),
            Metric::MESSAGE_SENT => self::counted(1),
            Metric::TASK_DURATION => self::counted(1),
            Metric::COMMAND_DURATION => self::counted(1),
            Metric::CACHE_MISS => self::counted(1),
        ]);
        $reader = new FixedReader(static fn(ReportQuery $query): Report => $query->family === $counted ? new Report([$row], null, 1) : new Report(), totals: $totals);

        static::assertSame($empty, $this->screen()->read($reader, Period::OneHour, self::NOW)->isEmpty());
    }

    public function testTheViewHandsItsRaisedChecksOn(): void
    {
        $screen = $this->screen();
        $read = $screen->read(new FixedReader(totals: [self::SERVER_ERRORS => self::counted(1)]), Period::OneHour, self::NOW);

        static::assertSame($read->raised, $screen->view($read, null)->raised);
    }

    /** @return list<CheckInterface> */
    private static function checkList(): array
    {
        return [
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
        ];
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks(self::checkList());
    }

    private static function versions(?FakeReleaseSource $source = null): PackageVersions
    {
        return new PackageVersions(new Releases(new ArrayAdapter(), $source ?? new FakeReleaseSource()), installed: ['jmonitor/jmonitor-bundle' => 'v3.0.0', 'jmonitor/collector' => 'v2.6.0']);
    }

    private static function settings(): OverviewSettings
    {
        return new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, null, null, []);
    }

    /**
     * @param list<string> $off the ids of the sections and screens that are not available
     */
    private function screen(array $off = [], ?StackGlanceInterface $stack = null, bool $withStack = true, ?FakeReleaseSource $source = null): OverviewScreen
    {
        $checks = self::checks();
        $on = static fn(string $id): bool => !\in_array($id, $off, true);

        return new OverviewScreen(
            $checks,
            [
                new RequestsScreen($checks, 1000),
                new QueriesScreen($on('queries'), $checks, 100, 10),
                new ExceptionsScreen($on('exceptions'), $checks),
                new HttpScreen($on('http'), $checks),
                new UsersScreen($on('users'), $checks, 1000),
                new ComposedScreen('background', 'Background', 'Everything your application does without a visitor waiting for the answer', [
                    new MessagesSection($on('messages'), true, null, $checks),
                    new TasksSection($on('tasks'), new DeclaredTasks(), $checks),
                    new CommandsSection($on('commands'), $checks),
                ]),
                new CacheScreen($on('cache'), $checks),
            ],
            self::versions($source),
            self::settings(),
            $withStack ? ($stack ?? new FixedGlance(new StackGlance())) : null,
        );
    }

    /**
     * @param non-empty-string $id
     *
     * @return DigestSourceInterface&object{asked: int}
     */
    private static function source(string $id, ?\Throwable $failure = null, bool $read = false): DigestSourceInterface
    {
        return new class ($id, $failure, $read) implements DigestSourceInterface {
            public int $asked = 0;

            public function __construct(private readonly string $id, private readonly ?\Throwable $failure, private readonly bool $read) {}

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return ucfirst($this->id);
            }

            public function heading(): string
            {
                return '';
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function digest(DigestContext $context): Digest
            {
                ++$this->asked;

                if ($this->read) {
                    $context->reader->read(new ReportQuery($context->period, $context->now, Family::Request));
                }

                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return new Digest($this->id, ucfirst($this->id), 'ok', [[new DigestFigure('Hits', '12')]]);
            }
        };
    }

    private function view(FixedReader $reader, Period $period = Period::OneHour, ?StackGlance $stack = null, bool $withStack = true): ScreenView
    {
        $screen = $this->screen(withStack: $withStack);

        return $screen->view($screen->read($reader, $period, self::NOW), $withStack ? $stack ?? new StackGlance() : null);
    }

    private static function row(string $id): CardRow
    {
        return new CardRow('component-' . $id, ucfirst($id), 'ok', value: '1.0', path: 'stack/' . $id);
    }

    /**
     * @param list<Card> $cards
     *
     * @return list<string>
     */
    private static function ids(array $cards): array
    {
        return array_map(static fn(Card $card): string => $card->id, $cards);
    }

    private static function card(ScreenView $view, string $id): Card
    {
        foreach ([...$view->cards->main ?? [], ...$view->cards->side ?? []] as $card) {
            if ($card->id === $id) {
                return $card;
            }
        }

        static::fail('No ' . $id . ' card.');
    }

    /** @return list<string> */
    private static function digestIds(ScreenView $view): array
    {
        return array_map(static fn(Digest $digest): string => $digest->id, $view->digests);
    }

    private static function components(ScreenView $view): Card
    {
        return self::card($view, 'components');
    }

    private static function versionsOf(ScreenView $view): Card
    {
        return self::card($view, 'versions');
    }

    private static function configuration(ScreenView $view): Card
    {
        return self::card($view, 'configuration');
    }

    private static function counted(int $count): MetricValue
    {
        return new MetricValue($count, 0.0, 0.0);
    }

    /** @return array<string, MetricValue> */
    private static function allRaised(): array
    {
        return array_map(static fn(int $count): MetricValue => self::counted($count), self::ALL_RAISED);
    }

    /** @return array<string, array<string, MetricValue>> */
    private static function lowHitRate(): array
    {
        return [
            Metric::CACHE_MISS => [md5('cache.app') => self::counted(30)],
            Metric::CACHE_HIT => [md5('cache.app') => self::counted(2)],
        ];
    }
}
