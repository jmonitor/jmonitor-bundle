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

final class ExceptionRecordingTest extends WebTestCase
{
    use PollsThePage;

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-exception-recording-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheExceptionsBehindServerErrorsAreListedWithWhereTheyWereThrown(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/handled');
        static::assertResponseStatusCodeSame(404);
        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/boom');
            static::assertResponseStatusCodeSame(500);
        }
        $crawler = self::requestUntil($client, '/jmonitor/exceptions', 'tr[data-jm-exception="RuntimeException"]:not(.jm-row--nested)[data-jm-count="3"]');

        static::assertResponseIsSuccessful();
        static::assertSame('Exceptions', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());
        static::assertCount(1, self::exceptionRows($crawler));
        static::assertSame('3', self::exceptionRows($crawler)->attr('data-jm-count'));
        static::assertStringNotContainsString('NotFoundHttpException', (string) $client->getResponse()->getContent());

        $where = self::placeRows($crawler);
        static::assertCount(1, $where);
        static::assertSame('RuntimeException', $where->attr('data-jm-exception'));
        static::assertSame('3', $where->attr('data-jm-count'));
        static::assertSame('GET', trim($where->filter('.jm-method')->text()));
        static::assertSame('app_boom', trim($where->filter('.jm-route')->text()));
    }

    public function testAnExceptionThrownInASubRequestCountsOnce(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/sub-boom');
        static::assertResponseStatusCodeSame(500);
        $crawler = self::requestUntil($client, '/jmonitor/exceptions', 'tr[data-jm-exception="RuntimeException"]');

        static::assertSame('1', self::exceptionRows($crawler)->attr('data-jm-count'));
        $where = self::placeRows($crawler);
        static::assertCount(1, $where);
        static::assertSame('1', $where->attr('data-jm-count'));
        static::assertSame('app_sub_boom', trim($where->filter('.jm-route')->text()));
    }

    public function testAnExceptionShowsUnderItsClassWithItsPlaceAndNoCheck(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/boom');
            static::assertResponseStatusCodeSame(500);
        }
        $crawler = self::requestUntil($client, '/jmonitor/exceptions', 'tr.jm-row--nested[data-jm-exception="RuntimeException"][data-jm-place="request GET app_boom"][data-jm-count="2"]');

        $modal = $crawler->filter('#jm-modal[open]');

        static::assertSame(['jm-modal__aside', 'jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Exceptions'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--ok'));
        static::assertCount(0, $modal->filter('h1, .jm-tile, .jm-mchecks, [data-jm-check], .jm-panel__footnote'));

        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Totals'], $modal->filter('.jm-mtotals h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Exceptions', 'Classes', 'Last one'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame(['2', '1'], \array_slice($figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')), 0, 2));
        static::assertCount(1, $modal->filter('.jm-mtotals svg.jm-sparkline'));
        static::assertSame('Errors your code did not recover from. The trace is in your logs.', $figures->eq(0)->attr('title'));

        $table = $modal->filter('#jm-exceptions-wrap');
        static::assertSame('Exceptions by class', $table->filter('.jm-card__head > h3')->text());
        static::assertSame([null, 'jm-row--nested'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('class')));
        static::assertSame(['RuntimeException', 'RuntimeException'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('data-jm-exception')));
        static::assertSame(['2', '2'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('data-jm-count')));
        static::assertSame(['GET', 'app_boom'], [trim(self::placeRows($crawler)->filter('.jm-method')->text()), self::placeRows($crawler)->filter('.jm-route')->text()]);
        $cards = $client->request('GET', '/jmonitor/_fragment?cards=1');
        static::assertCount(1, $cards->filter('.jm-digest--requests .jm-digest__head .jm-card__dot--bad'), 'the server errors tone the card of Requests, not the one of Exceptions');
        static::assertCount(1, $cards->filter('.jm-digest--exceptions .jm-digest__head .jm-card__dot--ok'));
    }

    public function testWithoutExceptionTheScreenShowsItsTilesAtZeroAlone(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/exceptions');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame('ready', $modal->filter('[data-jm-modal-content]')->attr('data-jm-state'));
        static::assertSame(['Exceptions'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-modal__aside'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Exceptions 0', 'Classes 0', 'Last one —'], $figures->each(static fn(Crawler $figure): string => $figure->text()));
        static::assertSame(array_fill(0, 3, 'jm-dlist__figure jm-dlist__figure--zero'), $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertCount(0, $modal->filter('table, .jm-panel, .jm-state, svg.jm-sparkline'));
        static::assertStringNotContainsString('No exceptions recorded', (string) $client->getResponse()->getContent());
    }

    public function testAHostileClassNameIsShownEscaped(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        (new DbalStorage($connection, 604800))->store(
            [new Aggregate(Period::OneHour, Period::OneHour->bucketFor($now), Metric::EXCEPTION_COUNT, '<script>alert(1)</script>', 1, 0.0, (float) $now)],
            $now,
        );

        $crawler = $client->request('GET', '/jmonitor/exceptions');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertSame('<script>alert(1)</script>', $crawler->filter('tr[data-jm-exception] code')->text());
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
     * @return array<string, mixed>
     */
    private function recording(): array
    {
        return ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]];
    }

    private static function exceptionRows(Crawler $crawler): Crawler
    {
        return $crawler->filter('#jm-exceptions-wrap tbody tr:not(.jm-row--nested)');
    }

    private static function placeRows(Crawler $crawler): Crawler
    {
        return $crawler->filter('#jm-exceptions-wrap tbody tr.jm-row--nested');
    }
}
