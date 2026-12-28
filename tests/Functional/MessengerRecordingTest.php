<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Recording\MessengerRecorder;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Message\BatchPing;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Message\BatchPingHandler;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Message\Ping;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final class MessengerRecordingTest extends WebTestCase
{
    use PollsThePage;

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-messenger-recording-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testMessagesSentByARequestThenHandledByAWorker(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch');
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '3']));

        $this->flush();
        $ping = self::rowKeyed($this->read(Family::Message), Ping::class);
        static::assertSame(3, $ping->count(Metric::MESSAGE_SENT));
        static::assertSame(3, $ping->count(Metric::MESSAGE_DURATION));
        static::assertSame(3.0, $ping->sum(Metric::MESSAGE_SQL_COUNT));
        static::assertTrue(static::getContainer()->has(MessengerRecorder::class));
    }

    public function testWithoutServiceResetsEveryMessageIsStillRecorded(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch');
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '3', '--no-reset' => null]));

        $this->flush();
        $ping = self::rowKeyed($this->read(Family::Message), Ping::class);
        static::assertSame(3, $ping->count(Metric::MESSAGE_DURATION));
        static::assertSame(3.0, $ping->sum(Metric::MESSAGE_SQL_COUNT));
    }

    public function testAFailingMessageIsRetriedThenFails(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch', ['mode' => 'fail', 'count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '2']));

        $this->flush();
        $ping = self::rowKeyed($this->read(Family::Message), Ping::class);
        static::assertSame(1, $ping->count(Metric::MESSAGE_SENT));
        static::assertSame(1, $ping->count(Metric::MESSAGE_RETRIED));
        static::assertSame(1, $ping->count(Metric::MESSAGE_FAILED));
        static::assertSame(2, $ping->count(Metric::MESSAGE_DURATION));
        static::assertSame(2, self::rowKeyed($this->read(Family::Exception), 'DomainException')->count(Metric::EXCEPTION_COUNT));
        $where = self::rowKeyed($this->read(Family::ExceptionWhere), (new EntryPointKey(Entry::TYPE_MESSAGE, Ping::class, 'DomainException'))->toString());
        static::assertSame(2, $where->count(Metric::EXCEPTION_WHERE_COUNT));
    }

    public function testAFailedMessageIsCriticalOnBackground(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch', ['mode' => 'fail', 'count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '2']));
        $crawler = self::requestUntil($client, '/jmonitor/background', 'section#jm-messages tr[data-jm-message][data-jm-sent="1"][data-jm-handled="2"]');

        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['Background'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--bad'));
        static::assertCount(0, $modal->filter('.jm-tile'));
        static::assertSame(['Handled' => '2', 'Sent' => '1', 'Peak' => '1 sent', 'Failed' => '1', 'Retried' => '1'], array_combine(
            $modal->filter('#jm-detail-messages-flow [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')),
            $modal->filter('#jm-detail-messages-flow [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')),
        ));
        static::assertSame(['jm-drow', 'jm-card jm-mchecks jm-mchecks--bad'], $modal->filter('.jm-modal__main > .jm-modal__lead')->children()->each(static fn(Crawler $block): string => explode(' jm-drow--', (string) $block->attr('class'))[0]));
        static::assertCount(0, $modal->filter('.jm-modal__aside'));
        static::assertSame(['Handled', 'Sent', 'Retried', 'Failed'], $modal->filter('#jm-plot-messages-flow .jm-plot__keys > li')->each(static fn(Crawler $key): string => $key->text()));
        static::assertContains('jm-sheet__cell jm-sheet__cell--bad', $modal->filter('#jm-plot-messages-flow svg.jm-sheet__strip > rect')->each(static fn(Crawler $cell): string => (string) $cell->attr('class')));
        static::assertContains('jm-pulse__bar jm-pulse__bar--bad', $modal->filter('section#jm-messages svg.jm-pulse rect.jm-pulse__bar')->each(static fn(Crawler $bar): string => (string) $bar->attr('class')));
        $check = $modal->filter('[data-jm-check="messages.failed"]');
        static::assertSame(['bad', 'Critical 1 failed message messages.failed'], [$check->attr('data-jm-severity'), $check->text()]);
        static::assertSame('/jmonitor/background?period=1h&sort=messages.problems&dir=desc#jm-messages', $check->filter('a')->attr('href'));
        $row = $crawler->filter('section#jm-messages tr[data-jm-message][data-jm-handled="2"]');
        static::assertSame(Ping::class, $row->attr('data-jm-message'));
        static::assertSame(['1 failed', '1 retried'], $row->filter('.jm-tag')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['jm-tag jm-tag--bad', 'jm-tag jm-tag--warn'], $row->filter('.jm-tag')->each(static fn(Crawler $tag): string => (string) $tag->attr('class')));
        static::assertSame(['a', 'span'], $row->filter('.jm-tag')->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame('/jmonitor/exceptions?period=1h', $row->filter('a.jm-tag')->attr('href'));
        static::assertMatchesRegularExpression('/^jm-messages-[0-9a-f]{16}-tag-exceptions$/', (string) $row->filter('a.jm-tag')->attr('id'));
    }

    public function testAFailedMessageKeepsTheCardOfBackgroundCriticalBehindEveryModal(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch', ['mode' => 'fail', 'count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '2']));
        $card = '#jm-main .jm-digest--background[data-jm-verdict="bad"]';
        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', $card);
        $screens = array_values(array_unique($crawler->filter('#jm-main .jm-digest a.jm-digest__open')->each(static fn(Crawler $open): string => explode('#', (string) $open->attr('href'))[0])));

        static::assertContains('/jmonitor/requests?period=1h', $screens);
        static::assertGreaterThan(1, \count($screens));

        foreach ($screens as $screen) {
            $crawler = $client->request('GET', $screen . '&rest=1');

            static::assertResponseIsSuccessful();
            static::assertCount(1, $crawler->filter($card), $screen);
            static::assertCount(1, $crawler->filter('#jm-modal[open] [data-jm-modal-content]'), $screen);
            static::assertSame($screen === '/jmonitor/background?period=1h' ? 1 : 0, $crawler->filter('#jm-modal [data-jm-check="messages.failed"]')->count(), $screen);
        }
    }

    public function testAFailedMessageIsCriticalOnTheCardOfBackgroundWithItsLine(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch', ['mode' => 'fail', 'count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '2']));
        $crawler = self::requestUntil($client, '/jmonitor/overview?rest=1', '.jm-digest--background .jm-face .jm-tag--bad:contains("1 failed")');

        $row = $crawler->filter('.jm-digests > .jm-digest--background');
        static::assertSame(['Background', 'bad'], [$row->attr('aria-label'), $row->attr('data-jm-verdict')]);
        $card = $row->filter('section[aria-labelledby="jm-digest-background-messages"]');
        static::assertCount(1, $card);
        static::assertSame('/jmonitor/background?period=1h#jm-messages', $card->filter('a.jm-digest__open')->attr('href'));
        static::assertSame('Messages', $card->filter('.jm-digest__head > h2')->text());
        static::assertSame(['Ping', Ping::class], [$card->filter('.jm-face__items code')->text(), $card->filter('.jm-face__items code')->attr('title')]);
        static::assertSame('1 failed', $card->filter('.jm-face .jm-tag--bad')->text());
        static::assertSame('Top by problems', $card->filter('.jm-digest__top')->text());
    }

    public function testAMessageSentWhileHandlingAnotherIsCounted(): void
    {
        $client = static::createClient($this->options(messenger: true));

        $client->request('GET', '/dispatch', ['mode' => 'send', 'count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '2']));

        $this->flush();
        $ping = self::rowKeyed($this->read(Family::Message), Ping::class);
        static::assertSame(2, $ping->count(Metric::MESSAGE_SENT));
        static::assertSame(2, $ping->count(Metric::MESSAGE_DURATION));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function workerRegimes(): iterable
    {
        yield 'services reset after each message' => [[]];
        yield 'services never reset' => [['--no-reset' => null]];
    }

    /**
     * @param array<string, mixed> $regime
     */
    #[DataProvider('workerRegimes')]
    public function testMessagesHandledInABatchAreNotCounted(array $regime): void
    {
        static::bootKernel($this->options(messenger: true));
        $this->sendToTheBatchTransport(new Ping(), ...[...array_map(static fn(): BatchPing => new BatchPing(), range(1, BatchPingHandler::SIZE)), new Ping()]);

        static::assertSame(0, $this->consume(['receivers' => ['batch'], '--limit' => (string) (BatchPingHandler::SIZE + 2), ...$regime]));

        $this->flush();
        $this->assertOnlyThePingsAreCounted(2);
    }

    /**
     * @param array<string, mixed> $regime
     */
    #[DataProvider('workerRegimes')]
    public function testAnUnfinishedBatchProcessedWhenTheWorkerStopsIsNotCounted(array $regime): void
    {
        static::bootKernel($this->options(messenger: true));
        $this->sendToTheBatchTransport(new Ping(), new BatchPing(), new BatchPing());

        static::assertSame(0, $this->consume(['receivers' => ['batch'], '--limit' => '3', ...$regime]));

        $this->flush();
        $this->assertOnlyThePingsAreCounted(1);
    }

    public function testAScheduledCommandIsATaskAndNotACommand(): void
    {
        static::bootKernel($this->options(scheduler: true));

        static::assertSame(0, $this->consume(['receivers' => ['scheduler_default'], '--limit' => '1']));

        $this->flush();
        $tasks = array_values(array_filter(
            array_map(static fn(ReportRow $row): ?TaskKey => TaskKey::parse($row->key), $this->read(Family::Task)->rows),
            static fn(?TaskKey $key): bool => $key !== null && $key->schedule === 'default' && $key->label === 'app:work',
        ));
        static::assertCount(1, $tasks);
        static::assertNotContains('app:work', array_column($this->read(Family::Command)->rows, 'key'));
    }

    public function testTheRecordingSwitchReadFromTheEnvironmentAtRuntimeCoversCommandsAndMessages(): void
    {
        $options = [
            'jmonitor' => ['recording' => ['enabled' => '%env(bool:JMONITOR_TEST_RECORDING)%', 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]],
            'messenger' => true,
        ];

        try {
            self::setEnv('JMONITOR_TEST_RECORDING', '0');
            $this->workAndConsumeAPing($options);

            static::assertSame([], glob($this->bufferDir . '/*/*.ndjson') ?: []);
            static::assertFalse($this->connection()->createSchemaManager()->tablesExist(['jmonitor_aggregates']));

            self::ensureKernelShutdown();
            self::setEnv('JMONITOR_TEST_RECORDING', '1');
            $this->workAndConsumeAPing($options);

            $this->flush();
            static::assertSame(1, self::rowKeyed($this->read(Family::Command), 'app:work')->count(Metric::COMMAND_DURATION));
            $ping = self::rowKeyed($this->read(Family::Message), Ping::class);
            static::assertSame(1, $ping->count(Metric::MESSAGE_SENT));
            static::assertSame(1, $ping->count(Metric::MESSAGE_DURATION));
        } finally {
            self::setEnv('JMONITOR_TEST_RECORDING', null);
        }
    }

    public function testWithoutMessengerEnabledNothingIsRegistered(): void
    {
        static::bootKernel($this->options());

        static::assertFalse(static::getContainer()->has(MessengerRecorder::class));
        static::assertFalse(static::getContainer()->has('messenger.receiver_locator'));
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, messenger?: bool, scheduler?: bool} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel(
            'test',
            true,
            $options['jmonitor'] ?? [],
            withMessenger: $options['messenger'] ?? false,
            withScheduler: $options['scheduler'] ?? false,
        );
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }

    /**
     * @return array{jmonitor: array<string, mixed>, messenger: bool, scheduler: bool}
     */
    private function options(bool $messenger = false, bool $scheduler = false): array
    {
        return [
            'jmonitor' => ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]],
            'messenger' => $messenger,
            'scheduler' => $scheduler,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    private function consume(array $input): int
    {
        return $this->runConsole(['command' => 'messenger:consume', '--time-limit' => '10', ...$input]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runConsole(array $input): int
    {
        $kernel = static::$kernel;
        \assert($kernel instanceof KernelInterface);
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return (new ApplicationTester($application))->run($input, ['interactive' => false]);
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, messenger?: bool, scheduler?: bool} $options
     */
    private function workAndConsumeAPing(array $options): void
    {
        $client = static::createClient($options);
        $client->request('GET', '/dispatch', ['count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, $this->runConsole(['command' => 'app:work']));
        static::assertSame(0, $this->consume(['receivers' => ['async'], '--limit' => '1']));
    }

    private static function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);

            return;
        }

        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }

    private function connection(): Connection
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function sendToTheBatchTransport(object ...$messages): void
    {
        $bus = static::getContainer()->get('messenger.default_bus');
        \assert($bus instanceof MessageBusInterface);
        foreach ($messages as $message) {
            $bus->dispatch($message, [new TransportNamesStamp(['batch'])]);
        }
    }

    private function assertOnlyThePingsAreCounted(int $pings): void
    {
        $messages = $this->read(Family::Message);
        $ping = self::rowKeyed($messages, Ping::class);
        static::assertSame($pings, $ping->count(Metric::MESSAGE_DURATION));
        static::assertSame((float) $pings, $ping->sum(Metric::MESSAGE_SQL_COUNT));
        foreach ($messages->rows as $row) {
            if ($row->key === BatchPing::class) {
                static::assertSame(0, $row->count(Metric::MESSAGE_DURATION));
            }
        }
    }

    private function flush(): void
    {
        $flusher = static::getContainer()->get(Flusher::class);
        \assert($flusher instanceof Flusher);

        self::advanceUntil(function () use ($flusher): bool {
            static::assertTrue($flusher->flush());
            static::assertNull($flusher->lastFailure());

            return (glob($this->bufferDir . '/*/*.ndjson') ?: []) === [];
        }, 'The buffer was not drained within 10 s.');
    }

    private function read(Family $family): Report
    {
        $reader = static::getContainer()->get(ReaderInterface::class);
        \assert($reader instanceof ReaderInterface);

        return $reader->read(new ReportQuery(Period::OneHour, time(), $family, $family->weightMetric()));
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
}
