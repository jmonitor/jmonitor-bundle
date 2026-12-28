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

final class CacheRecordingTest extends WebTestCase
{
    use PollsThePage;

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-cache-recording-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheReadsAndWritesOfTheApplicationPoolAreListed(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/cached');
            static::assertResponseIsSuccessful();
            static::assertSame('Computed once', $client->getResponse()->getContent());
        }
        $crawler = self::requestUntil($client, '/jmonitor/cache', '.jm-sheet[data-jm-pool="cache.app"][data-jm-reads="3"]');

        static::assertResponseIsSuccessful();
        static::assertSame('Cache', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());
        $sheets = $crawler->filter('#jm-modal .jm-sheet');
        static::assertSame(['cache.app'], $sheets->each(static fn(Crawler $sheet): ?string => $sheet->attr('data-jm-pool')));
        static::assertSame(
            [['Hit rate', '67 %'], ['Reads', '3'], ['Misses', '1'], ['Writes', '1'], ['Deletes', '0']],
            $sheets->filter('[data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]),
        );
        static::assertSame('Not read in the last hour', $crawler->filter('#jm-modal .jm-sheets__idle-label')->text());
        static::assertSame('Filesystem', $sheets->filter('.jm-sheet__head .jm-note')->text());
        static::assertSame(
            [['app.derived', 'Filesystem'], ['app.plain', 'Array'], ['app.tagged', 'Filesystem']],
            $crawler->filter('#jm-modal .jm-sheets__idle-name')->each(static fn(Crawler $name): array => [$name->filter('.jm-code')->text(), $name->filter('.jm-note')->text()]),
        );
        static::assertCount(0, $crawler->filter('#jm-modal table, #jm-modal .jm-modal__aside, #jm-modal .jm-sheets__sorts'));
    }

    public function testSeveralPoolsShowTheirTotalsBesideOneSheetEach(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        $bucket = Period::OneHour->bucketFor($now);
        $earlier = Period::SixHours->bucketFor($now - 2 * 3600 - 360);
        $aggregates = [
            new Aggregate(Period::SixHours, $earlier, Metric::CACHE_HIT, 'app.pool1', 1, 0.0, 0.0),
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor($now - 3600 - 720), Metric::CACHE_HIT, 'app.pool1', 459, 0.0, 0.0),
            new Aggregate(Period::SixHours, Period::SixHours->bucketFor($now - 3600 - 720), Metric::CACHE_MISS, 'app.pool1', 41, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 120, Metric::CACHE_MISS, 'app.pool8', 30, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 120, Metric::CACHE_HIT, 'app.pool8', 5, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 60, Metric::CACHE_WRITE, 'app.pool1', 7, 0.0, 0.0),
            new Aggregate(Period::OneHour, $bucket - 60, Metric::CACHE_DELETE, 'app.pool2', 2, 0.0, 0.0),
        ];
        foreach (range(1, 7) as $pool) {
            $aggregates[] = new Aggregate(Period::OneHour, $bucket - 60, Metric::CACHE_HIT, 'app.pool' . $pool, 100 - 10 * $pool, 0.0, 0.0);
            $aggregates[] = new Aggregate(Period::OneHour, $bucket - 180, Metric::CACHE_MISS, 'app.pool' . $pool, $pool, 0.0, 0.0);
        }
        (new DbalStorage($connection, 604800))->store($aggregates, $now);

        $modal = $client->request('GET', '/jmonitor/cache')->filter('#jm-modal[open]');

        static::assertResponseIsSuccessful();
        static::assertSame(['jm-modal__aside', 'jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertStringContainsString('jm-modal__frame--wide', (string) $modal->filter('[data-jm-modal-content]')->attr('class'));
        static::assertSame(['Checks', 'Totals', 'Pools', 'More pools'], $modal->filter('h3')->each(static fn(Crawler $title): string => $title->text()));
        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(
            [['Reads', '483'], ['Hit rate', '88 %'], ['Hour before', '91.8 %'], ['Writes', '7'], ['Deletes', '2'], ['Pools under 50 %', '1']],
            $figures->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]),
        );
        static::assertSame('The hit rate of the hour before.', $figures->eq(2)->attr('title'));
        static::assertSame(['app.pool1', 'app.pool2', 'app.pool3', 'app.pool4', 'app.pool5', 'app.pool6'], $modal->filter('.jm-sheet')->each(static fn(Crawler $sheet): string => (string) $sheet->attr('data-jm-pool')));
        static::assertSame(['app.pool7', 'app.pool8'], $modal->filter('#jm-more-pools-wrap tr[data-jm-pool]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-pool')));
        static::assertSame(['low hit rate'], $modal->filter('tr[data-jm-pool="app.pool8"] .jm-tag--warn')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['Reads', 'Hit rate', 'Writes', 'Problems'], $modal->filter('.jm-sheets__sort a span:first-child')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['jm-pools-sort-reads', 'jm-pools-sort-rate', 'jm-pools-sort-writes', 'jm-pools-sort-problems'], $modal->filter('.jm-sheets__sort a')->each(static fn(Crawler $link): string => (string) $link->attr('id')));
        static::assertSame(['Hits', 'Misses'], $modal->filter('.jm-sheets__state')->each(static fn(Crawler $key): string => $key->text()));
        $sheet = $modal->filter('.jm-sheet[data-jm-pool="app.pool1"]');
        static::assertSame(
            [['Hit rate', '99 %'], ['Reads', '91'], ['Misses', '1'], ['Writes', '7'], ['Deletes', '0']],
            $sheet->filter('[data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]),
        );
        static::assertCount(1, $sheet->filter('.jm-sheet__main .jm-ring.jm-ring--ok'));
        static::assertCount(1, $sheet->filter('.jm-plot--bars .jm-plot__bar--hits'));
        static::assertCount(1, $sheet->filter('.jm-plot--bars .jm-plot__bar--misses'));
        static::assertCount(1, $sheet->filter('.jm-curve[data-jm-curve-points]'));
        static::assertCount(0, $sheet->filter('.jm-sheet__strip, .jm-plot__line'));
        static::assertCount(0, $modal->filter('.jm-sheets__idle'), 'the pools beyond the rows may hold a pool that was not read');

        $sorted = $client->request('GET', (string) $modal->filter('.jm-mchecks [data-jm-check="cache.low_hit_rate"] a')->attr('href'))->filter('#jm-modal[open]');

        static::assertSame('app.pool8', $sorted->filter('.jm-sheet')->first()->attr('data-jm-pool'));
        static::assertCount(1, $sorted->filter('.jm-sheet[data-jm-pool="app.pool8"] .jm-ring--warn'));
        static::assertSame(['low hit rate'], $sorted->filter('.jm-sheet[data-jm-pool="app.pool8"] .jm-tag--warn')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['Problems', 'descending'], [$sorted->filter('.jm-sheets__sort.is-sorted .jm-sort span')->first()->text(), ltrim($sorted->filter('.jm-sheets__sort.is-sorted .jm-visually-hidden')->text(), ', ')]);
    }

    public function testALowHitRateRaisesItsCheckAndTagsItsPool(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/cached');
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/cache-misses', ['count' => '20']);
        static::assertResponseIsSuccessful();
        self::requestUntil($client, '/jmonitor/cache', '[data-jm-check="cache.low_hit_rate"]');
        $crawler = self::requestUntil($client, '/jmonitor/cache', '.jm-sheet[data-jm-pool="cache.app"][data-jm-reads="23"]');
        $modal = $crawler->filter('#jm-modal[open]');

        static::assertSame(['Cache'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $modal->filter('.jm-mtotals'), 'a pool alone tells its figures on its sheet');
        $checks = $modal->filter('.jm-mchecks [data-jm-check]');
        static::assertSame([['cache.low_hit_rate', 'warn', 'Warning 1 pool under 50 % cache.low_hit_rate']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), (string) $check->attr('data-jm-severity'), $check->text()]));
        static::assertSame('1 warning', $modal->filter('.jm-mchecks__count')->text());
        static::assertSame('/jmonitor/cache?period=1h&sort=problems&dir=desc#jm-pools-wrap', $checks->filter('a')->attr('href'));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--warn'));
        $card = $client->request('GET', '/jmonitor/_fragment?cards=1')->filter('.jm-digest--cache');
        static::assertSame('warn', $card->attr('data-jm-verdict'), 'the card tells the same');
        static::assertSame(['8.7 %', 'Low hit rate cache.app', '23 reads'], $card->filter('.jm-face__item')->eq(0)->children()->each(static fn(Crawler $part): string => $part->text()));
        static::assertCount(1, $card->filter('.jm-face__item')->eq(0)->filter('.jm-face__ring.jm-ring--warn'));
        static::assertCount(0, $card->filter('table'));

        $sheet = $modal->filter('.jm-sheet[data-jm-pool="cache.app"]');
        static::assertSame(['low hit rate'], $sheet->filter('.jm-tag--warn')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame('8.7 %', $sheet->filter('[data-jm-figure="Hit rate"]')->attr('data-jm-value'));
        static::assertCount(1, $sheet->filter('.jm-sheet__main .jm-ring--warn'));
        static::assertCount(1, $sheet->filter('.jm-sheet__dot.jm-card__dot--warn'));

        $sorted = $client->request('GET', (string) $checks->filter('a')->attr('href'));

        static::assertResponseIsSuccessful();
        static::assertCount(1, $sorted->filter('#jm-pools-wrap .jm-sheet'));
    }

    public function testAHostilePoolNameIsShownEscaped(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        (new DbalStorage($connection, 604800))->store(
            [new Aggregate(Period::OneHour, Period::OneHour->bucketFor($now), Metric::CACHE_HIT, '<script>alert(1)</script>', 1, 0.0, 0.0)],
            $now,
        );

        $crawler = $client->request('GET', '/jmonitor/cache');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertSame('<script>alert(1)</script>', $crawler->filter('.jm-sheet[data-jm-pool] .jm-sheet__name')->text());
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
}
