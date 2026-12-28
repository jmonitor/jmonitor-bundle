<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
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
use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Screen\CacheScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\HttpScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\UsersScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheet;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a check of the "ignore_checks" option leaves on its screen: the figure, without a tag nor an alert. */
final class IgnoredChecksTest extends TestCase
{
    private const NOW = 1800000000;
    private const HTTP_4XX = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const HTTP_5XX = Metric::HTTP_STATUS_PREFIX . '5xx';
    private const REQUEST_5XX = Metric::REQUEST_STATUS_PREFIX . '5xx';

    /**
     * @return iterable<string, array{string, \Closure(ApplicationChecks, FixedReader): ScreenView, array<string, int>, string, string, string, list<string>}>
     */
    public static function screens(): iterable
    {
        $requests = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new RequestsScreen($checks, 1000))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');
        $queries = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new QueriesScreen(true, $checks, 100, 10))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');
        $http = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new HttpScreen(true, $checks))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');
        $users = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new UsersScreen(true, $checks, 1000))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');
        $cache = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new CacheScreen(true, $checks))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');
        $messages = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new MessagesSection(true, true, null, $checks))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc', new RaisedChecks([], []));
        $commands = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new CommandsSection(true, $checks))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc', new RaisedChecks([], []));
        $tasks = static fn(ApplicationChecks $checks, FixedReader $reader): ScreenView => (new TasksSection(true, new DeclaredTasks(), $checks))->build($reader, Period::OneHour, self::NOW, 'problems', 'desc', new RaisedChecks([], []));

        $request = [Metric::REQUEST_DURATION => 9, self::REQUEST_5XX => 2, Metric::REQUEST_SLOW => 3];
        yield 'requests.server_errors' => ['requests.server_errors', $requests, $request, 'Server errors', '2', ['3 slow']];
        yield 'requests.slow' => ['requests.slow', $requests, $request, 'Slow requests', '3', ['2 × 5xx']];

        $user = [Metric::USER_DURATION => 9, Metric::USER_ERROR => 2, Metric::USER_SLOW => 3];
        yield 'requests.server_errors, per user' => ['requests.server_errors', $users, $user, 'Server errors', '2', ['3 slow']];
        yield 'requests.slow, per user' => ['requests.slow', $users, $user, 'Slow requests', '3', ['2 × 5xx']];

        yield 'queries.slow' => ['queries.slow', $queries, [Metric::QUERY_DURATION => 9, Metric::QUERY_SLOW => 3], 'Slow queries', '3', []];

        $call = [Metric::HTTP_DURATION => 9, Metric::HTTP_FAILED => 1, self::HTTP_4XX => 2, self::HTTP_5XX => 3];
        yield 'http.failures' => ['http.failures', $http, $call, 'No answer', '1', ['3 × 5xx', '2 × 4xx']];
        yield 'http.errors' => ['http.errors', $http, $call, 'Error responses', '5', ['1 no answer']];

        yield 'cache.low_hit_rate' => ['cache.low_hit_rate', $cache, [Metric::CACHE_HIT => 1, Metric::CACHE_MISS => 40], 'Pools under 50 %', '1', []];

        yield 'messages.failed' => ['messages.failed', $messages, [Metric::MESSAGE_DURATION => 9, Metric::MESSAGE_FAILED => 2, Metric::MESSAGE_RETRIED => 1], 'Failed', '2', ['1 retried']];
        yield 'commands.failed' => ['commands.failed', $commands, [Metric::COMMAND_DURATION => 9, Metric::COMMAND_FAILED => 2], 'Failed', '2', []];
        yield 'tasks.failed' => ['tasks.failed', $tasks, [Metric::TASK_DURATION => 9, Metric::TASK_FAILED => 2], 'Failed', '2', []];
    }

    /**
     * @param \Closure(ApplicationChecks, FixedReader): ScreenView $build
     * @param array<string, int>                                   $counts metric type => count of the only row
     * @param list<string>                                         $left   the tags the row keeps
     */
    #[DataProvider('screens')]
    public function testAnIgnoredCheckLeavesItsFigureWithoutTagNorAlert(string $id, \Closure $build, array $counts, string $label, string $value, array $left): void
    {
        $raised = $build(self::checks(), self::reader($counts));
        $ignored = $build(self::checks($id), self::reader($counts));

        $tile = self::tile($raised, $label);
        static::assertSame([$value, $id], [$tile->value, $tile->check?->id]);
        static::assertNotNull($tile->tag);
        static::assertCount(\count($left) + 1 + ($id === 'http.errors' ? 1 : 0), self::tags($raised));

        $tile = self::tile($ignored, $label);
        static::assertSame([$value, null, null, null, null], [$tile->value, $tile->check, $tile->tag, $tile->sort, $tile->table]);
        static::assertSame($left, self::tags($ignored));
        if ($left === [] && $ignored->tables !== []) {
            static::assertSame([], array_filter($ignored->tables[0]->rows[0]->cells, static fn($cell): bool => \in_array($cell->tone, ['warn', 'bad'], true)));
        }
    }

    public function testOnlyTheIgnoredPoolLeavesTheCount(): void
    {
        $low = [Metric::CACHE_HIT => new MetricValue(1, 0.0, 0.0), Metric::CACHE_MISS => new MetricValue(40, 0.0, 0.0)];
        $rows = [new ReportRow('h1', 'search', null, $low), new ReportRow('h2', 'app.low', null, $low)];
        $screen = new CacheScreen(true, self::checks('cache.low_hit_rate:search'));

        $view = $screen->build(new FixedReader(new Report($rows, null, 2)), Period::OneHour, self::NOW, 'problems', 'desc');

        $tile = self::tile($view, 'Pools under 50 %');
        static::assertSame(['1', 'With 20 reads or more. 1 more ignored.', '1 pool under 50 %'], [$tile->value, $tile->definition, $tile->check?->headline]);
        $sheets = $view->detail[0] ?? null;
        static::assertInstanceOf(Sheets::class, $sheets);
        static::assertSame(
            [['app.low', '2.4 %', 'warn', 1], ['search', '2.4 %', 'ok', 0]],
            array_map(static fn(Sheet $sheet): array => [$sheet->name, $sheet->value, $sheet->tone, \count($sheet->tags)], $sheets->sheets),
        );
    }

    public function testTheRepeatedQueriesStayListedWithoutATag(): void
    {
        $query = new ReportRow('q', 'abc', 'SELECT 1', [Metric::QUERY_DURATION => new MetricValue(12, 12.0, 1.0)]);
        $key = Entry::TYPE_REQUEST . Entry::KEY_SEPARATOR . 'GET home' . Entry::KEY_SEPARATOR . 'abc';
        $repeat = new ReportRow('r', $key, $key, [Metric::NPLUS1_CALLS => new MetricValue(1, 12.0, 12.0), Metric::NPLUS1_DURATION => new MetricValue(1, 12.0, 12.0)]);
        $reader = static fn(): FixedReader => new FixedReader(
            static fn(ReportQuery $asked): Report => $asked->family === Family::NPlusOne ? new Report([$repeat], null, 1) : new Report([$query], null, 1),
            ['abc' => 'SELECT 1'],
            [Metric::NPLUS1_CALLS => new MetricValue(1, 12.0, 12.0)],
        );
        $build = static fn(ApplicationChecks $checks): ScreenView => (new QueriesScreen(true, $checks, 100, 10))->build($reader(), Period::OneHour, self::NOW, 'problems', 'desc');

        static::assertSame(['N+1'], self::tags($build(self::checks())));

        $ignored = $build(self::checks('queries.repeated'));
        $tile = self::tile($ignored, 'Repeated queries');
        static::assertSame(['1', null, null], [$tile->value, $tile->check, $tile->tag]);
        static::assertSame([], self::tags($ignored));
        static::assertSame(['nplus1'], array_values(array_map(static fn(Table $table): string => $table->id, array_filter($ignored->detail, static fn(object $part): bool => $part instanceof Table))));
        static::assertSame('total', $ignored->sort);
    }

    public function testNoTaskIsLateNorCountedWhileTheCheckIsIgnored(): void
    {
        $view = (new TasksSection(true, new DeclaredTasks(), self::checks('tasks.late')))->build(self::reader([Metric::TASK_DURATION => 1]), Period::OneHour, self::NOW, 'next', 'asc', new RaisedChecks([], []));

        static::assertSame(['Runs', 'Failed'], array_map(static fn(Tile $tile): string => $tile->label, $view->tiles));
    }

    /**
     * @return iterable<string, array{list<string>, class-string, list<string>, string, string}>
     */
    public static function orders(): iterable
    {
        yield 'users, without the errors' => [['requests.server_errors'], 'users', [Metric::USER_SLOW], 'count'];
        yield 'users, without the slow ones' => [['requests.slow'], 'users', [Metric::USER_ERROR], 'count'];
        yield 'users, without both' => [['requests.server_errors', 'requests.slow'], 'users', [Metric::USER_DURATION], 'count'];
        yield 'calls, without the failures' => [['http.failures'], 'http', [self::HTTP_5XX, self::HTTP_4XX], 'count'];
        yield 'calls, without the errors' => [['http.errors'], 'http', [Metric::HTTP_FAILED], 'count'];
        yield 'calls, without both' => [['http.errors', 'http.failures'], 'http', [Metric::HTTP_DURATION], 'avg'];
        yield 'queries, without the slow ones' => [['queries.slow'], 'queries', [Metric::NPLUS1_CALLS], 'count'];
    }

    /**
     * @param list<string> $ignored
     * @param list<string> $metrics
     */
    #[DataProvider('orders')]
    public function testAnIgnoredCheckDoesNotOrderTheProblems(array $ignored, string $screen, array $metrics, string $field): void
    {
        $checks = self::checks(...$ignored);
        $reader = new FixedReader();
        $screen = match ($screen) {
            'users' => new UsersScreen(true, $checks, 1000),
            'http' => new HttpScreen(true, $checks),
            default => new QueriesScreen(true, $checks, 100, 10),
        };

        $screen->build($reader, Period::OneHour, self::NOW, 'problems', 'desc');

        static::assertSame([$metrics, $field], [[$reader->queries[0]->sortMetric, ...array_column($reader->queries[0]->then, 0)], $reader->queries[0]->sortField]);
    }

    public function testTheRoutesWithTheirOwnThresholdAreToldInTheDefinition(): void
    {
        $view = (new RequestsScreen(self::checks(), 1000, ['app_ai' => 8000]))->build(self::reader([Metric::REQUEST_DURATION => 1]), Period::OneHour, self::NOW, 'problems', 'desc');

        static::assertStringEndsWith(' or more, or the threshold of their route.', (string) self::tile($view, 'Slow requests')->definition);
    }

    private static function checks(string ...$ignored): ApplicationChecks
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
            new LateTasksCheck(),
            new FailedCommandsCheck(),
        ], array_values($ignored));
    }

    /** @param array<string, int> $counts metric type => count of the only row */
    private static function reader(array $counts): FixedReader
    {
        $metrics = array_map(static fn(int $count): MetricValue => new MetricValue($count, (float) $count, (float) self::NOW), $counts);
        $key = isset($counts[Metric::TASK_DURATION]) ? (new TaskKey('default', 'a', 'app:run', 'every 1 day'))->toString() : 'GET row';

        return new FixedReader(new Report([new ReportRow('h1', $key, null, $metrics)], null, 1, null, $metrics), totals: $metrics);
    }

    private static function tile(ScreenView $view, string $label): Tile
    {
        foreach ($view->tiles as $tile) {
            if ($tile->label === $label) {
                return $tile;
            }
        }

        static::fail(sprintf('No "%s" tile.', $label));
    }

    /** @return list<string> */
    private static function tags(ScreenView $view): array
    {
        $sheets = $view->detail[0] ?? null;

        return array_map(static fn(Tag $tag): string => $tag->text, $sheets instanceof Sheets ? $sheets->sheets[0]->tags : $view->tables[0]->rows[0]->cells['problems']->tags);
    }
}
