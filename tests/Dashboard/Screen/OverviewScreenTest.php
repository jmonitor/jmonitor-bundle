<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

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
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ExceptionsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewSettings;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\UsersScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CacheSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\HttpSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\Space;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Status;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedGlance;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
        static::assertSame('The components, the application, the versions and the settings', $screen->heading());
        static::assertTrue($screen->isAvailable());
        static::assertSame(Space::Overview, $screen->space());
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

    public function testItReadsTheApplicationOnceInTheTotalsThatRaiseTheChecks(): void
    {
        $reader = new FixedReader(totals: [Metric::REQUEST_DURATION => self::counted(3)]);

        $read = $this->screen()->read($reader, Period::SixHours, self::NOW);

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
            Metric::REQUEST_DURATION,
            Metric::MESSAGE_DURATION,
            Metric::MESSAGE_SENT,
            Metric::TASK_DURATION,
            Metric::COMMAND_DURATION,
            Metric::EXCEPTION_COUNT,
            Metric::USER_DURATION,
            Metric::QUERY_DURATION,
            Metric::HTTP_DURATION,
        ]]], $reader->totalRequests);
        static::assertSame([], $reader->queries, 'no report is read');
        static::assertSame([], $reader->labelRequests);
        static::assertSame(3, $read->count(Metric::REQUEST_DURATION));
    }

    public function testThePageIsTheTitleTheWebServerThenTheComponentsAndTheApplicationBesideTheVersionsAndTheSettings(): void
    {
        $view = $this->view(new FixedReader(totals: [Metric::REQUEST_DURATION => self::counted(1)]), stack: new StackGlance([self::row('php')], node: 'web-1'));

        static::assertEquals(new Status('Overview'), $view->status);
        static::assertSame('web-1', $view->server);
        static::assertSame([['components', 'application'], ['versions', 'configuration']], [self::ids($view->cards->main ?? []), self::ids($view->cards->side ?? [])]);
        static::assertSame(
            [['Components', Card::LIST, 'read now', false], ['Application', Card::LIST, 'last hour', false], ['Versions', Card::VERSIONS, null, false], ['Configuration', Card::SETTINGS, 'config/packages/jmonitor.yaml', true]],
            array_map(static fn(Card $card): array => [$card->title, $card->shape, $card->mention, $card->code], [...$view->cards->main ?? [], ...$view->cards->side ?? []]),
        );
        static::assertSame([], $view->tables);
        static::assertSame([], $view->tiles);
    }

    public function testTheApplicationHasOneRowPerScreenInTheOrderOfItsTabsWithWhatItCounts(): void
    {
        $view = $this->view(new FixedReader(totals: [
            Metric::REQUEST_DURATION => self::counted(1284),
            Metric::QUERY_DURATION => self::counted(3402),
            Metric::HTTP_DURATION => self::counted(84),
            Metric::CACHE_HIT => self::counted(500),
            Metric::CACHE_MISS => self::counted(25),
            Metric::EXCEPTION_COUNT => self::counted(7),
            Metric::USER_DURATION => self::counted(140),
            Metric::MESSAGE_DURATION => self::counted(40),
            Metric::MESSAGE_SENT => self::counted(90),
            Metric::TASK_DURATION => self::counted(2),
            Metric::COMMAND_DURATION => self::counted(3),
        ]));

        static::assertSame(
            [
                ['screen-requests', 'Requests', 'ok', '1,284', 'requests', null],
                ['screen-queries', 'Queries', 'ok', '3,402', 'queries', null],
                ['screen-cache', 'Cache', 'ok', '525', 'cache-http', 'cache'],
                ['screen-http', 'HTTP', 'ok', '84', 'cache-http', 'http'],
                ['screen-exceptions', 'Exceptions', 'ok', '7', 'exceptions', null],
                ['screen-users', 'Users', 'ok', '140', 'users', null],
                ['screen-background', 'Background', 'ok', '45', 'background', null],
            ],
            array_map(static fn(CardRow $row): array => [$row->id, $row->name, $row->tone, $row->value, $row->path, $row->anchor], self::application($view)->rows),
        );
        static::assertSame([null], array_values(array_unique(array_map(static fn(CardRow $row): ?string => $row->detail, self::application($view)->rows))));
    }

    public function testARowWithoutDataSaysZeroAndIsHealthy(): void
    {
        $rows = self::application($this->view(new FixedReader()))->rows;

        static::assertSame(['0'], array_values(array_unique(array_map(static fn(CardRow $row): ?string => $row->value, $rows))));
        static::assertSame(['ok'], array_values(array_unique(array_map(static fn(CardRow $row): string => $row->tone, $rows))));
        static::assertSame([[]], array_values(array_unique(array_map(static fn(CardRow $row): array => $row->messages, $rows), \SORT_REGULAR)));
    }

    /**
     * @return iterable<string, array{Period, string}>
     */
    public static function periods(): iterable
    {
        yield '1h' => [Period::OneHour, 'last hour'];
        yield '6h' => [Period::SixHours, 'last 6 hours'];
        yield '24h' => [Period::OneDay, 'last 24 hours'];
        yield '7d' => [Period::SevenDays, 'last 7 days'];
    }

    #[DataProvider('periods')]
    public function testARowLeadsToItsScreenKeepingThePeriodThatTheCardNames(Period $period, string $mention): void
    {
        $card = self::application($this->view(new FixedReader(), $period));

        static::assertSame($mention, $card->mention);
        static::assertSame([['period' => $period->label()]], array_values(array_unique(array_map(static fn(CardRow $row): array => $row->query, $card->rows), \SORT_REGULAR)));
    }

    public function testEveryCheckOfTheApplicationIsWrittenUnderTheRowOfItsScreenTheCriticalOnesFirst(): void
    {
        $view = $this->view(new FixedReader(totals: self::allRaised(), keyTotals: self::lowHitRate()));
        $rows = [];
        foreach (self::application($view)->rows as $row) {
            $rows[substr($row->id, \strlen('screen-'))] = $row;
        }
        $rowOf = ['cache.low_hit_rate' => 'cache', 'http.failures' => 'http', 'http.errors' => 'http'];

        $raised = 0;
        foreach (self::checkList() as $check) {
            $row = $rows[$rowOf[$check->id()] ?? $check->screen()] ?? null;
            static::assertNotNull($row, $check->id());
            $texts = array_map(static fn(CardMessage $message): string => $message->text, $row->messages);
            $index = array_search($check->headline($view->raised?->totals($check->id()) ?? []), $texts, true);
            static::assertIsInt($index, $check->id());
            static::assertSame($check->severity()->tone(), $row->messages[$index]->tone, $check->id());
            ++$raised;
        }

        static::assertSame(10, $raised);
        static::assertSame(10, array_sum(array_map(static fn(CardRow $row): int => \count($row->messages), $rows)), 'no message but those of the checks, each once');
        static::assertSame(
            ['requests' => ['bad', 'warn'], 'queries' => ['warn', 'warn'], 'cache' => ['warn'], 'http' => ['bad', 'warn'], 'exceptions' => [], 'users' => [], 'background' => ['bad', 'bad', 'bad']],
            array_map(static fn(CardRow $row): array => array_map(static fn(CardMessage $message): string => $message->tone, $row->messages), $rows),
        );
        static::assertSame(
            ['requests' => 'bad', 'queries' => 'warn', 'cache' => 'warn', 'http' => 'bad', 'exceptions' => 'ok', 'users' => 'ok', 'background' => 'bad'],
            array_map(static fn(CardRow $row): string => $row->tone, $rows),
        );
        static::assertSame(['Low cache hit rate'], array_map(static fn(CardMessage $message): string => $message->text, $rows['cache']->messages));
        static::assertSame(['2 calls without an answer', '3 error responses'], array_map(static fn(CardMessage $message): string => $message->text, $rows['http']->messages), 'the failures, critical, before the errors');
    }

    public function testTheDotOfTheCacheAndOfHttpFollowsTheirOwnChecksOnly(): void
    {
        $failures = self::application($this->view(new FixedReader(totals: [Metric::HTTP_FAILED => self::counted(1)])))->rows;
        $cold = self::application($this->view(new FixedReader(keyTotals: self::lowHitRate())))->rows;
        $tones = static fn(array $rows): array => array_combine(array_map(static fn(CardRow $row): string => $row->id, $rows), array_map(static fn(CardRow $row): string => $row->tone, $rows));

        static::assertSame(['ok', 'bad'], [$tones($failures)['screen-cache'], $tones($failures)['screen-http']]);
        static::assertSame(['warn', 'ok'], [$tones($cold)['screen-cache'], $tones($cold)['screen-http']]);
    }

    public function testTheDotOfARowIsTheWorstToneOfItsChecks(): void
    {
        $warning = self::application($this->view(new FixedReader(totals: [Metric::REQUEST_SLOW => self::counted(2)])))->rows[0];
        $critical = self::application($this->view(new FixedReader(totals: [self::SERVER_ERRORS => self::counted(1), Metric::REQUEST_SLOW => self::counted(2)])))->rows[0];

        static::assertSame(['warn', ['warn']], [$warning->tone, array_map(static fn(CardMessage $message): string => $message->tone, $warning->messages)]);
        static::assertSame(['bad', ['1 server error', '2 slow requests']], [$critical->tone, array_map(static fn(CardMessage $message): string => $message->text, $critical->messages)]);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function unavailable(): iterable
    {
        yield 'every screen' => [[], ['Requests', 'Queries', 'Cache', 'HTTP', 'Exceptions', 'Users', 'Background']];
        yield 'no SQL recorded' => [['queries'], ['Requests', 'Cache', 'HTTP', 'Exceptions', 'Users', 'Background']];
        yield 'no exception recorded' => [['exceptions'], ['Requests', 'Queries', 'Cache', 'HTTP', 'Users', 'Background']];
        yield 'no user recorded' => [['users'], ['Requests', 'Queries', 'Cache', 'HTTP', 'Exceptions', 'Background']];
        yield 'the cache alone' => [['http'], ['Requests', 'Queries', 'Cache', 'Exceptions', 'Users', 'Background']];
        yield 'HTTP alone' => [['cache'], ['Requests', 'Queries', 'HTTP', 'Exceptions', 'Users', 'Background']];
        yield 'neither cache nor HTTP' => [['cache', 'http'], ['Requests', 'Queries', 'Exceptions', 'Users', 'Background']];
        yield 'the commands alone' => [['messages', 'tasks'], ['Requests', 'Queries', 'Cache', 'HTTP', 'Exceptions', 'Users', 'Background']];
        yield 'no background work' => [['messages', 'tasks', 'commands'], ['Requests', 'Queries', 'Cache', 'HTTP', 'Exceptions', 'Users']];
    }

    /**
     * @param list<string> $off
     * @param list<string> $names
     */
    #[DataProvider('unavailable')]
    public function testARowOnlyExistsWhileItsScreenIsAvailable(array $off, array $names): void
    {
        $screen = $this->screen($off);
        $view = $screen->view($screen->read(new FixedReader(totals: self::allRaised(), keyTotals: self::lowHitRate()), Period::OneHour, self::NOW), null, Period::OneHour);

        static::assertSame($names, array_map(static fn(CardRow $row): string => $row->name, self::application($view)->rows));
    }

    public function testAScreenUnknownToTheOverviewHasNoRow(): void
    {
        $checks = self::checks();
        $screen = new OverviewScreen($checks, [new RequestsScreen($checks, 1000)], self::versions(), self::settings());

        $view = $screen->view($screen->read(new FixedReader(totals: self::allRaised()), Period::OneHour, self::NOW), null, Period::OneHour);

        static::assertSame(['Requests'], array_map(static fn(CardRow $row): string => $row->name, self::application($view)->rows));
    }

    public function testWithoutReadTheApplicationIsLeftOutAndTheRestStands(): void
    {
        $stack = new StackGlance([self::row('php')], node: 'web-1');

        $view = $this->screen()->view(null, $stack, Period::OneHour);

        static::assertEquals(new Status('Overview'), $view->status);
        static::assertSame('web-1', $view->server);
        static::assertSame([['components'], ['versions', 'configuration']], [self::ids($view->cards->main ?? []), self::ids($view->cards->side ?? [])]);
        static::assertNull($view->raised);
    }

    public function testWithoutStackThereIsNeitherComponentsNorWebServer(): void
    {
        $view = $this->screen(withStack: false)->view(null, null, Period::OneHour);

        static::assertNull($view->server);
        static::assertSame([[], ['versions', 'configuration']], [self::ids($view->cards->main ?? []), self::ids($view->cards->side ?? [])]);

        $read = $this->view(new FixedReader(), withStack: false);

        static::assertNull($read->server);
        static::assertSame(['application'], self::ids($read->cards->main ?? []));
    }

    public function testTheComponentsAreTheRowsOfTheGlanceItsNoticeAndWhatItLeftOut(): void
    {
        $notice = new Notice('warn', 'The live stack needs a working cache');
        $rows = [self::row('php'), self::row('mysql.main')];

        $card = self::components($this->view(new FixedReader(), stack: new StackGlance($rows, $notice, '2 more connections', 'web-1')));

        static::assertSame([$rows, $notice, '2 more connections'], [$card->rows, $card->notice, $card->more]);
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

        $page = self::versionsOf($screen->view(null, null, Period::OneHour));

        static::assertSame([], $source->asked);
        static::assertEquals([new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0'), new CardSetting('jmonitor/collector', 'v2.6.0')], $page->rows);

        $refresh = self::versionsOf($screen->view(null, null, Period::OneHour, true));

        static::assertSame(['jmonitor/jmonitor-bundle', 'jmonitor/collector'], $source->asked);
        static::assertEquals([
            new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0', mark: new Mark('ok', 'Up to date')),
            new CardSetting('jmonitor/collector', 'v2.6.0', mark: new Mark('warn', '2.7.0 available'), link: 'https://github.com/jmonitor/collector/releases/tag/v2.7.0'),
        ], $refresh->rows);
        static::assertEquals($refresh->rows, self::versionsOf($screen->view(null, null, Period::OneHour))->rows, 'a page then shows what the refresh put in the cache');
        static::assertCount(2, $source->asked);
    }

    public function testTheConfigurationIsTheSettingsOfTheBundle(): void
    {
        $card = self::configuration($this->view(new FixedReader()));

        static::assertEquals(self::settings()->settings(), $card->rows);
        static::assertEquals(self::settings()->settings(false), self::configuration($this->screen()->view(null, null, Period::OneHour, storage: false))->rows, 'without a connection to store the metrics in');
    }

    /**
     * @return iterable<string, array{array<string, MetricValue>, bool}>
     */
    public static function emptiness(): iterable
    {
        yield 'nothing' => [[], true];
        yield 'a request' => [[Metric::REQUEST_DURATION => self::counted(1)], false];
        yield 'a command' => [[Metric::COMMAND_DURATION => self::counted(1)], false];
        yield 'a cache read' => [[Metric::CACHE_MISS => self::counted(1)], false];
        yield 'an exception' => [[Metric::EXCEPTION_COUNT => self::counted(1)], false];
        yield 'a message sent' => [[Metric::MESSAGE_SENT => self::counted(1)], false];
        yield 'server errors alone' => [[self::SERVER_ERRORS => self::counted(2)], false];
        yield 'a slow query alone' => [[Metric::QUERY_SLOW => self::counted(1)], false];
        yield 'a count at zero' => [[Metric::MESSAGE_DURATION => new MetricValue(0, 0.0, 0.0)], true];
    }

    /**
     * @param array<string, MetricValue> $totals
     */
    #[DataProvider('emptiness')]
    public function testTheReadIsEmptyWhenNothingIsCounted(array $totals, bool $empty): void
    {
        static::assertSame($empty, $this->screen()->read(new FixedReader(totals: $totals), Period::OneHour, self::NOW)->isEmpty());
    }

    public function testTheViewHandsItsRaisedChecksOn(): void
    {
        $screen = $this->screen();
        $read = $screen->read(new FixedReader(totals: [self::SERVER_ERRORS => self::counted(1)]), Period::OneHour, self::NOW);

        static::assertSame($read->raised, $screen->view($read, null, Period::OneHour)->raised);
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
                new ComposedScreen('cache-http', 'Cache & HTTP', 'What your code waits for besides the database', Space::Application, [new CacheSection($on('cache'), $checks), new HttpSection($on('http'), $checks)]),
                new ExceptionsScreen($on('exceptions'), $checks),
                new UsersScreen($on('users'), $checks, 1000),
                new ComposedScreen('background', 'Background', 'Everything your application does without a visitor waiting for the answer', Space::Application, [
                    new MessagesSection($on('messages'), true, null, $checks),
                    new TasksSection($on('tasks'), new DeclaredTasks(), $checks),
                    new CommandsSection($on('commands'), $checks),
                ]),
            ],
            self::versions($source),
            self::settings(),
            $withStack ? ($stack ?? new FixedGlance(new StackGlance())) : null,
        );
    }

    private function view(FixedReader $reader, Period $period = Period::OneHour, ?StackGlance $stack = null, bool $withStack = true): ScreenView
    {
        $screen = $this->screen(withStack: $withStack);

        return $screen->view($screen->read($reader, $period, self::NOW), $withStack ? $stack ?? new StackGlance() : null, $period);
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

    private static function application(ScreenView $view): Card
    {
        return self::card($view, 'application');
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
