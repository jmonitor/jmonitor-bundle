<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Recording\Recorder;
use Jmonitor\JmonitorBundle\Recording\Sql\Dbal\Middleware;
use Jmonitor\JmonitorBundle\Recording\Sql\SqlDialect;
use Jmonitor\JmonitorBundle\Recording\Sql\SqlNormalizer;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalReader;
use Jmonitor\JmonitorBundle\Storage\Dbal\KeysTable;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\ConnectionLogger;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Service\ResetInterface;

final class SqlRecordingTest extends WebTestCase
{
    use PollsThePage;

    private const N_PLUS_ONE_SQL = 'SELECT * FROM demo_items WHERE id = ?';

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-sql-recording-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testAnNPlusOneEndsUpInStorage(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $this->flush();

        $queries = $this->read(Family::Query, Metric::QUERY_DURATION);
        $query = self::rowLabelled($queries, self::N_PLUS_ONE_SQL);
        static::assertSame(12, $query->count(Metric::QUERY_DURATION));

        $id = SqlNormalizer::id(self::N_PLUS_ONE_SQL);
        $nPlusOne = $this->read(Family::NPlusOne, Metric::NPLUS1_DURATION)->rows;
        static::assertCount(1, $nPlusOne);
        static::assertSame('request' . Entry::KEY_SEPARATOR . 'GET app_n_plus_one' . Entry::KEY_SEPARATOR . $id, $nPlusOne[0]->key);
        static::assertSame(12.0, $nPlusOne[0]->max(Metric::NPLUS1_CALLS));

        $route = self::rowKeyed($this->read(Family::Request), 'GET app_n_plus_one');
        static::assertGreaterThanOrEqual(12.0, $route->sum(Metric::REQUEST_SQL_COUNT));
    }

    public function testARepeatedQueryShowsOnItsTileAndLeadsToTheTableOfRepeatedQueries(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(['sql' => ['slow_threshold' => 60000]])]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $queries = self::requestUntil($client, '/jmonitor/queries', 'tr[data-jm-nplus1="GET app_n_plus_one"][data-jm-repeats-max="12"]');

        $modal = $queries->filter('#jm-modal[open]');
        static::assertSame(['jm-modal__aside', 'jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Queries'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertStringContainsString('jm-modal__frame--wide', (string) $modal->filter('[data-jm-modal-content]')->attr('class'));
        static::assertSame(['Activity', 'Slow queries', 'Repeated queries (N+1) Warning'], $modal->filter('h3.jm-dheading')->each(static fn(Crawler $heading): string => $heading->text()));
        static::assertCount(0, $modal->filter('.jm-mtotals'));
        $activity = $modal->filter('#jm-detail-queries-activity');
        static::assertSame(
            ['13', '12', '1', '0', '1'],
            [
                $activity->filter('[data-jm-figure="Queries"]')->attr('data-jm-value'),
                $activity->filter('[data-jm-figure="SELECT"]')->attr('data-jm-value'),
                $activity->filter('[data-jm-figure="Other"]')->attr('data-jm-value'),
                $modal->filter('#jm-detail-queries-slow .jm-bigvalue')->attr('data-jm-value'),
                $modal->filter('#jm-detail-queries-repeats [data-jm-figure="repeated query"]')->attr('data-jm-value'),
            ],
        );
        static::assertSame(['Hide SELECT', 'Hide INSERT', 'Hide UPDATE', 'Hide DELETE', 'Hide Other'], $modal->filter('#jm-plot-queries-statements .jm-plot__toggle')->each(static fn(Crawler $key): string => $key->text()));
        static::assertSame(['GET app_n_plus_one'], $modal->filter('#jm-detail-queries-entry-points [data-jm-figure]')->each(static fn(Crawler $line): string => (string) $line->attr('data-jm-figure')));
        $checks = $modal->filter('.jm-mchecks [data-jm-check]');
        static::assertSame([['queries.repeated', 'Warning 1 repeated query (N+1) queries.repeated']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), $check->text()]));
        static::assertSame('/jmonitor/queries?period=1h#jm-nplus1-wrap', $checks->filter('a')->attr('href'));
        $tag = $queries->filter('tr[data-jm-query][data-jm-executions="12"] .jm-tag--warn');
        static::assertSame(['N+1'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/queries?period=1h&all=nplus1#jm-nplus1-wrap'], [$tag->nodeName(), $tag->attr('href')]);
        static::assertMatchesRegularExpression('/^jm-queries-[0-9a-f]{16}-tag-table-nplus1$/', (string) $tag->attr('id'));
        static::assertStringContainsString('demo_items', $queries->filter('tr[data-jm-query][data-jm-executions="12"]')->text());
        $repeated = $queries->filter('#jm-nplus1-wrap');
        static::assertSame('Repeated queries (N+1)', $repeated->attr('aria-label'));
        static::assertCount(0, $queries->filter('#jm-slow-wrap, #jm-nplus1-fold'));
        static::assertCount(0, $queries->filter('.jm-panel__meta'));
        static::assertSame(['Where', 'Query', 'Times', 'Repeats', 'Total time'], $repeated->filter('thead th')->each(static fn(Crawler $th): string => trim($th->text())));
        static::assertSame('12.0', $repeated->filter('tr[data-jm-nplus1="GET app_n_plus_one"] td')->eq(2)->text());
        static::assertSame(['queries' => 'warn'], self::raisedCards($client));

        $requests = $client->request('GET', '/jmonitor/requests');
        static::assertResponseIsSuccessful();

        $tag = $requests->filter('tr[data-jm-route="GET app_n_plus_one"] .jm-tag--warn');
        static::assertSame(['N+1'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/queries?period=1h&all=nplus1#jm-nplus1-wrap'], [$tag->nodeName(), $tag->attr('href')]);
        static::assertMatchesRegularExpression('/^jm-routes-[0-9a-f]{16}-tag-queries-table-nplus1$/', (string) $tag->attr('id'));
        static::assertCount(0, $requests->filter('#jm-modal [data-jm-check]'), 'the check of Queries is told on Queries');
        static::assertSame(['queries' => 'warn'], self::raisedCards($client));

        $landing = $client->request('GET', (string) $tag->attr('href'));
        static::assertResponseIsSuccessful();
        static::assertCount(1, $landing->filter('#jm-nplus1-wrap tr[data-jm-nplus1="GET app_n_plus_one"]'));
    }

    public function testASlowQueryShowsOnItsTileAndInTheTable(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);
        $recorder = static::getContainer()->get(Recorder::class);
        \assert($recorder instanceof Recorder);

        $token = $recorder->begin(Entry::TYPE_REQUEST, microtime(true));
        $recorder->addSql('SELECT * FROM demo_orders WHERE customer_id = 42', 250.0, SqlDialect::Sqlite);
        $recorder->addSql('SELECT * FROM demo_orders WHERE customer_id = 43', 20.0, SqlDialect::Sqlite);
        $recorder->end($token, 'GET app_hello', 300.0);
        $this->flush();

        $crawler = $client->request('GET', '/jmonitor/queries');
        static::assertResponseIsSuccessful();

        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['Activity', 'Slow queries Warning', 'Repeated queries (N+1)'], $modal->filter('h3.jm-dheading')->each(static fn(Crawler $heading): string => $heading->text()));
        static::assertSame(
            ['2', '1', '50 %', '1', '250 ms', '0'],
            [
                $modal->filter('#jm-detail-queries-activity [data-jm-figure="Queries"]')->attr('data-jm-value'),
                $modal->filter('#jm-detail-queries-slow [data-jm-figure="100 ms or more"]')->attr('data-jm-value'),
                str_replace("\u{a0}", ' ', (string) $modal->filter('#jm-detail-queries-slow [data-jm-figure="Share of the queries"]')->attr('data-jm-value')),
                $modal->filter('#jm-detail-queries-slow [data-jm-figure="Distinct queries"]')->attr('data-jm-value'),
                $modal->filter('#jm-detail-queries-slow [data-jm-figure="Slowest"]')->attr('data-jm-value'),
                $modal->filter('#jm-detail-queries-repeats [data-jm-figure="repeated queries"]')->attr('data-jm-value'),
            ],
        );
        $checks = $crawler->filter('#jm-modal .jm-mchecks [data-jm-check]');
        static::assertSame([['queries.slow', 'Warning 1 slow query queries.slow']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), $check->text()]));
        static::assertSame('/jmonitor/queries?period=1h#jm-slow-wrap', $checks->filter('a')->attr('href'));
        static::assertCount(0, $crawler->filter('#jm-nplus1-wrap'));
        $slow = $crawler->filter('#jm-slow-wrap');
        static::assertSame('Slow queries', $slow->attr('aria-label'));
        static::assertSame(['Query', 'Slow runs', 'Runs', 'Avg', 'Max'], $slow->filter('thead th')->each(static fn(Crawler $th): string => trim($th->text())));
        static::assertSame(['SELECT * FROM demo_orders WHERE customer_id = ?'], $slow->filter('tr[data-jm-slow-query][data-jm-slow="1"] .jm-sql')->each(static fn(Crawler $sql): string => $sql->text()));
        $row = $crawler->filter('#jm-queries-wrap tr[data-jm-query][data-jm-executions="2"]');
        static::assertSame('SELECT * FROM demo_orders WHERE customer_id = ?', $row->filter('.jm-sql')->text());
        static::assertSame(['span', '1 slow'], [$row->filter('.jm-tag--warn')->nodeName(), $row->filter('.jm-tag--warn')->text()]);
        static::assertSame(['queries' => 'warn'], self::raisedCards($client));
    }

    public function testTheQueriesOfJMonitorAreNeverRecorded(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        $client->request('GET', '/n-plus-one');
        $this->flush();
        $client->request('GET', '/jmonitor/');
        static::assertResponseIsSuccessful();
        $this->flush();
        $client->request('GET', '/jmonitor/');
        $this->flush();

        $labels = array_map('strval', $this->connection()->fetchFirstColumn('SELECT metric_key FROM ' . KeysTable::NAME));
        static::assertContains('GET app_hello', $labels);
        static::assertContains(self::N_PLUS_ONE_SQL, $labels);
        foreach ($labels as $label) {
            static::assertStringNotContainsString('jmonitor_', $label);
        }
    }

    public function testAQueryOutsideAnyRequestIsNotRecorded(): void
    {
        static::bootKernel(['jmonitor' => $this->recording(), 'debug' => false]);
        $connection = $this->connection();

        $connection->executeQuery('SELECT 1')->fetchOne();
        static::assertSame([], $this->slotFiles());
        $this->flush();
        static::assertSame([], $this->read(Family::Query, Metric::QUERY_DURATION)->rows);

        $before = memory_get_usage();
        for ($i = 0; $i < 10_000; ++$i) {
            $connection->executeQuery('SELECT 1')->fetchOne();
        }

        static::assertLessThanOrEqual(1024 * 1024, memory_get_usage() - $before);
        static::assertSame([], $this->slotFiles());
    }

    public function testAFailingQueryOfTheApplicationIsLeftAlone(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/sql-error');
        static::assertResponseIsSuccessful();
        $class = (string) $client->getResponse()->getContent();
        static::assertTrue(is_a($class, DbalException::class, true), $class);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        $this->flush();

        $routes = $this->read(Family::Request);
        static::assertSame(1, self::rowKeyed($routes, 'GET app_hello')->count(Metric::REQUEST_DURATION));
        static::assertSame(1.0, self::rowKeyed($routes, 'GET app_sql_error')->sum(Metric::REQUEST_SQL_COUNT));
    }

    public function testSqlRecordingCanBeSwitchedOff(): void
    {
        static::bootKernel(['jmonitor' => $this->recording()]);
        static::assertTrue($this->hasTheMiddleware());
        self::ensureKernelShutdown();

        $client = static::createClient(['jmonitor' => $this->recording(['sql' => ['enabled' => false]])]);
        static::assertFalse($this->hasTheMiddleware());

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $this->flush();

        $report = $this->read(Family::Query, Metric::QUERY_DURATION);
        static::assertSame([], $report->rows);
        static::assertNull($report->other);
    }

    public function testAnOpenUnitIsForgottenWhenTheServicesAreReset(): void
    {
        static::bootKernel(['jmonitor' => $this->recording()]);
        $recorder = static::getContainer()->get(Recorder::class);
        \assert($recorder instanceof Recorder);
        $resetter = static::getContainer()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);

        $recorder->begin(Entry::TYPE_REQUEST, microtime(true));
        static::assertTrue($recorder->isRecording());
        $resetter->reset();

        static::assertFalse($recorder->isRecording());
    }

    public function testALoggerThatNeedsTheConnectionIsOnlyBuiltOnTheFirstFailure(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'debug' => false, 'connection_logger' => true]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $this->flush();
        static::assertSame(12, self::rowLabelled($this->read(Family::Query, Metric::QUERY_DURATION), self::N_PLUS_ONE_SQL)->count(Metric::QUERY_DURATION));

        $recorder = static::getContainer()->get(Recorder::class);
        \assert($recorder instanceof Recorder);
        $token = $recorder->begin(Entry::TYPE_REQUEST, microtime(true));
        $recorder->addSql('SELECT 1', \INF, SqlDialect::Sqlite);
        $recorder->end($token, 'GET app_hello', 1.0);

        $logger = static::getContainer()->get('logger');
        static::assertInstanceOf(ConnectionLogger::class, $logger);
        static::assertSame($this->connection(), $logger->connection);
        static::assertCount(1, array_filter($logger->records, static fn(string $record): bool => str_starts_with($record, 'error JMonitor could not record a unit of work')));
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, debug?: bool, connection_logger?: bool} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel('test', $options['debug'] ?? true, $options['jmonitor'] ?? [], withConnectionLogger: $options['connection_logger'] ?? false);
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function recording(array $options = []): array
    {
        return ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir, ...$options]];
    }

    private function read(Family $family, ?string $sortMetric = null): Report
    {
        return (new DbalReader($this->connection()))->read(new ReportQuery(Period::OneHour, time(), $family, $sortMetric));
    }

    /** @return array<string, string> screen => tone of its card, for the cards that are not healthy */
    private static function raisedCards(KernelBrowser $client): array
    {
        $cards = [];
        $client->request('GET', '/jmonitor/_fragment?cards=1')->filter('.jm-digest')->each(static function (Crawler $card) use (&$cards): void {
            $tone = (string) $card->attr('data-jm-verdict');
            if (\in_array($tone, ['warn', 'bad'], true)) {
                $cards[(string) preg_replace('/^jm-digest-/', '', (string) $card->attr('aria-labelledby'))] = $tone;
            }
        });

        return $cards;
    }

    private static function rowLabelled(Report $report, string $label): ReportRow
    {
        foreach ($report->rows as $row) {
            if ($row->label === $label) {
                return $row;
            }
        }

        static::fail(sprintf('No row is labelled "%s".', $label));
    }

    private static function rowKeyed(Report $report, string $key): ReportRow
    {
        foreach ($report->rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }

        static::fail(sprintf('No row has the key "%s".', $key));
    }

    private function hasTheMiddleware(): bool
    {
        foreach ($this->connection()->getConfiguration()->getMiddlewares() as $middleware) {
            if ($middleware instanceof Middleware) {
                return true;
            }
        }

        return false;
    }

    private function flush(): void
    {
        $flusher = static::getContainer()->get(Flusher::class);
        \assert($flusher instanceof Flusher);

        self::advanceUntil(function () use ($flusher): bool {
            static::assertTrue($flusher->flush());
            static::assertNull($flusher->lastFailure());

            return $this->slotFiles() === [];
        }, 'The buffer was not drained within 10 s.');
    }

    /**
     * @return list<string>
     */
    private function slotFiles(): array
    {
        return glob($this->bufferDir . '/*/*.ndjson') ?: [];
    }

    private function connection(): Connection
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }
}
