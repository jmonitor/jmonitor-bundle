<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeProcessRunner;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

final class MessagesQueuesTest extends WebTestCase
{
    use PollsThePage;

    private const COUNTING = ['end_of_life' => false, 'symfony' => ['flex' => false, 'messenger' => true]];
    private const LISTED = '{"transports":["async","batch"]}';
    private const OUTPUT = self::LISTED . "\n" . '{"name":"async","count":12}' . "\n" . '{"name":"batch","count":null}' . "\n";
    private const RUNNER = 'jmonitor.tests.queues_runner';
    private const QUEUES = 'section#jm-messages .jm-tally';
    private const COUNTED = [['async', '12'], ['batch', '']];

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-messages-queues-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testThePageSaysReadingAndStartsNoProcess(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/background');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.jm-screen[data-jm-reading]'));
        self::assertCount(1, $crawler->filter('.jm-screen > section#jm-messages > .jm-tiles > .jm-tally[data-jm-reading]'));
        self::assertCount(2, $crawler->filter('[data-jm-reading]'));
        self::assertSame(['Queues', 'Counting…'], [$crawler->filter(self::QUEUES . ' .jm-tile__label')->text(), $crawler->filter(self::QUEUES . ' .jm-tally__status')->text()]);
        self::assertSame('The messages waiting in each transport are being counted.', $crawler->filter(self::QUEUES)->attr('title'));
        self::assertCount(0, $crawler->filter(self::QUEUES . ' .jm-tag, ' . self::QUEUES . ' [data-jm-figure], .jm-state, [data-jm-notice], .jm-facts'));
        $rest = (string) $crawler->filter('a[data-jm-rest]')->attr('href');
        self::assertStringStartsWith('/jmonitor/background?', $rest);
        self::assertStringContainsString('period=1h', $rest);
        self::assertStringContainsString('rest=1', $rest);
        self::assertSame([], self::runner($client)->calls);
    }

    public function testTheRestKeepsThePeriodAndTheSort(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/background', ['period' => '6h', 'sort' => 'commands.runs', 'dir' => 'asc']);

        self::assertResponseIsSuccessful();
        $rest = parse_url((string) $crawler->filter('a[data-jm-rest]')->attr('href'));
        self::assertSame('/jmonitor/background', $rest['path'] ?? null);
        parse_str($rest['query'] ?? '', $query);
        self::assertSame(['period' => '6h', 'sort' => 'commands.runs', 'dir' => 'asc', 'rest' => '1'], $query);
        self::assertSame([], self::runner($client)->calls);
    }

    public function testTheFragmentCountsAndThePageThenShowsTheQueues(): void
    {
        $client = $this->client();
        $client->disableReboot();

        $client->request('GET', '/jmonitor/background');
        $fragment = $client->request('GET', '/jmonitor/_fragment/background?period=1h');
        self::assertResponseIsSuccessful();
        $page = $client->request('GET', '/jmonitor/background');

        foreach ([$fragment, $page] as $crawler) {
            self::assertSame(self::COUNTED, self::figures($crawler));
            self::assertSame(['async 12', 'batch — this transport cannot count'], $crawler->filter(self::QUEUES . ' [data-jm-figure]')->each(static fn(Crawler $figure): string => $figure->text()));
            self::assertSame([null, 'this transport cannot count'], $crawler->filter(self::QUEUES . ' [data-jm-figure]')->each(static fn(Crawler $figure): ?string => $figure->attr('title')));
            self::assertMatchesRegularExpression('/^Messages waiting in each transport, counted [^.]+\.$/', (string) $crawler->filter(self::QUEUES)->attr('title'));
            self::assertSame(['jm-tag', 'now'], [$crawler->filter(self::QUEUES . ' .jm-tag')->attr('class'), $crawler->filter(self::QUEUES . ' .jm-tag')->text()]);
            self::assertSame('jm-tile jm-tally', $crawler->filter(self::QUEUES)->attr('class'));
            self::assertCount(0, $crawler->filter('.jm-facts, [data-jm-notice], .jm-tally__status'));
        }
        self::assertCount(0, $page->filter('[data-jm-reading]'));
        self::assertCount(0, $page->filter('a[data-jm-rest]'));
        self::assertCount(1, self::runner($client)->calls);
    }

    public function testTheQueuesComeBeforeTheRecordedMessages(): void
    {
        $client = $this->client();

        $client->request('GET', '/dispatch', ['count' => '1']);
        self::assertResponseIsSuccessful();
        self::countTheQueues($client);
        $crawler = self::requestUntil($client, '/jmonitor/background', 'section#jm-messages tr[data-jm-message][data-jm-sent="1"]');

        $blocks = $crawler->filter('section#jm-messages > .jm-section__header ~ *')->each(static fn(Crawler $block): string => (string) $block->attr('class'));
        self::assertSame(['jm-tiles jm-tiles--compact', 'jm-panel'], $blocks);
        self::assertSame('Queues', $crawler->filter('section#jm-messages > .jm-tiles > .jm-tally .jm-tile__label')->text());
        self::assertSame(self::COUNTED, self::figures($crawler));
        self::assertCount(1, $crawler->filter('section#jm-messages tr[data-jm-message]'));
        self::assertSame('1 message sent in the last hour.', $crawler->filter('h1.jm-lead__title')->text());
        self::assertContains('Queues.', $crawler->filter('.jm-guide li strong')->each(static fn(Crawler $term): string => $term->text()));
    }

    public function testTheQueuesBlockIsTheSameWithOrWithoutRecordedMessages(): void
    {
        $client = $this->client();

        self::countTheQueues($client);
        $before = $client->request('GET', '/jmonitor/background')->filter('section#jm-messages > .jm-tiles .jm-tally__figures')->outerHtml();
        $client->request('GET', '/dispatch', ['count' => '1']);
        self::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/jmonitor/background', 'section#jm-messages tr[data-jm-message][data-jm-sent="1"]');

        self::assertSame('jm-tiles jm-tiles--compact', $crawler->filter('section#jm-messages > .jm-section__header + *')->attr('class'));
        self::assertStringContainsString('data-jm-figure="async" data-jm-value="12"', $before);
        self::assertSame($before, $crawler->filter('section#jm-messages > .jm-tiles .jm-tally__figures')->outerHtml());
    }

    public function testMessagesWithoutStorageStillShowsTheQueues(): void
    {
        $client = $this->client(['doctrine' => false]);

        self::countTheQueues($client);
        $crawler = $client->request('GET', '/jmonitor/background');

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['No storage configured'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        self::assertCount(1, $crawler->filter('.jm-screen > .jm-state'));
        self::assertSame(self::COUNTED, self::figures($crawler));
        self::assertSame(['jm-section__header', 'jm-tiles jm-tiles--compact'], $crawler->filter('section#jm-messages')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        self::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        self::assertSame('Application', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());

        $home = $client->request('GET', '/jmonitor/');
        self::assertResponseIsSuccessful();
        self::assertSame('JMonitor — Overview', $home->filter('title')->text());
    }

    public function testWithoutStorageTheApplicationEntryOpensRequestsAndItsBackgroundCardLeadsToTheQueues(): void
    {
        $client = $this->client(['doctrine' => false]);

        $home = $client->request('GET', '/jmonitor/');
        self::assertResponseIsSuccessful();
        $entry = $home->filter('.jm-nav__item')->reduce(static fn(Crawler $item): bool => $item->text() === 'Application');
        self::assertSame('/jmonitor/requests?period=1h', $entry->attr('href'));

        $requests = $client->request('GET', '/jmonitor/requests?period=1h');
        self::assertResponseIsSuccessful();
        self::assertSame('Application', $requests->filter('.jm-nav__item[aria-current="page"]')->text());
        self::assertSame('Requests', $requests->filter('.jm-subnav__item[aria-current="page"]')->text());
        self::assertSame(['No storage configured'], $requests->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        self::assertCount(0, $requests->filter('.jm-nav__badge'));
        $background = $requests->filter('nav.jm-subnav[aria-label="Application"] .jm-subnav__item')->last();
        self::assertSame('Background', $background->text());
        self::assertSame('/jmonitor/background?period=1h', $background->attr('href'));

        $crawler = self::countTheQueues($client);
        self::assertSame(self::COUNTED, self::figures($crawler));
        self::assertSame('Background', $client->request('GET', '/jmonitor/background?period=1h')->filter('.jm-subnav__item[aria-current="page"]')->text());
    }

    public function testMessagesWithRecordingOffStillShowsTheQueues(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['enabled' => false]]]);

        self::countTheQueues($client);
        $crawler = $client->request('GET', '/jmonitor/background');

        self::assertResponseIsSuccessful();
        self::assertSame(['Recording is off'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        self::assertSame(self::COUNTED, self::figures($crawler));
        self::assertCount(0, $crawler->filter('.jm-section__empty'));
    }

    public function testWithoutMessageRecordingOnlyTheQueuesShow(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['messenger' => false]]]);

        self::countTheQueues($client);
        $crawler = $client->request('GET', '/jmonitor/background');

        self::assertResponseIsSuccessful();
        self::assertSame('Messages are not recorded.', $crawler->filter('section#jm-messages .jm-section__empty strong')->text());
        self::assertSame(
            'Messages are not recorded. Recording the messages is off (jmonitor.recording.messenger). The queues are still counted.',
            $crawler->filter('section#jm-messages .jm-section__empty')->text(),
        );
        self::assertSame(self::COUNTED, self::figures($crawler));
        self::assertCount(0, $crawler->filter('section#jm-messages .jm-cards'));
        self::assertCount(0, $crawler->filter('.jm-state'));
        self::assertSame('Application', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());
    }

    public function testWithNeitherRecordingNorCountingThereIsNoMessagesScreen(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['messenger' => false], 'stack' => ['symfony' => ['messenger' => false]]]]);

        $client->request('GET', '/jmonitor/messages');
        self::assertResponseStatusCodeSame(404);

        $crawler = $client->request('GET', '/jmonitor/background');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('section#jm-messages'));
        self::assertSame(['jm-commands'], $crawler->filter('.jm-screen > section')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
    }

    public function testTheStackOffRemovesTheQueues(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => ['enabled' => false]]]);

        $client->request('GET', '/jmonitor/_fragment/background');
        self::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/jmonitor/background');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.jm-tally, .jm-facts'));
        self::assertCount(0, $crawler->filter('[data-jm-reading]'));
        self::assertSame('No message was sent or handled in the last hour.', $crawler->filter('section#jm-messages .jm-section__empty strong')->text());
        self::assertFalse($client->getContainer()->has(self::RUNNER));
    }

    public function testATransportThatDidNotAnswerInTimeIsUncountable(): void
    {
        $client = $this->client();
        $client->disableReboot();
        self::runner($client)->answer(null, self::LISTED . "\n", null, '', true);

        $crawler = self::countTheQueues($client);

        self::assertResponseIsSuccessful();
        self::assertSame([['async', ''], ['batch', '']], self::figures($crawler));
        foreach ([
            'on hover' => $crawler->filter(self::QUEUES . ' [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('title')),
            'to a screen reader' => $crawler->filter(self::QUEUES . ' [data-jm-figure] .jm-visually-hidden')->each(static fn(Crawler $reason): string => $reason->text()),
        ] as $how => $reasons) {
            self::assertSame(['did not answer in time', 'not counted: an earlier transport did not answer in time'], $reasons, $how);
        }
        self::assertSame(['—', '—'], $crawler->filter(self::QUEUES . ' [data-jm-figure] [aria-hidden="true"]')->each(static fn(Crawler $dash): string => $dash->text()));
        self::assertSame(['jm-tally__figure jm-tally__figure--zero', 'jm-tally__figure jm-tally__figure--zero'], $crawler->filter(self::QUEUES . ' [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        self::assertSame('now', $crawler->filter(self::QUEUES . ' .jm-tag')->text());
    }

    public function testAnOutputThatIsNotTheExpectedOneNeverBreaksTheScreen(): void
    {
        $client = $this->client();
        $client->disableReboot();
        self::runner($client)->answer(null, 'PHP Fatal error:  Allowed memory size exhausted', 255, 'Fatal error: Allowed memory size exhausted');

        $crawler = self::countTheQueues($client);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $crawler->filter('.jm-facts, [data-jm-notice], [data-jm-figure]'));
        $tally = $crawler->filter(self::QUEUES);
        self::assertCount(1, $tally);
        self::assertSame('jm-tile jm-tally jm-tile--warn', $tally->attr('class'));
        self::assertSame(['jm-tag jm-tag--warn', 'Not counted'], [$tally->filter('.jm-tag')->attr('class'), $tally->filter('.jm-tag')->text()]);
        foreach (['on hover' => (string) $tally->attr('title'), 'to a screen reader' => $tally->filter('.jm-tally__status .jm-visually-hidden')->text()] as $how => $reason) {
            self::assertStringContainsString('exit code: 255', $reason, $how);
            self::assertStringContainsString('Next try in ', $reason, $how);
            self::assertStringEndsWith('. Turn the count off with jmonitor.stack.symfony.messenger: false.', $reason, $how);
        }
    }

    public function testATransportNameIsEscaped(): void
    {
        $output = json_encode(['transports' => ['<b>x']], \JSON_THROW_ON_ERROR) . "\n" . json_encode(['name' => '<b>x', 'count' => 3], \JSON_THROW_ON_ERROR) . "\n";
        $client = $this->client(['queuesOutput' => $output]);

        self::countTheQueues($client);
        $html = (string) $client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('&lt;b&gt;x', $html);
        self::assertStringNotContainsString('<b>x', $html);
        self::assertSame([['<b>x', '3']], self::figures(new Crawler($html)));
    }

    public function testTheQueuesAreTheSameWhateverThePeriod(): void
    {
        $client = $this->client();
        $client->disableReboot();
        self::countTheQueues($client);

        $seen = [];
        foreach (Period::cases() as $period) {
            $crawler = $client->request('GET', '/jmonitor/background', ['period' => $period->label()]);
            self::assertResponseIsSuccessful();
            $seen[$period->label()] = $crawler->filter(self::QUEUES . ' [data-jm-figure]')->each(static fn(Crawler $figure): string => $figure->text());
        }

        self::assertSame([['async 12', 'batch — this transport cannot count']], array_values(array_unique($seen, \SORT_REGULAR)));
        self::assertCount(1, self::runner($client)->calls);
    }

    public function testABackgroundRequestIsNotRecorded(): void
    {
        $client = $this->client();

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/jmonitor/background');
            self::assertResponseIsSuccessful();
        }
        $client->request('GET', '/jmonitor/_fragment/background');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/hello/world');

        $requests = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"]');
        self::assertCount(1, $requests->filter('tr[data-jm-route="GET app_hello"]'));
        $routes = $requests->filter('tr[data-jm-route]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-route'));
        self::assertSame([], preg_grep('/jmonitor/', $routes));
    }

    /**
     * @return list<array{string, string}> the name and the value of each transport, empty without a count
     */
    private static function figures(Crawler $crawler): array
    {
        return $crawler->filter(self::QUEUES . ' [data-jm-figure]')->each(static fn(Crawler $figure): array => [
            (string) $figure->attr('data-jm-figure'),
            (string) $figure->attr('data-jm-value'),
        ]);
    }

    private static function countTheQueues(KernelBrowser $client): Crawler
    {
        $client->request('GET', '/jmonitor/background');
        self::assertResponseIsSuccessful();
        $fragment = $client->request('GET', '/jmonitor/_fragment/background');
        self::assertResponseIsSuccessful();

        return $fragment;
    }

    private static function runner(KernelBrowser $client): FakeProcessRunner
    {
        $runner = $client->getContainer()->get(self::RUNNER);
        self::assertInstanceOf(FakeProcessRunner::class, $runner);

        return $runner;
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, doctrine?: bool, queuesOutput?: string} $options
     */
    private function client(array $options = []): KernelBrowser
    {
        $options['jmonitor'] = array_replace_recursive(
            ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir], 'stack' => self::COUNTING],
            $options['jmonitor'] ?? [],
        );
        $options['queuesOutput'] ??= self::OUTPUT;

        return static::createClient($options);
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, doctrine?: bool, queuesOutput?: string} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel(
            'test',
            true,
            $options['jmonitor'] ?? [],
            withDoctrine: $options['doctrine'] ?? true,
            withMessenger: true,
            queuesOutput: $options['queuesOutput'] ?? null,
        );
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }
}
