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
        static::assertSame('Exceptions', $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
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

        static::assertSame(
            ['jm-heading', 'jm-tiles', 'jm-panel'],
            $crawler->filter('.jm-screen')->children()->reduce(static fn(Crawler $block): bool => $block->nodeName() !== 'template')->each(static fn(Crawler $block): string => explode(' ', (string) $block->attr('class'))[0]),
        );
        static::assertSame(['Exceptions'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-tiles h1, .jm-lead, .jm-checks, .jm-cards, .jm-guide, [data-jm-check], .jm-panel__header, .jm-panel__footnote'));

        $tiles = $crawler->filter('.jm-screen > section.jm-tiles > .jm-tile');
        static::assertSame('jm-tiles', $crawler->filter('.jm-screen > section.jm-tiles')->attr('class'));
        static::assertSame(['Exceptions', 'Classes', 'Last one'], $tiles->filter('.jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['2', '1'], \array_slice($tiles->filter('.jm-tile__value')->each(static fn(Crawler $value): string => $value->text()), 0, 2));
        static::assertSame(['jm-tile jm-tile--series', 'jm-tile', 'jm-tile'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
        static::assertSame(['div', 'div', 'div'], $tiles->each(static fn(Crawler $tile): string => $tile->nodeName()));
        static::assertCount(0, $tiles->filter('.jm-tag'));
        static::assertSame('Errors your code did not recover from. The trace is in your logs.', $tiles->eq(0)->attr('title'));

        $table = $crawler->filter('#jm-exceptions-wrap');
        static::assertSame('Exceptions by class', $table->attr('aria-label'));
        static::assertSame([null, 'jm-row--nested'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('class')));
        static::assertSame(['RuntimeException', 'RuntimeException'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('data-jm-exception')));
        static::assertSame(['2', '2'], $table->filter('tbody tr')->each(static fn(Crawler $row): ?string => $row->attr('data-jm-count')));
        static::assertSame(['GET', 'app_boom'], [trim(self::placeRows($crawler)->filter('.jm-method')->text()), self::placeRows($crawler)->filter('.jm-route')->text()]);

        $tabs = $crawler->filter('.jm-header .jm-subnav__item');
        static::assertSame('1 critical in the last hour', $tabs->eq(0)->filter('.jm-nav__badge')->attr('title'));
        static::assertCount(0, $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"] .jm-nav__badge'));
    }

    public function testWithoutExceptionTheScreenShowsItsTilesAtZeroAlone(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/exceptions');

        static::assertResponseIsSuccessful();
        static::assertSame('ready', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertSame(['Exceptions'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-tiles jm-tiles--compact', $crawler->filter('.jm-screen > section.jm-tiles')->attr('class'));
        $tiles = $crawler->filter('.jm-screen > section.jm-tiles > .jm-tile');
        static::assertSame(['Exceptions 0', 'Classes 0', 'Last one —'], $tiles->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertSame(['jm-tile jm-tile--zero', 'jm-tile jm-tile--zero', 'jm-tile jm-tile--zero'], $tiles->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));
        static::assertCount(0, $crawler->filter('table, .jm-panel, .jm-state, .jm-heading__text, svg.jm-sparkline'));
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
