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
        $crawler = self::requestUntil($client, '/jmonitor/cache', 'tr[data-jm-pool="cache.app"][data-jm-reads="3"]');

        static::assertResponseIsSuccessful();
        static::assertSame('Cache', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());
        $rows = $crawler->filter('#jm-modal tbody tr');
        static::assertSame(['cache.app', 'app.derived', 'app.plain', 'app.tagged'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-pool')));
        static::assertSame(['3', '0', '0', '0'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-reads')));
        static::assertSame(
            ['3', '67 %', '1', ''],
            $rows->first()->filter('td')->each(static fn(Crawler $cell): string => trim($cell->text())),
        );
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
        $crawler = self::requestUntil($client, '/jmonitor/cache', 'tr[data-jm-pool="cache.app"][data-jm-reads="23"]');
        $modal = $crawler->filter('#jm-modal[open]');

        static::assertSame(['Cache'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Reads 23', 'Hit rate 8.7 %', 'Pools under 50 % 1 Warning'], $modal->filter('.jm-mtotals [data-jm-figure]')->each(static fn(Crawler $figure): string => $figure->text()));
        static::assertSame('9', $modal->filter('.jm-mtotals__bar .jm-mtotals__fill')->attr('width'));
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

        $row = $modal->filter('tr[data-jm-pool="cache.app"]');
        static::assertSame(['low hit rate'], $row->filter('.jm-tag--warn')->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame('8.7 %', $row->filter('td.jm-warn .jm-bar__value')->text());

        $sorted = $client->request('GET', (string) $checks->filter('a')->attr('href'));

        static::assertResponseIsSuccessful();
        static::assertSame('descending', $sorted->filter('#jm-pools-wrap th.jm-col-problems')->attr('aria-sort'));
        static::assertCount(1, $sorted->filter('#jm-pools-wrap'));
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
        static::assertSame('<script>alert(1)</script>', $crawler->filter('tr[data-jm-pool] th')->text());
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
