<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Recording\Entry;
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
        $crawler = self::requestUntil($client, '/jmonitor/exceptions', '.jm-lanes__lane--key[data-jm-exception="RuntimeException"][data-jm-count="3"]');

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
        $crawler = self::requestUntil($client, '/jmonitor/exceptions', '.jm-lanes__lane--key[data-jm-exception="RuntimeException"][data-jm-count="1"]');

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
        $crawler = self::requestUntil($client, '/jmonitor/exceptions', '.jm-lanes__lane--nested[data-jm-exception="RuntimeException"][data-jm-place="request GET app_boom"][data-jm-count="2"]');

        $modal = $crawler->filter('#jm-modal[open]');

        static::assertSame(['jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertCount(1, $modal->filter('.jm-modal__frame--wide'));
        static::assertSame(['Exceptions'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--ok'));
        static::assertCount(0, $modal->filter('h1, .jm-tile, .jm-mchecks, .jm-mtotals, [data-jm-check], .jm-panel__footnote, table'));

        $figures = $modal->filter('#jm-detail-exceptions-totals [data-jm-figure]');
        static::assertSame(['Exceptions', 'Classes', 'Last one'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')), 'nothing was stored before the hour: what it counted is not known');
        static::assertSame(['2', '1'], \array_slice($figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')), 0, 2));
        static::assertSame('Errors your code did not recover from. The trace is in your logs.', $figures->eq(0)->attr('title'));
        static::assertCount(0, $modal->filter('#jm-detail-exceptions-totals .jm-tag'));
        static::assertSame(
            ['Requests' => '2', 'Messages' => '0', 'Commands' => '0', 'Scheduled tasks' => '0'],
            array_combine(
                $modal->filter('#jm-detail-exceptions-origin [data-jm-figure][data-jm-value]')->each(static fn(Crawler $part): string => (string) $part->attr('data-jm-figure')),
                $modal->filter('#jm-detail-exceptions-origin [data-jm-figure][data-jm-value]')->each(static fn(Crawler $part): string => (string) $part->attr('data-jm-value')),
            ),
        );

        $lanes = $modal->filter('#jm-exceptions-wrap');
        static::assertSame('Exceptions by class', $lanes->filter('.jm-card__head > h3')->text());
        static::assertSame(['Per minute', '1', '2', '3', '4+'], $lanes->filter('.jm-lanes__scale > li')->each(static fn(Crawler $step): string => $step->text()));
        static::assertSame(
            ['jm-exceptions-sort-class', 'jm-exceptions-sort-count', 'jm-exceptions-sort-last'],
            $lanes->filter('[role="columnheader"] a.jm-sort')->each(static fn(Crawler $link): string => (string) $link->attr('id')),
        );
        static::assertSame('/jmonitor/exceptions?period=1h&sort=class&dir=asc', $lanes->filter('#jm-exceptions-sort-class')->attr('href'));
        static::assertSame('/jmonitor/_fragment/exceptions?period=1h&sort=class&dir=asc', $lanes->filter('#jm-exceptions-sort-class')->attr('data-jm-modal'));
        static::assertSame('descending', $lanes->filter('[role="columnheader"].is-sorted')->attr('aria-sort'));
        $rows = $lanes->filter('[role="row"][data-jm-count]');
        static::assertSame(['jm-lanes__lane jm-lanes__lane--total', 'jm-lanes__lane jm-lanes__lane--key', 'jm-lanes__lane jm-lanes__lane--nested'], $rows->each(static fn(Crawler $row): ?string => $row->attr('class')));
        static::assertSame([null, 'RuntimeException', 'RuntimeException'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-exception')));
        static::assertSame(['2', '2', '2'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-count')));
        static::assertSame('All exceptions', $rows->eq(0)->filter('[role="rowheader"]')->text());
        static::assertCount(1, $rows->eq(0)->filter('svg.jm-lanes__bars rect'), 'both were thrown in the same minute');
        static::assertSame([1, 1], [$rows->eq(1)->filter('rect.jm-lanes__cell--2')->count(), $rows->eq(2)->filter('rect.jm-lanes__cell--2')->count()]);
        static::assertSame(['At most 2 per minute', 'At most 2 per minute', 'At most 2 per minute'], $rows->each(static fn(Crawler $row): string => $row->filter('.jm-lanes__strip .jm-visually-hidden')->text()));
        static::assertCount(0, $lanes->filter('.jm-tag'), 'what came before the hour is not known: no class is told new');
        static::assertSame(['GET', 'app_boom'], [trim(self::placeRows($crawler)->filter('.jm-method')->text()), self::placeRows($crawler)->filter('.jm-route')->text()]);
        $cards = $client->request('GET', '/jmonitor/_fragment?cards=1');
        static::assertCount(1, $cards->filter('.jm-digest--requests[data-jm-verdict="bad"]'), 'the server errors tone the card of Requests, not the one of Exceptions');
        static::assertCount(1, $cards->filter('.jm-digest--exceptions[data-jm-verdict="ok"]'));
    }

    public function testAClassFirstSeenInThePeriodIsToldNewBesideWhatTheHourBeforeCounted(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        $thrown = static fn(int $at, string $class): Entry => new Entry(Entry::TYPE_REQUEST, 'GET app_boom', (float) $at, 10.0, ['status' => 500], [new Entry(Entry::TYPE_EXCEPTION, $class, (float) $at, 0.0, ['n' => 1])]);
        (new DbalStorage($connection, 604800))->store((new Aggregator(1000))->aggregate([
            new Entry(Entry::TYPE_REQUEST, 'GET app_home', (float) ($now - 10800), 10.0, ['status' => 200]),
            $thrown($now - 4200, \RuntimeException::class),
            $thrown($now - 4200, \RuntimeException::class),
            $thrown($now - 4200, \RuntimeException::class),
            $thrown($now - 30, \RuntimeException::class),
            $thrown($now - 30, \LogicException::class),
        ]), $now);

        $crawler = $client->request('GET', '/jmonitor/exceptions?sort=class&dir=asc');

        static::assertResponseIsSuccessful();
        $totals = $crawler->filter('#jm-detail-exceptions-totals');
        static::assertSame(
            ['Exceptions 2', 'Hour before 3', 'Classes 2'],
            \array_slice($totals->filter('[data-jm-figure]')->each(static fn(Crawler $figure): string => $figure->attr('data-jm-figure') . ' ' . $figure->attr('data-jm-value')), 0, 3),
        );
        static::assertSame(['↓ 33 %', 'jm-tag jm-tag--ok'], [$totals->filter('.jm-tag')->text(), $totals->filter('.jm-tag')->attr('class')]);
        static::assertSame('33 % fewer than the hour before.', $totals->filter('[data-jm-figure="Exceptions"]')->attr('title'));

        $classes = self::exceptionRows($crawler);
        static::assertSame(['LogicException', 'RuntimeException'], $classes->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-exception')));
        static::assertSame(['1', '1'], $classes->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-count')));
        $new = $classes->eq(0)->filter('.jm-tag');
        static::assertSame(['New', 'jm-tag jm-tag--info', 'Not seen in the days kept before.'], [$new->text(), $new->attr('class'), $new->attr('title')]);
        static::assertCount(0, $classes->eq(1)->filter('.jm-tag'));
        static::assertCount(0, self::placeRows($crawler)->filter('.jm-tag'));
        static::assertSame('ascending', $crawler->filter('#jm-exceptions-wrap [role="columnheader"].is-sorted')->attr('aria-sort'));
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
        static::assertCount(0, $modal->filter('table, .jm-panel, .jm-lanes, .jm-dcard, .jm-state, svg.jm-sparkline'));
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
        static::assertSame('<script>alert(1)</script>', $crawler->filter('.jm-lanes__lane--key[data-jm-exception] code')->text());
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
        return $crawler->filter('#jm-exceptions-wrap .jm-lanes__lane--key');
    }

    private static function placeRows(Crawler $crawler): Crawler
    {
        return $crawler->filter('#jm-exceptions-wrap .jm-lanes__lane--nested');
    }
}
