<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use Symfony\Component\HttpKernel\CacheClearer\Psr6CacheClearer;
use Doctrine\DBAL\Connection;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Message\Ping;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\PurgeTask;
use Composer\InstalledVersions;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

final class DashboardTest extends WebTestCase
{
    use PollsThePage;

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-dashboard-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testPageListsRecordedRoutes(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
        }
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"][data-jm-requests="3"]');
        $response = $client->getResponse();

        static::assertResponseIsSuccessful();
        static::assertSame('3', $crawler->filter('tr[data-jm-route="GET app_hello"]')->attr('data-jm-requests'));
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function testNonStandardMethodsShowAsOtherWithTheNeutralBadge(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('POST', '/hello/world', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'ZZZ']);
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="OTHER app_hello"]');

        $badge = $crawler->filter('tr[data-jm-route="OTHER app_hello"] .jm-method');
        static::assertCount(1, $badge);
        static::assertSame('OTHER', $badge->text());
        static::assertStringContainsString('jm-method--other', (string) $badge->attr('class'));
    }

    public function testDashboardRoutesAreNotRecorded(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        for ($i = 0; $i < 5; ++$i) {
            $client->request('GET', '/jmonitor/');
            static::assertResponseIsSuccessful();
        }
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"]');

        static::assertCount(1, $crawler->filter('tr[data-jm-route="GET app_hello"]'));
        static::assertCount(0, $crawler->filter('tr[data-jm-route^="GET jmonitor_"]'));
    }

    public function testTheDashboardRoutesCarryTheMark(): void
    {
        static::createClient(['jmonitor' => $this->recording()]);

        $routes = [];
        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            if (str_starts_with($name, 'jmonitor_')) {
                $routes[$name] = $route->getDefault('_jmonitor');
            }
        }

        static::assertSame([
            'jmonitor_dashboard' => true,
            'jmonitor_dashboard_fragment' => true,
            'jmonitor_screen_fragment' => true,
            'jmonitor_action' => true,
            'jmonitor_screen' => true,
        ], $routes);
    }

    public function testTheActionRouteOnlyAcceptsPost(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/jmonitor/_action/requests');

        static::assertResponseStatusCodeSame(405);
    }

    public function testAnActionOnAScreenWithoutOneIsNotFound(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('POST', '/jmonitor/_action/requests', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        static::assertResponseStatusCodeSame(404);
    }

    public function testFragmentReturnsOnlyTheContent(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        self::requestUntil($client, '/jmonitor/_fragment/requests', 'tr[data-jm-route="GET app_hello"]');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringNotContainsString('<html', $html);
        static::assertStringContainsString('<table', $html);
        static::assertStringContainsString('data-jm-route="GET app_hello"', $html);
        static::assertSame('noindex', $client->getResponse()->headers->get('X-Robots-Tag'));
    }

    public function testInvalidQueryParametersDoNotBreakThePage(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/jmonitor/?period=abc&sort=x&dir=%00');
        static::assertResponseIsSuccessful();

        $client->request('GET', '/jmonitor/_fragment?period[]=1h&sort[x]=y');
        static::assertResponseIsSuccessful();
    }

    public function testEmptyState(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('[data-jm-state="empty"]'));
        static::assertSame('JMonitor — Requests', $crawler->filter('title')->text());
    }

    public function testNoConnectionState(): void
    {
        $client = static::createClient(['doctrine' => false]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('[data-jm-state="no_connection"]'));
    }

    public function testNotFoundOutsideDebug(): void
    {
        $kernel = static::createKernel(['environment' => 'prod', 'debug' => false, 'jmonitor' => ['recording' => ['buffer_dir' => $this->bufferDir]]]);

        $response = $kernel->handle(Request::create('/jmonitor/'));
        $kernel->shutdown();

        static::assertSame(404, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{bool, bool, int}>
     */
    public static function enabledCombinations(): iterable
    {
        yield 'recording on, page off' => [true, false, 404];
        yield 'recording off, page off' => [false, false, 404];
        yield 'recording on, page on' => [true, true, 200];
        yield 'recording off, page on' => [false, true, 200];
    }

    #[DataProvider('enabledCombinations')]
    public function testDisabledPageIsNotFound(bool $recording, bool $dashboard, int $status): void
    {
        $client = static::createClient(['jmonitor' => [
            'recording' => ['enabled' => $recording, 'buffer_dir' => $this->bufferDir],
            'dashboard' => ['enabled' => $dashboard],
        ]]);

        $client->request('GET', '/jmonitor/');
        static::assertResponseStatusCodeSame($status);

        $client->request('GET', '/jmonitor/_fragment');
        static::assertResponseStatusCodeSame($status);
    }

    public function testWithoutTwigTheApplicationStillWorksAndThePageIsNotFound(): void
    {
        $client = static::createClient(['twig' => false, 'jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();

        $client->request('GET', '/jmonitor/');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/jmonitor/_fragment');
        static::assertResponseStatusCodeSame(404);
    }

    public function testPermission(): void
    {
        $client = static::createClient(['debug' => false, 'security' => true, 'jmonitor' => ['dashboard' => ['permission' => 'ROLE_ADMIN']]]);

        $client->request('GET', '/jmonitor/');
        static::assertResponseStatusCodeSame(401);

        $client->request('GET', '/jmonitor/', server: ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'test']);
        static::assertResponseStatusCodeSame(403);

        $client->request('GET', '/jmonitor/', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        static::assertResponseStatusCodeSame(200);
    }

    public function testAnEmptyPermissionVariableDoesNotOpenThePageInDebug(): void
    {
        $client = static::createClient(['debug' => true, 'security' => true, 'jmonitor' => ['dashboard' => ['permission' => '%env(default::JMONITOR_TEST_ABSENT)%']]]);

        $client->request('GET', '/jmonitor/');
        static::assertResponseStatusCodeSame(401);

        $client->request('GET', '/jmonitor/_fragment');
        static::assertResponseStatusCodeSame(401);

        $client->request('GET', '/jmonitor/', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        static::assertResponseStatusCodeSame(403);
    }

    public function testStorageFailureIsShown(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        $client->disableReboot();
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $connection->beginTransaction();

        $crawler = self::requestUntil($client, '/jmonitor/requests', '[data-jm-state="storage_error"]');
        $overview = $client->request('GET', '/jmonitor/');
        $connection->rollBack();

        static::assertResponseStatusCodeSame(200);
        static::assertCount(1, $crawler->filter('[data-jm-state="storage_error"]'));
        static::assertSame(['Storage unavailable'], $overview->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testAssetsAreReferencedWithTheBasePath(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/jmonitor/');
        $html = (string) $client->getResponse()->getContent();

        static::assertStringContainsString('"/bundles/jmonitor/jmonitor.css?v=', $html);
        static::assertStringContainsString('"/bundles/jmonitor/jmonitor.js?v=', $html);

        $client->request('GET', '/sub/index.php/jmonitor/', server: ['SCRIPT_NAME' => '/sub/index.php', 'SCRIPT_FILENAME' => '/srv/sub/index.php']);
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringContainsString('"/sub/bundles/jmonitor/jmonitor.css?v=', $html);
        static::assertStringContainsString('"/sub/bundles/jmonitor/jmonitor.js?v=', $html);
    }

    public function testJmonitorOpensTheOverview(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
        }
        $crawler = self::requestUntil($client, '/jmonitor/', 'a#jm-screen-requests .jm-card__value:contains("3")');
        $html = (string) $client->getResponse()->getContent();

        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertStringContainsString('jmonitor.css?v=', $html);
        static::assertSame('Overview', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('/jmonitor/?period=1h', $crawler->filter('.jm-nav__item')->first()->attr('href'));
        static::assertSame('/jmonitor/?period=24h', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('/jmonitor/_fragment', $crawler->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/jmonitor/', $crawler->filter('a.jm-brand')->attr('href'));
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertSame(['h1'], $crawler->filter('.jm-screen > .jm-heading')->children()->each(static fn(Crawler $child): string => $child->nodeName()), 'no pill, no sentence');
        static::assertSame('3', $crawler->filter('a#jm-screen-requests .jm-card__value')->text());

        $same = $client->request('GET', '/jmonitor/overview');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $same->filter('title')->text());
        static::assertSame($crawler->filter('h1')->text(), $same->filter('h1')->text());
        static::assertSame('/jmonitor/_fragment/overview', $same->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));

        $fragment = $client->request('GET', '/jmonitor/_fragment');

        static::assertResponseIsSuccessful();
        static::assertStringNotContainsString('<html', (string) $client->getResponse()->getContent());
        static::assertCount(1, $fragment->filter('.jm-screen > .jm-columns'));
        static::assertSame(['3'], $fragment->filter('a#jm-screen-requests .jm-card__value')->each(static fn(Crawler $value): string => $value->text()));
    }

    public function testAFreshInstallShowsTheCardsWithTheApplicationAtZero(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertSame(['jm-heading', 'jm-server', 'jm-columns'], self::blocksOf($crawler));
        static::assertCount(0, $crawler->filter('.jm-state, table, .jm-guide, .jm-sparkline'));
        static::assertSame([['Components', 'Application'], ['Versions', 'Configuration']], $crawler->filter('.jm-columns__col')->each(static fn(Crawler $column): array => $column->filter('h2')->each(static fn(Crawler $h2): string => $h2->text())));
        $application = $crawler->filter('section[aria-labelledby="jm-card-application"]');
        static::assertSame('last hour', $application->filter('.jm-card__mention')->text());
        static::assertSame(['Requests', 'Queries', 'Cache', 'HTTP', 'Exceptions', 'Background'], $application->filter('.jm-card__name')->each(static fn(Crawler $name): string => $name->text()));
        static::assertSame(['0', '0', '0', '0', '0', '0'], $application->filter('.jm-card__value')->each(static fn(Crawler $value): string => $value->text()));
        static::assertSame(['/jmonitor/cache-http?period=1h#jm-cache', '/jmonitor/cache-http?period=1h#jm-http'], [$application->filter('a#jm-screen-cache')->attr('href'), $application->filter('a#jm-screen-http')->attr('href')]);
        static::assertSame(['ok'], array_values(array_unique($application->filter('.jm-card__dot')->each(static fn(Crawler $dot): string => substr((string) $dot->attr('class'), \strlen('jm-card__dot jm-card__dot--'))))));
        static::assertCount(0, $application->filter('.jm-card__message'));
        static::assertSame(['Server', 'PHP', 'Symfony'], $crawler->filter('section[aria-labelledby="jm-card-components"] .jm-card__name')->each(static fn(Crawler $name): string => $name->text()));
        static::assertSame(['jmonitor/jmonitor-bundle', 'jmonitor/collector'], $crawler->filter('section[aria-labelledby="jm-card-versions"] .jm-card__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(
            ['Recording', 'Kept for', 'Storage', 'Slow request', 'Slow query', 'N+1', 'Permission', 'Ignored checks'],
            $crawler->filter('section[aria-labelledby="jm-card-configuration"] .jm-card__label')->each(static fn(Crawler $label): string => $label->text()),
        );
        static::assertSame('jmonitor.dashboard.permission', $crawler->filter('section[aria-labelledby="jm-card-configuration"] .jm-card__setting')->eq(6)->attr('title'));

        self::ensureKernelShutdown();
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);
        $crawler = $client->request('GET', '/jmonitor/');

        static::assertSame(['jm-heading', 'jm-columns'], self::blocksOf($crawler));
        static::assertSame([['Application'], ['Versions', 'Configuration']], $crawler->filter('.jm-columns__col')->each(static fn(Crawler $column): array => $column->filter('h2')->each(static fn(Crawler $h2): string => $h2->text())));
    }

    public function testWithoutStorageTheOverviewStillShowsTheStack(): void
    {
        $client = static::createClient(['doctrine' => false]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertSame(['No storage configured'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-heading', 'jm-server', 'jm-state', 'jm-columns'], self::blocksOf($crawler));
        static::assertSame([['Components'], ['Versions', 'Configuration']], $crawler->filter('.jm-columns__col')->each(static fn(Crawler $column): array => $column->filter('h2')->each(static fn(Crawler $h2): string => $h2->text())));
        static::assertGreaterThan(0, $crawler->filter('section[aria-labelledby="jm-card-components"] .jm-card__row')->count());
        static::assertSame('Storage none', $crawler->filter('section[aria-labelledby="jm-card-configuration"] .jm-card__setting[title="jmonitor.storage.connection"]')->text());
        static::assertCount(0, $crawler->filter('.jm-lead, .jm-guide'));
    }

    public function testRequestsReadsFromItsTilesToItsTable(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
            static::assertResponseIsSuccessful();
        }
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"][data-jm-requests="3"]');

        static::assertSame(
            ['jm-heading', 'jm-tiles', 'jm-panel'],
            $crawler->filter('.jm-screen > section, .jm-screen > div')->each(static fn(Crawler $block): string => explode(' ', (string) $block->attr('class'))[0]),
        );
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Requests', $crawler->filter('.jm-screen > .jm-heading > h1')->text());
        static::assertCount(0, $crawler->filter('.jm-tiles h1, .jm-heading__text, .jm-lead, .jm-checks, [data-jm-check], .jm-cards, .jm-guide, .jm-panel__header, .jm-panel__footnote'));

        $tiles = $crawler->filter('.jm-tiles > .jm-tile');
        static::assertSame(['Requests', 'Average', 'p95', 'Server errors', 'Slow requests'], $tiles->each(static fn(Crawler $tile): string => $tile->filter('.jm-tile__label')->text()));
        static::assertSame('3', $tiles->eq(0)->filter('.jm-tile__value')->text());
        static::assertCount(1, $tiles->eq(0)->filter('svg.jm-sparkline'));
        static::assertSame(['0', '0'], [$tiles->eq(3)->filter('.jm-tile__value')->text(), $tiles->eq(4)->filter('.jm-tile__value')->text()]);
        static::assertSame(['Responses with a 5xx status.', '1.0 s or more.'], [$tiles->eq(3)->attr('title'), $tiles->eq(4)->attr('title')]);
        static::assertCount(0, $crawler->filter('a.jm-tile, .jm-tile .jm-tag'));

        $table = $crawler->filter('#jm-routes-wrap');
        static::assertSame('Routes', $table->attr('aria-label'));
        static::assertSame(
            ['Route', 'Requests', 'Total time', 'Avg', 'p95', 'Where the average goes PHP SQL HTTP', 'Problems'],
            $table->filter('thead th')->each(static fn(Crawler $th): string => trim(str_replace(['↕', '↓', '↑'], '', $th->text()))),
        );
        static::assertSame('Requests × average.', $table->filter('thead th')->eq(2)->attr('title'));
        static::assertCount(0, $crawler->filter('.jm-subnav .jm-nav__badge'));
    }

    public function testTheOverviewReadsFromItsTitleToItsCards(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
            static::assertResponseIsSuccessful();
        }
        $crawler = self::requestUntil($client, '/jmonitor/overview', 'a#jm-screen-requests .jm-card__value:contains("3")');

        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame(['jm-heading', 'jm-columns'], self::blocksOf($crawler));
        static::assertCount(1, $crawler->filter('h1'));
        static::assertCount(0, $crawler->filter('.jm-heading__text'));
        static::assertSame('Overview', $crawler->filter('.jm-heading > h1')->text());

        $requests = $crawler->filter('a#jm-screen-requests');
        static::assertSame('/jmonitor/requests?period=1h', $requests->attr('href'));
        static::assertSame(['Healthy Requests 3'], [$requests->text()]);
        static::assertCount(0, $crawler->filter('svg.jm-sparkline, .jm-lead, .jm-checks, table, .jm-guide, .jm-split'));

        static::assertSame(['Overview', 'Application'], $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('Overview', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('/jmonitor/?period=1h', $crawler->filter('.jm-nav__item')->first()->attr('href'));
        static::assertCount(0, $crawler->filter('.jm-subnav'));
    }

    public function testAPageOfTheOverviewNeverAsksForTheReleasesAndItsRefreshAsksOnce(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);
        $client->disableReboot();
        $kernel = $client->getKernel();
        \assert($kernel instanceof TestKernel);
        $journal = $kernel->getVarDir() . '/release-calls';
        @unlink($journal);
        $clearer = $kernel->getContainer()->get('cache.global_clearer');
        \assert($clearer instanceof Psr6CacheClearer);
        $clearer->clearPool('jmonitor.release.cache');
        $versions = static fn(Crawler $crawler): array => $crawler->filter('section[aria-labelledby="jm-card-versions"] .jm-card__setting')->each(static fn(Crawler $setting): string => $setting->text());
        $installed = [];
        foreach (['jmonitor/jmonitor-bundle', 'jmonitor/collector'] as $package) {
            $installed[$package] = InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) ?? 'unknown' : 'unknown';
        }
        $released = array_keys(array_filter($installed, static fn(string $version): bool => preg_match('/^v?\d+\.\d+\.\d+$/', $version) === 1));

        $page = $client->request('GET', '/jmonitor/');

        static::assertSame([], FakeReleaseSource::journal($journal));
        static::assertSame(array_map(static fn(string $package, string $version): string => $package . ' ' . $version, array_keys($installed), $installed), $versions($page), 'without a tag before a refresh');

        $client->request('GET', '/jmonitor/_fragment');
        $refresh = $client->request('GET', '/jmonitor/_fragment');

        static::assertContains('jmonitor/collector', $released, 'the collector is a released dependency: without one, the refresh has nothing to ask');
        static::assertSame($released, FakeReleaseSource::journal($journal), 'only a released version is compared, and its release is kept');
        static::assertSame(
            array_map(static fn(string $package, string $version): string => $package . ' ' . $version . (\in_array($package, $released, true) ? ' 9.9.9 available' : ''), array_keys($installed), $installed),
            $versions($refresh),
        );

        $page = $client->request('GET', '/jmonitor/');

        static::assertContains('https://github.com/jmonitor/collector/releases/tag/v9.9.9', $page->filter('a.jm-card__mark')->each(static fn(Crawler $mark): string => (string) $mark->attr('href')));
        static::assertSame($released, FakeReleaseSource::journal($journal), 'a page shows what the refresh put in the cache');
    }

    public function testTheBackgroundRowAddsUpMessagesTasksAndCommands(): void
    {
        [$client] = $this->backgroundWithAMessageATaskAndACommand();

        $crawler = $client->request('GET', '/jmonitor/overview');
        $row = $crawler->filter('a#jm-screen-background');

        static::assertSame(['Background', '5'], [$row->filter('.jm-card__name')->text(), $row->filter('.jm-card__value')->text()]);
        static::assertSame('/jmonitor/background?period=1h', $row->attr('href'));
        static::assertSame('1', $crawler->filter('a#jm-screen-requests .jm-card__value')->text());
    }

    public function testAServerErrorRaisesItsTileTagsItsRouteAndBadgesTheTab(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/boom');
            static::assertResponseStatusCodeSame(500);
        }
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_boom"][data-jm-requests="2"]');

        static::assertSame('2', $crawler->filter('.jm-tile')->eq(0)->filter('.jm-tile__value')->text());
        static::assertCount(0, $crawler->filter('[data-jm-check], .jm-lead, .jm-checks'));
        $tile = $crawler->filter('a.jm-tile.jm-tile--bad');
        static::assertCount(1, $tile);
        static::assertSame(['Server errors', '2', 'Critical'], [$tile->filter('.jm-tile__label')->text(), $tile->filter('.jm-tile__value')->text(), $tile->filter('.jm-tag--bad')->text()]);
        static::assertSame('/jmonitor/requests?period=1h&sort=problems&dir=desc#jm-routes-wrap', $tile->attr('href'));
        $tag = $crawler->filter('tr[data-jm-route="GET app_boom"] .jm-tag--bad');
        static::assertSame(['2 × 5xx'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/exceptions?period=1h'], [$tag->nodeName(), $tag->attr('href')]);
        static::assertMatchesRegularExpression('/^jm-routes-[0-9a-f]{32}-tag-exceptions$/', (string) $tag->attr('id'));

        $sorted = $client->click($tile->link());
        static::assertResponseIsSuccessful();
        static::assertSame('descending', $sorted->filter('#jm-routes-wrap th.is-sorted')->attr('aria-sort'));
        static::assertSame('Problems', trim(str_replace(['↕', '↓', '↑'], '', $sorted->filter('#jm-routes-wrap th.is-sorted')->text())));

        $badge = $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"] .jm-nav__badge');
        static::assertCount(1, $badge);
        static::assertSame('1 critical in the last hour', $badge->attr('title'));
        static::assertStringContainsString('jm-nav__badge--bad', (string) $badge->attr('class'));
        static::assertStringStartsWith('1 critical', $badge->text());
    }

    public function testTheBadgeOfRequestsShowsOnTheOtherTabs(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_boom"][data-jm-requests="1"]');

        foreach (['/jmonitor/exceptions', '/jmonitor/_fragment/exceptions', '/jmonitor/cache-http'] as $uri) {
            $crawler = $client->request('GET', $uri);
            static::assertResponseIsSuccessful($uri);

            $tabs = $crawler->filter(($uri === '/jmonitor/_fragment/exceptions' ? 'template[data-jm-slot-content="subnav"]' : '.jm-header') . ' nav.jm-subnav[aria-label="Application"] .jm-subnav__item');
            static::assertSame(
                ['1 critical in the last hour'],
                $tabs->filter('.jm-nav__badge')->each(static fn(Crawler $badge): string => (string) $badge->attr('title')),
                $uri,
            );
            static::assertSame('/jmonitor/requests?period=1h', $tabs->filter('.jm-nav__badge')->closest('a')?->attr('href'), $uri);
        }
    }

    public function testTheRequestsScreenKeepsItsEmptyState(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertResponseIsSuccessful();
        static::assertSame('empty', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertSame('Requests', $crawler->filter('.jm-heading h1')->text());
        static::assertSame('Traffic and response times per route, last hour.', $crawler->filter('.jm-heading p')->text());
        static::assertStringContainsString('Waiting for traffic', $crawler->filter('[data-jm-state="empty"]')->last()->text());
        static::assertCount(1, $crawler->filter('h1'));
        static::assertCount(0, $crawler->filter('.jm-lead, .jm-checks, .jm-cards, .jm-guide, .jm-nav__badge'));
    }

    public function testAnUnknownScreenIsNotFound(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/jmonitor/nope');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/jmonitor/_fragment/nope');
        static::assertResponseStatusCodeSame(404);
    }

    public function testAPathOfSeveralSegmentsMatchesTheRouteAndIsNotFound(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/jmonitor/requests/detail');
        static::assertRouteSame('jmonitor_screen');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/jmonitor/_fragment/requests/detail');
        static::assertRouteSame('jmonitor_screen_fragment');
        static::assertResponseStatusCodeSame(404);
    }

    public function testSortAndPeriodLinksStayOnTheScreen(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/jmonitor/requests?period=6h&sort=avg&dir=asc', 'tr[data-jm-route="GET app_hello"]');

        static::assertSame('/jmonitor/requests?period=6h&sort=avg&dir=desc', $crawler->filter('th.is-sorted a.jm-sort')->attr('href'));
        static::assertSame('ascending', $crawler->filter('th.is-sorted')->attr('aria-sort'));
        static::assertSame('/jmonitor/requests?period=24h&sort=avg&dir=asc', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('/jmonitor/requests?period=6h', $crawler->filter('.jm-nav__item')->eq(1)->attr('href'));
        static::assertSame('/jmonitor/requests?period=6h', $crawler->filter('.jm-header .jm-subnav__item')->first()->attr('href'));
        static::assertCount(0, $crawler->filter('tr[data-jm-route="GET app_hello"] td')->eq(4)->filter('.jm-split__text'));
        static::assertMatchesRegularExpression('/^PHP \S+ m?s, SQL 0 ms, HTTP out 0 ms$/', $crawler->filter('tr[data-jm-route="GET app_hello"] td')->eq(4)->filter('.jm-visually-hidden')->text());
    }

    public function testTheQueriesScreenListsQueriesAndRepeatedOnes(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/jmonitor/queries', 'tr[data-jm-nplus1="GET app_n_plus_one"]');

        static::assertResponseIsSuccessful();
        static::assertSame('12', $crawler->filter('tr[data-jm-nplus1="GET app_n_plus_one"]')->attr('data-jm-repeats-max'));
        $query = $crawler->filter('tr[data-jm-query][data-jm-executions="12"]');
        static::assertCount(1, $query);
        static::assertStringContainsString('demo_items', $query->text());
        static::assertContains('Queries', $crawler->filter('.jm-header .jm-subnav__item > span:first-of-type')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('Queries', $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"] > span:first-of-type')->text());
    }

    public function testSortingOnProblemsWhenNoneIsSlowStillListsTheQueries(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/jmonitor/queries?sort=problems', 'tr[data-jm-query][data-jm-executions="12"]');

        static::assertSame('ready', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertStringContainsString('demo_items', $crawler->filter('tr[data-jm-query][data-jm-executions="12"]')->text());
        static::assertStringStartsWith('Problems', trim($crawler->filter('th.is-sorted')->text()));

        $crawler = $client->request('GET', '/jmonitor/queries?sort=slow');
        static::assertResponseIsSuccessful();
        static::assertStringStartsWith('Total time', trim($crawler->filter('th.is-sorted')->text()));
        static::assertSame('descending', $crawler->filter('th.is-sorted')->attr('aria-sort'));
    }

    public function testAHostileQueryTextIsShownEscaped(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hostile-query');
        static::assertResponseIsSuccessful();
        self::requestUntil($client, '/jmonitor/queries', 'tr[data-jm-query] .jm-sql');
        $html = (string) $client->getResponse()->getContent();

        static::assertStringContainsString('&lt;img', $html);
        static::assertStringNotContainsString('<img src=x', $html);
        static::assertStringNotContainsString('<script>', $html);
    }

    public function testTheQueriesScreenShowsStoredQueriesWhileRecordingIsOff(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        (new DbalStorage($connection, 604800))->store(
            [new Aggregate(Period::OneHour, Period::OneHour->bucketFor($now), Metric::QUERY_DURATION, 'a1b2c3d4e5f6a7b8', 3, 6.0, 4.0)],
            $now,
            ['a1b2c3d4e5f6a7b8' => 'SELECT * FROM demo_items WHERE id = ?'],
        );

        $crawler = $client->request('GET', '/jmonitor/queries');

        static::assertResponseIsSuccessful();
        static::assertSame('ready', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertSame('Queries', $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
        static::assertStringContainsString('demo_items', $crawler->filter('tr[data-jm-query][data-jm-executions="3"]')->text());
    }

    public function testTheQueriesScreenSaysRecordingIsOffWhenNothingIsStored(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);

        $crawler = $client->request('GET', '/jmonitor/queries');

        static::assertResponseIsSuccessful();
        static::assertSame('recording_disabled', $crawler->filter('.jm-screen')->attr('data-jm-state'));
        static::assertContains('Queries', $crawler->filter('.jm-header .jm-subnav__item')->each(static fn(Crawler $item): string => $item->text()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function withoutSqlRecording(): iterable
    {
        yield 'SQL recording off' => [['sql' => ['enabled' => false]], true];
        yield 'SQL recording off while recording is off' => [['enabled' => false, 'sql' => ['enabled' => false]], true];
        yield 'no Doctrine connection' => [[], false];
    }

    /**
     * @param array<string, mixed> $recording
     */
    #[DataProvider('withoutSqlRecording')]
    public function testTheQueriesScreenIsAbsentWithoutSqlRecording(array $recording, bool $doctrine): void
    {
        $client = static::createClient(['doctrine' => $doctrine, 'jmonitor' => ['recording' => $recording + $this->recording()['recording']]]);

        $crawler = $client->request('GET', '/jmonitor/');
        static::assertResponseIsSuccessful();
        static::assertNotContains('Queries', $crawler->filter('.jm-nav__item, .jm-subnav__item')->each(static fn(Crawler $item): string => $item->text()));

        $client->request('GET', '/jmonitor/queries');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/jmonitor/_fragment/queries');
        static::assertResponseStatusCodeSame(404);
    }

    public function testTheNavigationHasTwoLevels(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertSame(['Overview', 'Application', 'Stack'], $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('Application', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame(
            ['/jmonitor/?period=1h', '/jmonitor/requests?period=1h', '/jmonitor/stack?period=1h'],
            $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => (string) $item->attr('href')),
        );
        static::assertSame('/jmonitor/', $crawler->filter('a.jm-brand')->attr('href'));

        $fragment = $client->request('GET', '/jmonitor/_fragment/queries?period=6h');
        $tabs = $fragment->filter('nav.jm-subnav[aria-label="Application"] .jm-subnav__item');

        static::assertSame(['Requests', 'Queries', 'Cache & HTTP', 'Exceptions', 'Background'], $tabs->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('Queries', $fragment->filter('.jm-subnav__item[aria-current="page"]')->text());
        static::assertSame('/jmonitor/requests?period=6h', $tabs->first()->attr('href'));
        static::assertSame('Queries', $fragment->filter('.jm-heading h1')->text());
        static::assertCount(0, $fragment->filter('.jm-nav'));
    }

    public function testTheNavigationListsTheScreensInOrder(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertSame(
            ['Requests', 'Queries', 'Cache & HTTP', 'Exceptions', 'Background'],
            $crawler->filter('.jm-header .jm-subnav__item')->each(static fn(Crawler $item): string => $item->text()),
        );
    }

    public function testTheNavigationHasThreeEntriesAndSixTabs(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'security' => true, 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertSame(['Overview', 'Application', 'Stack'], $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));
        $tabs = $crawler->filter('.jm-header nav.jm-subnav[aria-label="Application"] .jm-subnav__item');
        static::assertSame(['Requests', 'Queries', 'Cache & HTTP', 'Exceptions', 'Users', 'Background'], $tabs->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame(
            ['/jmonitor/requests?period=1h', '/jmonitor/queries?period=1h', '/jmonitor/cache-http?period=1h', '/jmonitor/exceptions?period=1h', '/jmonitor/users?period=1h', '/jmonitor/background?period=1h'],
            $tabs->each(static fn(Crawler $item): string => (string) $item->attr('href')),
        );

        $background = $client->request('GET', '/jmonitor/background', ['period' => '6h']);
        static::assertResponseIsSuccessful();
        static::assertSame('Application', $background->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('Background', $background->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
        static::assertSame(['Background'], $background->filter('.jm-screen > .jm-heading > h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(1, $background->filter('h1'));
        static::assertCount(0, $background->filter('.jm-heading__text'));

        $cacheHttp = $client->request('GET', '/jmonitor/cache-http');
        static::assertResponseIsSuccessful();
        static::assertSame('Application', $cacheHttp->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('Cache & HTTP', $cacheHttp->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
        static::assertSame(['Cache & HTTP'], $cacheHttp->filter('.jm-screen > .jm-heading > h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(1, $cacheHttp->filter('h1'));
        static::assertCount(0, $cacheHttp->filter('.jm-heading__text'));
    }

    public function testTheApplicationEntryCountsTheCriticalAndTheWarningChecksOfItsSixCards(): void
    {
        $client = static::createClient([
            'jmonitor' => ['recording' => ['slow_threshold' => 15, 'sql' => ['slow_threshold' => 60000]] + $this->recording()['recording']],
            'security' => true,
            'scheduler' => true,
        ]);
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        $client->request('GET', '/slow');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        static::assertSame(1, (new ApplicationTester($application))->run(['command' => 'app:work', '--fail' => true]));
        self::requestUntil($client, '/jmonitor/requests', '[data-jm-slot="nav-application"] .jm-nav__badge[title="2 critical in the last hour"]');
        $crawler = self::requestUntil($client, '/jmonitor/requests', '[data-jm-slot="nav-application"] .jm-nav__badge[title="2 warnings in the last hour"]');

        static::assertSame(['Overview', 'Application', 'Stack'], $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => trim((string) $item->getNode(0)?->firstChild?->textContent)));
        static::assertSame(
            [['jm-nav__badge jm-nav__badge--bad', '2', '2 critical in the last hour'], ['jm-nav__badge jm-nav__badge--warn', '2', '2 warnings in the last hour']],
            self::pills($crawler->filter('[data-jm-slot="nav-application"]')),
        );

        $cards = $crawler->filter('.jm-header nav.jm-subnav[aria-label="Application"] .jm-subnav__item');
        static::assertSame(
            [
                'Requests' => ['1 critical in the last hour', '1 warning in the last hour'],
                'Queries' => ['1 warning in the last hour'],
                'Cache & HTTP' => [],
                'Exceptions' => [],
                'Users' => [],
                'Background' => ['1 critical in the last hour'],
            ],
            array_combine(
                $cards->each(static fn(Crawler $card): string => $card->filter('span:first-of-type')->text()),
                $cards->each(static fn(Crawler $card): array => $card->filter('.jm-nav__badge')->each(static fn(Crawler $pill): string => (string) $pill->attr('title'))),
            ),
        );
        static::assertCount(6, $cards->filter('svg.jm-icon[aria-hidden="true"]'));
        foreach (['bad' => 2, 'warn' => 2] as $tone => $count) {
            static::assertSame($count, array_sum($cards->filter('.jm-nav__badge--' . $tone)->each(static fn(Crawler $pill): int => (int) $pill->getNode(0)?->firstChild?->textContent)), $tone);
        }

        $fragment = $client->request('GET', '/jmonitor/_fragment/queries?period=1h');
        static::assertResponseIsSuccessful();
        static::assertCount(0, $fragment->filter('.jm-nav'));
        static::assertSame(
            [['jm-nav__badge jm-nav__badge--bad', '2', '2 critical in the last hour'], ['jm-nav__badge jm-nav__badge--warn', '2', '2 warnings in the last hour']],
            self::pills($fragment->filter('template[data-jm-slot-content="nav-application"]')),
        );
        static::assertSame('Queries', $fragment->filter('.jm-subnav__item[aria-current="page"] span:first-of-type')->text());
    }

    public function testBackgroundShowsMessagesTasksAndCommands(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        $client->request('GET', '/dispatch');
        static::assertResponseIsSuccessful();
        static::assertSame(0, (new ApplicationTester($application))->run(
            ['command' => 'messenger:consume', 'receivers' => ['async'], '--limit' => '3', '--time-limit' => '10'],
            ['interactive' => false],
        ));
        static::assertSame(0, (new ApplicationTester($application))->run(['command' => 'app:work']));
        self::requestUntil($client, '/jmonitor/background', 'section#jm-commands tr[data-jm-command="app:work"][data-jm-runs="1"]');
        $crawler = self::requestUntil($client, '/jmonitor/background', 'section#jm-messages tr[data-jm-message][data-jm-sent="3"][data-jm-handled="3"]');

        static::assertResponseIsSuccessful();
        $sections = $crawler->filter('.jm-screen > section.jm-part');
        static::assertSame(['jm-messages', 'jm-tasks', 'jm-commands'], $sections->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['Messages', 'Scheduled tasks', 'Commands'], $sections->each(static fn(Crawler $section): string => $section->filter('h2.jm-part__title')->text()));
        static::assertCount(0, $crawler->filter('.jm-section, .jm-section__summary'));
        static::assertSame([Ping::class], $crawler->filter('section#jm-messages tr[data-jm-message]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-message')));
        static::assertSame(
            ['app:work --times=2', '@' . PurgeTask::class . '::purge', Ping::class, 'app:work'],
            $crawler->filter('section#jm-tasks tr[data-jm-task]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-task')),
        );
        static::assertSame(['app:work'], $crawler->filter('section#jm-commands tr[data-jm-command]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-command')));
        static::assertSame(['1'], $crawler->filter('section#jm-commands tr[data-jm-command]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-runs')));
        foreach (['messages', 'tasks', 'commands'] as $id) {
            static::assertCount(0, $crawler->filter('section#jm-' . $id . ' .jm-cards'), $id);
            static::assertCount(0, $crawler->filter('section#jm-' . $id . ' .jm-section__empty'), $id);
        }
        static::assertCount(0, $crawler->filter('.jm-state'));
        static::assertSame('Application', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('Background', $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
    }

    public function testBackgroundShowsThreePartsOfTilesAndTablesWithoutAnyText(): void
    {
        [$client, $crawler] = $this->backgroundWithAMessageATaskAndACommand();

        static::assertSame(['jm-part', 'jm-part', 'jm-part'], $crawler->filter('.jm-screen > section')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertSame(['Messages', 'Scheduled tasks', 'Commands'], $crawler->filter('h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-lead, .jm-checks, [data-jm-check], .jm-guide, .jm-cards, .jm-section, .jm-section__summary, .jm-section__empty, .jm-panel__header, .jm-panel__meta, .jm-panel__footnote, .jm-tag, a.jm-tile, .jm-state'));
        foreach (['messages', 'tasks', 'commands'] as $part) {
            static::assertSame(['h2', 'div', 'div'], $crawler->filter('#jm-' . $part)->children()->each(static fn(Crawler $child): string => $child->nodeName()), $part);
            static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit', 'jm-panel'], $crawler->filter('#jm-' . $part)->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $part);
        }
        $tiles = static fn(string $part): array => $crawler->filter('section#jm-' . $part . ' .jm-tile')->each(static fn(Crawler $tile): array => [$tile->filter('.jm-tile__label')->text(), $tile->filter('.jm-tile__value')->text(), (string) $tile->attr('title')]);
        static::assertSame([
            ['Sent', '3', 'Messages put in a transport. Above Handled, the workers do not keep up.'],
            ['Handled', '3', 'Times a worker handled a message, failed and retried attempts included.'],
            ['Failed', '0', 'Messages that failed for good, without a retry left.'],
        ], $tiles('messages'));
        static::assertSame([['Runs', '1', 'Runs started by the schedule.'], ['Failed', '0', 'Runs whose task threw.']], $tiles('tasks'));
        static::assertSame([
            ['Runs', '1', 'Runs of bin/console. Internal commands such as cache:clear and messenger:consume are not recorded.'],
            ['Failed', '0', 'Runs that ended with an exit code other than 0.'],
        ], $tiles('commands'));
        static::assertSame(['jm-tile', 'jm-tile', 'jm-tile jm-tile--zero'], $crawler->filter('section#jm-messages .jm-tile')->each(static fn(Crawler $tile): string => (string) $tile->attr('class')));

        $headers = static fn(string $section): array => $crawler->filter('section#jm-' . $section . ' thead th')->each(static fn(Crawler $th): string => trim(($th->filter('span')->count() > 0 ? $th->filter('span')->first() : $th)->text()));
        $titles = static fn(string $section): array => $crawler->filter('section#jm-' . $section . ' thead th')->each(static fn(Crawler $th): ?string => $th->attr('title'));
        static::assertSame(['Message', 'Sent', 'Handled', 'Avg', 'p95', 'Where the average goes PHP SQL HTTP', 'Problems'], $headers('messages'));
        static::assertSame([null, 'Messages put in a transport.', 'Times a worker handled a message, failed and retried attempts included.', null, '95 % of the messages are faster.', null, null], $titles('messages'));
        static::assertSame(['Task', 'Schedule', 'Next run', 'Last run', 'Runs', 'Avg', 'Problems'], $headers('tasks'));
        static::assertSame([null, null, null, null, 'Runs in the period. A daily task can show 0 over one hour.', null, null], $titles('tasks'));
        static::assertSame(['Command', 'Runs', 'Avg', 'Max', 'Last run', 'Where the average goes PHP SQL HTTP', 'Problems'], $headers('commands'));
        static::assertSame([null, null, null, 'The longest run.', null, null, null], $titles('commands'));
        static::assertSame(['Where the average goes', 'Where the average goes'], $crawler->filter('.jm-part thead .jm-legend-heading > .jm-visually-hidden')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['jm-table jm-table--legend', 'jm-table', 'jm-table jm-table--legend'], $crawler->filter('.jm-part table')->each(static fn(Crawler $table): string => (string) $table->attr('class')));
        static::assertSame([Ping::class], $crawler->filter('section#jm-messages tr[data-jm-message]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-message')));
        static::assertCount(1, $crawler->filter('section#jm-messages tr[data-jm-message] .jm-split'));
        static::assertCount(1, $crawler->filter('section#jm-commands tr[data-jm-command="app:work"] .jm-split'));
        static::assertStringNotContainsString('PHP only', $crawler->filter('.jm-screen')->text());
        static::assertStringNotContainsString('queries', $crawler->filter('section#jm-commands')->text());
        static::assertSame('every 1 second', $crawler->filter('section#jm-tasks tr[data-jm-task="app:work"] td')->eq(0)->text());
        static::assertCount(0, $crawler->filter('.jm-nav__badge'));

        foreach (['messages.max', 'messages.failed', 'messages.retried', 'messages.sql', 'tasks.max', 'tasks.failed', 'commands.memory', 'commands.failed', 'commands.sql'] as $removed) {
            $old = $client->request('GET', '/jmonitor/background', ['sort' => $removed, 'dir' => 'asc']);

            static::assertResponseIsSuccessful($removed);
            static::assertSame(
                [['Handled', 'descending'], ['Next run', 'ascending'], ['Last run', 'descending']],
                $old->filter('th.is-sorted')->each(static fn(Crawler $th): array => [$th->filter('.jm-sort span')->first()->text(), (string) $th->attr('aria-sort')]),
                $removed,
            );
        }

        $problems = $client->request('GET', '/jmonitor/background', ['sort' => 'tasks.problems', 'dir' => 'desc']);

        static::assertSame(
            [['Handled', 'descending'], ['Problems', 'descending'], ['Last run', 'descending']],
            $problems->filter('th.is-sorted')->each(static fn(Crawler $th): array => [$th->filter('.jm-sort span')->first()->text(), (string) $th->attr('aria-sort')]),
        );
    }

    public function testBackgroundWithoutAnythingRecordedShowsItsTilesAtZeroAndItsDeclaredTasks(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertSame(['Background'], $crawler->filter('h1.jm-heading__title')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame(['jm-part', 'jm-part', 'jm-part'], $crawler->filter('.jm-screen > section')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit'], $crawler->filter('#jm-messages')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit', 'jm-panel'], $crawler->filter('#jm-tasks')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit'], $crawler->filter('#jm-commands')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['0', '0', '0', '0', '0', '0', '0'], $crawler->filter('.jm-tile__value')->each(static fn(Crawler $value): string => $value->text()));
        static::assertCount(7, $crawler->filter('.jm-tile.jm-tile--zero'));
        static::assertCount(4, $crawler->filter('section#jm-tasks tr[data-jm-task]'));
        static::assertCount(1, $crawler->filter('table'));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-lead, .jm-checks, .jm-guide, .jm-cards, .jm-state, .jm-section__empty, .jm-tag, a.jm-tile'));
    }

    public function testCacheAndHttpShareAScreen(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/cached');
            static::assertResponseIsSuccessful();
        }
        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/call');
            static::assertResponseIsSuccessful();
        }
        self::requestUntil($client, '/jmonitor/cache-http', 'section#jm-cache tr[data-jm-pool="cache.app"][data-jm-reads="3"]');
        $crawler = self::requestUntil($client, '/jmonitor/cache-http', 'section#jm-http tr[data-jm-host="api.example.com:8443"][data-jm-calls="2"]');

        static::assertResponseIsSuccessful();
        $sections = $crawler->filter('.jm-screen > section.jm-part');
        static::assertSame(['jm-cache', 'jm-http'], $sections->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['Cache', 'HTTP'], $sections->each(static fn(Crawler $section): string => $section->filter('h2.jm-part__title')->text()));
        static::assertCount(0, $crawler->filter('.jm-section, .jm-section__summary'));
        static::assertSame(['cache.app'], $crawler->filter('section#jm-cache tr[data-jm-pool]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-pool')));
        static::assertSame(['3'], $crawler->filter('section#jm-cache tr[data-jm-pool]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-reads')));
        static::assertSame(['api.example.com:8443'], $crawler->filter('section#jm-http tr[data-jm-host]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-host')));
        static::assertSame('Cache & HTTP', $crawler->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
    }

    public function testCacheAndHttpShowsTwoPartsOfTilesAndTablesWithoutAnyText(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/cached');
            static::assertResponseIsSuccessful();
        }
        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/call');
            static::assertResponseIsSuccessful();
        }
        self::requestUntil($client, '/jmonitor/cache-http', 'section#jm-cache tr[data-jm-pool="cache.app"][data-jm-reads="3"]');
        $crawler = self::requestUntil($client, '/jmonitor/cache-http', 'section#jm-http tr[data-jm-host="api.example.com:8443"][data-jm-calls="2"]');

        static::assertSame(['jm-part', 'jm-part'], $crawler->filter('.jm-screen > section')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Cache & HTTP'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertSame('jm-heading__title', $crawler->filter('h1')->attr('class'));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-lead, .jm-checks, .jm-guide, .jm-cards, .jm-section__summary, .jm-panel__header, .jm-panel__meta, .jm-panel__footnote, .jm-tag, a.jm-tile'));
        foreach (['cache', 'http'] as $part) {
            static::assertSame(['h2', 'div', 'div'], $crawler->filter('#jm-' . $part)->children()->each(static fn(Crawler $child): string => $child->nodeName()), $part);
            static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit', 'jm-panel'], $crawler->filter('#jm-' . $part)->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $part);
        }
        $cache = $crawler->filter('section#jm-cache .jm-tile');
        static::assertSame(['Reads', 'Hit rate', 'Pools under 50 %'], $cache->filter('.jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['3', '67 %', '0'], $cache->filter('.jm-tile__value')->each(static fn(Crawler $value): string => $value->text()));
        static::assertSame(['Times your code asked the cache.', 'Reads found in the cache.', 'With 20 reads or more.'], $cache->each(static fn(Crawler $tile): string => (string) $tile->attr('title')));
        $http = $crawler->filter('section#jm-http .jm-tile');
        static::assertSame(['Calls', 'Time in calls', 'Error responses', 'No answer'], $http->filter('.jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['2', '0', '0'], [$http->eq(0)->filter('.jm-tile__value')->text(), $http->eq(2)->filter('.jm-tile__value')->text(), $http->eq(3)->filter('.jm-tile__value')->text()]);
        static::assertSame(
            ['Calls your code makes to other sites and APIs through the Symfony HTTP client.', 'Time your code waited for other sites.', 'Answers with a 4xx or 5xx status.', 'Timeouts and network errors.'],
            $http->each(static fn(Crawler $tile): string => (string) $tile->attr('title')),
        );
        static::assertSame(
            ['Pool', 'Reads', 'Hit rate', 'Writes', 'Problems'],
            $crawler->filter('section#jm-cache thead th')->each(static fn(Crawler $th): string => trim(($th->filter('span')->count() > 0 ? $th->filter('span')->first() : $th)->text())),
        );
        static::assertSame([null, null, 'Reads found in the cache.', 'Items saved.', null], $crawler->filter('section#jm-cache thead th')->each(static fn(Crawler $th): ?string => $th->attr('title')));
        static::assertSame(
            ['Host', 'Calls', 'Total time', 'Avg', 'Max', 'Problems'],
            $crawler->filter('section#jm-http thead th')->each(static fn(Crawler $th): string => trim(($th->filter('span')->count() > 0 ? $th->filter('span')->first() : $th)->text())),
        );
        static::assertSame([null, null, null, null, 'The slowest call.', null], $crawler->filter('section#jm-http thead th')->each(static fn(Crawler $th): ?string => $th->attr('title')));
        static::assertSame('67 %', $crawler->filter('section#jm-cache tr[data-jm-pool="cache.app"] .jm-bar__value')->text());
        static::assertCount(1, $crawler->filter('section#jm-http tr[data-jm-host="api.example.com:8443"] .jm-bar'));
        static::assertCount(0, $crawler->filter('.jm-subnav .jm-nav__badge'));

        foreach (['cache.hits', 'cache.misses', 'cache.deletes', 'http.4xx', 'http.5xx', 'http.failed'] as $removed) {
            $old = $client->request('GET', '/jmonitor/cache-http', ['sort' => $removed, 'dir' => 'asc']);

            static::assertResponseIsSuccessful($removed);
            static::assertSame(
                [['Reads', 'descending'], ['Total time', 'descending']],
                $old->filter('th.is-sorted')->each(static fn(Crawler $th): array => [$th->filter('.jm-sort span')->first()->text(), (string) $th->attr('aria-sort')]),
                $removed,
            );
        }

        $problems = $client->request('GET', '/jmonitor/cache-http', ['sort' => 'cache.problems', 'dir' => 'desc']);

        static::assertSame(
            [['Problems', 'descending'], ['Total time', 'descending']],
            $problems->filter('th.is-sorted')->each(static fn(Crawler $th): array => [$th->filter('.jm-sort span')->first()->text(), (string) $th->attr('aria-sort')]),
        );
    }

    public function testTheFormerAddressesAreNotFound(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        foreach (['commands', 'messages', 'scheduler', 'http-client', 'cache'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);

            $client->request('GET', '/jmonitor/_fragment/' . $address);
            static::assertResponseStatusCodeSame(404, '_fragment/' . $address);

            $client->request('POST', '/jmonitor/_action/' . $address, ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            static::assertResponseStatusCodeSame(404, '_action/' . $address);
        }

        foreach (['background', 'cache-http', 'stack', '_fragment/background', '_fragment/cache-http', '_fragment/stack'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseIsSuccessful($address);
        }
    }

    public function testAPartWithoutActivityShowsItsTilesAtZeroWithoutTableNorText(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        $commands = $crawler->filter('section#jm-commands');
        static::assertSame(['jm-part__title', 'jm-tiles jm-tiles--fit'], $commands->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['Runs 0', 'Failed 0'], $commands->filter('.jm-tile')->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertStringNotContainsString('No command ran', $crawler->filter('.jm-screen')->text());
        static::assertCount(0, $crawler->filter('.jm-state, .jm-cards, table, .jm-section__empty, .jm-tag, a.jm-tile'));

        $week = $client->request('GET', '/jmonitor/_fragment/background', ['period' => '7d']);
        static::assertSame(['Runs 0', 'Failed 0'], $week->filter('section#jm-commands .jm-tile')->each(static fn(Crawler $tile): string => $tile->text()));
        static::assertCount(0, $week->filter('.jm-section__empty, table'));

        $cacheHttp = $client->request('GET', '/jmonitor/cache-http');
        static::assertSame(['jm-cache', 'jm-http'], $cacheHttp->filter('.jm-screen > section.jm-part')->each(static fn(Crawler $part): string => (string) $part->attr('id')));
        static::assertSame(['0', '—', '0'], $cacheHttp->filter('section#jm-cache .jm-tile__value')->each(static fn(Crawler $value): string => $value->text()));
        static::assertSame(['0', '0', '0', '0'], $cacheHttp->filter('section#jm-http .jm-tile__value')->each(static fn(Crawler $value): string => $value->text()));
        static::assertCount(0, $cacheHttp->filter('.jm-state, .jm-cards, table, .jm-section__empty, .jm-tag, a.jm-tile'));
    }

    public function testBackgroundDisappearsWithoutAnyOfItsSections(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['commands' => ['enabled' => false]] + $this->recording()['recording']]]);

        $crawler = $client->request('GET', '/jmonitor/');
        static::assertSame(['Overview', 'Application', 'Stack'], $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => trim((string) $item->getNode(0)?->firstChild?->textContent)));

        foreach (['background', '_fragment/background', 'commands'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);
        }
        $client->request('POST', '/jmonitor/_action/background', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        static::assertResponseStatusCodeSame(404);
    }

    public function testCacheAndHttpDisappearsWithoutAnyOfItsSections(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['cache' => false, 'http_client' => false] + $this->recording()['recording']]]);

        $crawler = $client->request('GET', '/jmonitor/requests');
        static::assertSame(['Requests', 'Queries', 'Exceptions', 'Background'], $crawler->filter('.jm-header .jm-subnav__item')->each(static fn(Crawler $item): string => $item->text()));

        foreach (['cache-http', '_fragment/cache-http'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);
        }

        self::ensureKernelShutdown();
        $client = static::createClient(['jmonitor' => ['recording' => ['cache' => false] + $this->recording()['recording']]]);
        $crawler = $client->request('GET', '/jmonitor/cache-http');
        static::assertResponseIsSuccessful();
        static::assertSame(['jm-http'], $crawler->filter('.jm-screen > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
    }

    public function testSortingCommandsLeavesMessagesAndTasksAlone(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        $client->request('GET', '/dispatch', ['count' => '1']);
        static::assertResponseIsSuccessful();
        static::assertSame(0, (new ApplicationTester($application))->run(['command' => 'app:work']));
        self::requestUntil($client, '/jmonitor/background', 'section#jm-messages tr[data-jm-message][data-jm-sent="1"]');
        $crawler = self::requestUntil($client, '/jmonitor/background?sort=commands.runs&dir=asc', 'section#jm-commands tr[data-jm-command="app:work"][data-jm-runs="1"]');

        static::assertResponseIsSuccessful();
        $sorted = static fn(string $section): array => $crawler->filter('section#jm-' . $section . ' th.is-sorted')->each(static fn(Crawler $th): array => [$th->filter('.jm-sort span')->first()->text(), (string) $th->attr('aria-sort')]);
        static::assertSame([['Runs', 'ascending']], $sorted('commands'));
        static::assertSame([['Handled', 'descending']], $sorted('messages'));
        static::assertSame([['Next run', 'ascending']], $sorted('tasks'));

        $link = static fn(string $section, string $label): string => (string) $crawler->filter('section#jm-' . $section . ' th a.jm-sort')->reduce(static fn(Crawler $a): bool => $a->filter('span')->first()->text() === $label)->attr('href');
        static::assertSame('/jmonitor/background?period=1h&sort=commands.runs&dir=desc#jm-commands', $link('commands', 'Runs'));
        static::assertSame('/jmonitor/background?period=1h&sort=messages.handled&dir=asc#jm-messages', $link('messages', 'Handled'));
        static::assertSame('/jmonitor/background?period=1h&sort=tasks.next&dir=desc#jm-tasks', $link('tasks', 'Next run'));
    }

    public function testTheCommandsSectionIsAbsentWithoutCommandRecording(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['commands' => ['enabled' => false]] + $this->recording()['recording']], 'messenger' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertSame(['jm-messages'], $crawler->filter('.jm-screen > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
    }

    public function testTheMessagesSectionFollowsMessenger(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame(['jm-commands'], $crawler->filter('.jm-screen > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));

        self::ensureKernelShutdown();
        $client = static::createClient(['jmonitor' => $this->recording(), 'messenger' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame(['jm-messages', 'jm-commands'], $crawler->filter('.jm-screen > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['Overview', 'Application', 'Stack'], $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));
    }

    public function testTheNavigationIsTheSameWithTheQueuesCounted(): void
    {
        $counting = ['stack' => ['end_of_life' => false, 'symfony' => ['flex' => false, 'messenger' => true]]];
        $client = static::createClient(['jmonitor' => $this->recording() + $counting, 'messenger' => true]);
        $spaces = ['Overview', 'Application', 'Stack'];
        $tabs = ['Requests', 'Queries', 'Cache & HTTP', 'Exceptions', 'Background'];

        $home = $client->request('GET', '/jmonitor/requests');
        static::assertResponseIsSuccessful();
        static::assertSame($spaces, $home->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame($tabs, $home->filter('.jm-header .jm-subnav__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('Requests', $home->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());

        $background = $client->request('GET', '/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame($spaces, $background->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame($tabs, $background->filter('.jm-header .jm-subnav__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('Application', $background->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('Background', $background->filter('.jm-header .jm-subnav__item[aria-current="page"]')->text());
    }

    public function testTheMessagesSectionIsAbsentWithoutMessageRecording(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['messenger' => false] + $this->recording()['recording']], 'messenger' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('section#jm-messages'));
    }

    public function testTheTasksSectionListsTheDeclaredTasksBeforeAnyRun(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertSame(
            ['app:work --times=2', '@' . PurgeTask::class . '::purge', Ping::class, 'app:work'],
            $crawler->filter('section#jm-tasks tr[data-jm-task]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-task')),
        );
        $nextRuns = $crawler->filter('section#jm-tasks tr[data-jm-task]')->each(static fn(Crawler $row): string => $row->filter('td')->eq(1)->text());
        static::assertMatchesRegularExpression('/^in \d+ d$/', $nextRuns[0]);
        static::assertMatchesRegularExpression('/^in \d+ d$/', $nextRuns[1]);
        static::assertSame(['—', '—'], \array_slice($nextRuns, 2));
        static::assertSame('0', $crawler->filter('section#jm-tasks tr[data-jm-task="app:work"]')->attr('data-jm-runs'));
        static::assertStringContainsString('every 1 second', $crawler->filter('section#jm-tasks tr[data-jm-task="app:work"]')->text());
    }

    public function testARunOfADeclaredTaskLandsOnItsRow(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        static::assertSame(0, (new ApplicationTester($application))->run(
            ['command' => 'messenger:consume', 'receivers' => ['scheduler_default'], '--limit' => '1', '--time-limit' => '10'],
            ['interactive' => false],
        ));
        $crawler = self::requestUntil($client, '/jmonitor/background', 'section#jm-tasks tr[data-jm-task="app:work"][data-jm-runs="1"]');

        static::assertSame('1', $crawler->filter('section#jm-tasks tr[data-jm-task="app:work"]')->attr('data-jm-runs'));
        static::assertSame(
            ['app:work --times=2', '@' . PurgeTask::class . '::purge', Ping::class, 'app:work'],
            $crawler->filter('section#jm-tasks tr[data-jm-task]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-task')),
        );
    }

    public function testATaskDeclaredByAnAttributeIsLabelledByTheServiceMethodItCalls(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        $schedules = array_column($crawler->filter('section#jm-tasks tr[data-jm-task]')->each(
            static fn(Crawler $row): array => [(string) $row->attr('data-jm-task'), $row->filter('td')->eq(0)->text()],
        ), 1, 0);
        static::assertSame('every 1 day', $schedules['@' . PurgeTask::class . '::purge'] ?? null);
        static::assertArrayNotHasKey(ServiceCallMessage::class, $schedules);
    }

    public function testTheTasksSectionIsAbsentWithoutTheScheduler(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'messenger' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('section#jm-tasks'));
    }

    public function testTheTasksSectionIsAbsentWithoutTaskRecording(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['scheduler' => false] + $this->recording()['recording']], 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('section#jm-tasks'));
    }

    public function testRecordingOffIsToldOnceOnBackgroundEvenWithDeclaredTasks(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']], 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertSame(1, substr_count($html, 'Recording is off'));
        static::assertSame(['Recording is off'], $crawler->filter('.jm-screen > .jm-state .jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-tasks'], $crawler->filter('.jm-screen > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['jm-heading', 'jm-state jm-state--info', 'jm-part'], $crawler->filter('.jm-screen > :not(template)')->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['Background'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()));
        static::assertCount(4, $crawler->filter('section#jm-tasks tr[data-jm-task]'));
        static::assertStringNotContainsString('No command ran', $html);
        static::assertStringNotContainsString('No message was sent', $html);
    }

    /**
     * @param array{environment?: string, debug?: bool, jmonitor?: array<string, mixed>, doctrine?: bool, security?: bool, twig?: bool, messenger?: bool, scheduler?: bool} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel(
            $options['environment'] ?? 'test',
            $options['debug'] ?? true,
            $options['jmonitor'] ?? [],
            $options['doctrine'] ?? true,
            $options['security'] ?? false,
            $options['twig'] ?? true,
            withMessenger: $options['messenger'] ?? false,
            withScheduler: $options['scheduler'] ?? false,
        );
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }

    /**
     * @return array{KernelBrowser, Crawler} the page once 3 messages are handled, the task app:work ran once and so did its command
     */
    private function backgroundWithAMessageATaskAndACommand(): array
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        $client->request('GET', '/dispatch');
        static::assertResponseIsSuccessful();
        static::assertSame(0, (new ApplicationTester($application))->run(
            ['command' => 'messenger:consume', 'receivers' => ['async'], '--limit' => '3', '--time-limit' => '10'],
            ['interactive' => false],
        ));
        static::assertSame(0, (new ApplicationTester($application))->run(
            ['command' => 'messenger:consume', 'receivers' => ['scheduler_default'], '--limit' => '1', '--time-limit' => '10'],
            ['interactive' => false],
        ));
        self::requestUntil($client, '/jmonitor/background', 'section#jm-messages tr[data-jm-message][data-jm-sent="3"][data-jm-handled="3"]');
        self::requestUntil($client, '/jmonitor/background', 'section#jm-tasks tr[data-jm-task="app:work"][data-jm-runs="1"]');
        $crawler = self::requestUntil($client, '/jmonitor/background', 'section#jm-commands tr[data-jm-command="app:work"][data-jm-runs="1"]');

        return [$client, $crawler];
    }

    /**
     * @return list<string> each element of the screen that is a block of the Overview, named by its class
     */
    private static function blocksOf(Crawler $crawler): array
    {
        $blocks = ['jm-heading', 'jm-status', 'jm-server', 'jm-lead', 'jm-state', 'jm-checks', 'jm-columns'];

        return array_values(array_filter($crawler->filter('.jm-screen > *')->each(
            static fn(Crawler $element): string => array_values(array_intersect($blocks, explode(' ', (string) $element->attr('class'))))[0] ?? '',
        ), static fn(string $block): bool => $block !== ''));
    }

    /**
     * @return list<array{string, string, string}> the class, the count and the title of each pill
     */
    private static function pills(Crawler $slot): array
    {
        return $slot->filter('.jm-nav__badge')->each(static fn(Crawler $pill): array => [
            (string) $pill->attr('class'),
            (string) $pill->getNode(0)?->firstChild?->textContent,
            (string) $pill->attr('title'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function recording(): array
    {
        return ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]];
    }
}
