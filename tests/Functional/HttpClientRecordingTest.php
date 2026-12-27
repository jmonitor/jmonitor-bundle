<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

final class HttpClientRecordingTest extends WebTestCase
{
    use PollsThePage;

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-http-client-recording-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testOutgoingCallsAreListedPerHostAndOnTheirRoute(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/call');
            static::assertResponseIsSuccessful();
        }
        $crawler = self::requestUntil($client, '/jmonitor/http', '.jm-sheet[data-jm-host="api.example.com:8443"][data-jm-calls="2"]');

        static::assertResponseIsSuccessful();
        static::assertSame('HTTP', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());
        $rows = self::hostRows($crawler);
        static::assertSame(['api.example.com:8443'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-host')));
        static::assertSame(['2'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-calls')));
        static::assertStringNotContainsString('secret', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/jmonitor/requests');
        $headers = $crawler->filter('#jm-routes-wrap thead th')->each(
            static fn(Crawler $th): string => trim(($th->filter('.jm-visually-hidden')->count() > 0 ? $th->filter('.jm-visually-hidden') : $th)->text()),
        );
        $column = array_search('Where the average goes', $headers, true);
        static::assertIsInt($column, 'The Requests screen does not split the average of a route.');
        $cell = $crawler->filter('tr[data-jm-route="GET app_call"]')->filter('th, td')->eq($column);
        static::assertMatchesRegularExpression('/^HTTP \S+ ms$/', trim($cell->filter('.jm-split__text')->text()));
        static::assertMatchesRegularExpression('/, HTTP out \S+ ms$/', trim($cell->filter('.jm-visually-hidden')->text()));
    }

    public function testACallRetriedByTheApplicationCountsOnce(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/call-flaky');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/jmonitor/http', '.jm-sheet[data-jm-host="flaky.example.com"][data-jm-calls="1"]');

        $row = self::hostRows($crawler);
        static::assertSame(['flaky.example.com'], $row->each(static fn(Crawler $row): ?string => $row->attr('data-jm-host')));
        static::assertSame(['1'], $row->each(static fn(Crawler $row): ?string => $row->attr('data-jm-calls')));
        static::assertCount(0, $row->filter('.jm-tag'));
        static::assertCount(1, $row->filter('.jm-card__dot--ok'));
    }

    public function testACallWithoutAnswerIsCriticalOnHttp(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/call');
        static::assertResponseIsSuccessful();
        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/call-down');
            static::assertResponseIsSuccessful();
            static::assertSame('No answer', $client->getResponse()->getContent());
        }
        self::requestUntil($client, '/jmonitor/http', '.jm-sheet[data-jm-host="api.example.com:8443"][data-jm-calls="1"]');
        $crawler = self::requestUntil($client, '/jmonitor/http', '.jm-sheet[data-jm-host="down.example.com"][data-jm-calls="2"]');

        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['HTTP'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--bad'));
        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Calls', 'Time in calls', 'Error responses', 'No answer'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame(['3', '0', '2'], [$figures->eq(0)->attr('data-jm-value'), $figures->eq(2)->attr('data-jm-value'), $figures->eq(3)->attr('data-jm-value')]);
        static::assertSame(['jm-dlist__value jm-mtotals__value--bad', '2 Critical'], [$figures->eq(3)->filter('dd')->attr('class'), $figures->eq(3)->filter('dd')->text()]);
        $checks = $modal->filter('.jm-mchecks [data-jm-check]');
        static::assertSame([['http.failures', 'bad', 'Critical 2 calls without an answer http.failures']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), (string) $check->attr('data-jm-severity'), $check->text()]));
        static::assertSame('1 critical', $modal->filter('.jm-mchecks__count')->text());
        static::assertSame(['jm-modal-check-http.failures', '/jmonitor/http?period=1h&sort=problems&dir=desc#jm-hosts-wrap'], [$checks->filter('a')->attr('id'), $checks->filter('a')->attr('href')]);

        $hosts = self::hostRows($crawler)->each(static fn(Crawler $row): ?string => $row->attr('data-jm-host'));
        sort($hosts);
        static::assertSame(['api.example.com:8443', 'down.example.com'], $hosts);
        static::assertSame(['2 no answer'], $crawler->filter('.jm-sheet[data-jm-host="down.example.com"] .jm-tag--bad')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertCount(0, $crawler->filter('.jm-sheet[data-jm-host="api.example.com:8443"] .jm-tag'));
        static::assertSame(['Critical', 'Healthy'], [$crawler->filter('.jm-sheet[data-jm-host="down.example.com"] .jm-sheet__head .jm-visually-hidden')->text(), $crawler->filter('.jm-sheet[data-jm-host="api.example.com:8443"] .jm-sheet__head .jm-visually-hidden')->text()]);
        static::assertCount(1, $crawler->filter('.jm-sheet[data-jm-host="down.example.com"] .jm-sheet__cell--bad'));
        static::assertCount(0, $crawler->filter('.jm-sheet[data-jm-host="api.example.com:8443"] .jm-sheet__cell--bad, .jm-sheet[data-jm-host="api.example.com:8443"] .jm-sheet__cell--warn'));
        $sorted = $client->request('GET', (string) $checks->filter('a')->attr('href'));

        static::assertSame(['down.example.com', 'api.example.com:8443'], self::hostRows($sorted)->each(static fn(Crawler $row): ?string => $row->attr('data-jm-host')));
    }

    public function testAHostileHostIsShownEscaped(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        (new DbalStorage($connection, 604800))->store(
            [new Aggregate(Period::OneHour, Period::OneHour->bucketFor($now), Metric::HTTP_DURATION, '<script>alert(1)</script>', 1, 20.0, 20.0)],
            $now,
        );

        $crawler = $client->request('GET', '/jmonitor/http');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertSame('<script>alert(1)</script>', $crawler->filter('.jm-sheet[data-jm-host] .jm-sheet__name')->text());
        static::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        static::assertStringNotContainsString('<script>alert(1)', $html);
    }

    /**
     * @param array{jmonitor?: array<string, mixed>} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel('test', true, $options['jmonitor'] ?? []);
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }

    /**
     * @return array{recording: array<string, mixed>}
     */
    private function recording(): array
    {
        return ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]];
    }

    private static function hostRows(Crawler $crawler): Crawler
    {
        return $crawler->filter('#jm-hosts-wrap .jm-sheet');
    }
}
