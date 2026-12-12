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
        static::assertSame(['jm-card', 'jm-card'], $modal->filter('.jm-modal__main')->children()->each(static fn(Crawler $block): string => explode(' ', (string) $block->attr('class'))[0]));
        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Queries', 'SQL time', 'Slow queries', 'Repeated queries'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame(['0', '1 Warning'], [$figures->eq(2)->filter('dd')->text(), $figures->eq(3)->filter('dd')->text()]);
        $checks = $modal->filter('.jm-mchecks [data-jm-check]');
        static::assertSame([['queries.repeated', 'Warning 1 repeated query (N+1) queries.repeated']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), $check->text()]));
        static::assertSame('/jmonitor/queries?period=1h&sort=total&dir=desc#jm-nplus1-wrap', $checks->filter('a')->attr('href'));
        $tag = $queries->filter('tr[data-jm-query][data-jm-executions="12"] .jm-tag--warn');
        static::assertSame(['N+1'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/queries?period=1h&sort=total&dir=desc#jm-nplus1-wrap'], [$tag->nodeName(), $tag->attr('href')]);
        static::assertMatchesRegularExpression('/^jm-queries-[0-9a-f]{16}-tag-table-nplus1$/', (string) $tag->attr('id'));
        static::assertStringContainsString('demo_items', $queries->filter('tr[data-jm-query][data-jm-executions="12"]')->text());
        $repeated = $queries->filter('#jm-nplus1-wrap');
        static::assertSame('jm-nplus1-title', $repeated->attr('aria-labelledby'));
        static::assertSame('Repeated queries (N+1)', $queries->filter('h3#jm-nplus1-title')->text());
        static::assertCount(0, $queries->filter('.jm-panel__meta'));
        static::assertSame(['Where', 'Query', 'Calls', 'Repeats', 'Total time'], $repeated->filter('thead th')->each(static fn(Crawler $th): string => trim($th->text())));
        static::assertSame('12.0', $repeated->filter('tr[data-jm-nplus1="GET app_n_plus_one"] td')->eq(2)->text());
        static::assertSame(['queries' => 'warn'], self::raisedCards($client));

        $requests = $client->request('GET', '/jmonitor/requests');
        static::assertResponseIsSuccessful();

        $tag = $requests->filter('tr[data-jm-route="GET app_n_plus_one"] .jm-tag--warn');
        static::assertSame(['N+1'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/queries?period=1h#jm-nplus1-wrap'], [$tag->nodeName(), $tag->attr('href')]);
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

        $figures = $crawler->filter('#jm-modal[open] .jm-mtotals [data-jm-figure]');
        static::assertSame(['2', '270 ms', '1 Warning', '0'], $figures->each(static fn(Crawler $figure): string => $figure->filter('dd')->text()));
        static::assertSame('100 ms or more.', $figures->eq(2)->attr('title'));
        $checks = $crawler->filter('#jm-modal .jm-mchecks [data-jm-check]');
        static::assertSame([['queries.slow', 'Warning 1 slow query queries.slow']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), $check->text()]));
        static::assertSame('/jmonitor/queries?period=1h&sort=problems&dir=desc#jm-queries-wrap', $checks->filter('a')->attr('href'));
        static::assertCount(0, $crawler->filter('#jm-nplus1-wrap'));
        $row = $crawler->filter('tr[data-jm-query][data-jm-executions="2"]');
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
            foreach (['warn', 'bad'] as $tone) {
                if ($card->filter('.jm-digest__head .jm-card__dot--' . $tone)->count() > 0) {
                    $cards[(string) preg_replace('/^.*jm-digest--/', '', (string) $card->attr('class'))] = $tone;
                }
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
        $deadline = microtime(true) + 10;

        do {
            static::assertTrue($flusher->flush());
            static::assertNull($flusher->lastFailure());
            if ($this->slotFiles() === []) {
                return;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        static::fail('The buffer was not drained within 10 s.');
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
