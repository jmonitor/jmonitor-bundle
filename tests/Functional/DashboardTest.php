<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Storage\StorageTablesInterface;
use Jmonitor\JmonitorBundle\Storage\TableUsage;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use Symfony\Component\HttpKernel\CacheClearer\Psr6CacheClearer;
use Doctrine\DBAL\Connection;
use Jmonitor\JmonitorBundle\Aggregation\Aggregate;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRegistry;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Message\Ping;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\PurgeTask;
use Composer\InstalledVersions;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestClock;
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
        static::assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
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
        static::assertSame('SAMEORIGIN', $client->getResponse()->headers->get('X-Frame-Options'));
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
        $overview = $client->request('GET', '/jmonitor/_fragment?cards=1');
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
        $crawler = $client->request('GET', '/jmonitor/');
        $html = (string) $client->getResponse()->getContent();

        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertStringContainsString('jmonitor.css?v=', $html);
        static::assertCount(0, $crawler->filter('.jm-nav'));
        static::assertSame('/jmonitor/?period=24h', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('/jmonitor/_fragment', $crawler->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/jmonitor/', $crawler->filter('a.jm-brand')->attr('href'));
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertSame('jm-visually-hidden', $crawler->filter('.jm-screen > h1')->attr('class'));
        static::assertCount(0, $crawler->filter('.jm-heading'), 'no pill, no sentence');
        static::assertCount(0, $crawler->filter('[data-jm-figure]'), 'the cards arrive after the page');
        static::assertSame('true', $crawler->filter('.jm-digests[data-jm-awaited]')->attr('aria-busy'));
        static::assertSame('Requests Reading… Requests', $crawler->filter('.jm-digest--requests.jm-digest--awaited')->text());
        static::assertSame('/jmonitor/requests?period=1h', $crawler->filter('.jm-digest--awaited a#jm-digest-requests-open')->attr('href'));
        static::assertSame('/jmonitor/?period=1h&rest=1', $crawler->filter('a[data-jm-rest]')->attr('href'));
        static::assertSame('', $crawler->filter('[data-jm-slot="alerts"]')->html(), 'the counters arrive with the cards');

        $cards = self::requestUntil($client, '/jmonitor/_fragment?cards=1', '.jm-digest [data-jm-figure="Requests"][data-jm-value="3"]');

        static::assertCount(0, $cards->filter('[data-jm-awaited], a[data-jm-rest]'));

        $same = $client->request('GET', '/jmonitor/overview');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $same->filter('title')->text());
        static::assertSame($crawler->filter('h1')->text(), $same->filter('h1')->text());
        static::assertSame('/jmonitor/_fragment/overview', $same->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));

        $fragment = $client->request('GET', '/jmonitor/_fragment');

        static::assertResponseIsSuccessful();
        static::assertStringNotContainsString('<html', (string) $client->getResponse()->getContent());
        static::assertCount(1, $fragment->filter('.jm-screen > template[data-jm-slot-content="drawer"]'));
        static::assertSame('3', $fragment->filter('.jm-digest [data-jm-figure="Requests"]')->attr('data-jm-value'));
    }

    public function testAFreshInstallShowsACardPerScreenWithItsFiguresAtZero(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $awaited = $client->request('GET', '/jmonitor/')->filter('.jm-digests > .jm-digest--awaited');
        $crawler = $client->request('GET', '/jmonitor/?rest=1');

        static::assertResponseIsSuccessful();
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertSame(['jm-stack', 'jm-digests', 'jm-absent'], self::blocksOf($crawler));
        static::assertSame(['Requests 0', 'Queries 0', 'Exceptions 0'], $crawler->filter('.jm-digest--curve .jm-digest__figure')->each(static fn(Crawler $figure): string => $figure->text()));
        static::assertSame(['Nothing recorded', 'Nothing recorded', 'No exception', 'Nothing recorded', 'Nothing recorded'], $crawler->filter('.jm-digest__none')->each(static fn(Crawler $none): string => $none->text()));
        static::assertCount(0, $crawler->filter('.jm-state, .jm-guide'));
        static::assertCount(0, $crawler->filter('.jm-digests table'));
        static::assertSame([['app.derived', '0 reads'], ['app.plain', '0 reads'], ['app.tagged', '0 reads']], $crawler->filter('.jm-digest--cache .jm-face__item')->each(static fn(Crawler $pool): array => [$pool->filter('.jm-face__pool')->text(), $pool->filter('.jm-face__detail')->text()]), 'the pools are known before any read');
        $all = $crawler->filter('.jm-digests > .jm-digest');
        $titles = static fn(Crawler $cards): array => $cards->each(static fn(Crawler $card): array => [$card->attr('aria-label'), $card->filter('h2')->each(static fn(Crawler $title): string => $title->text())]);
        static::assertSame([[null, ['Requests']], [null, ['Queries']], [null, ['Exceptions']], [null, ['Cache']], [null, ['HTTP calls']], ['Background', ['Commands']]], $titles($all));
        static::assertSame($titles($all), $titles($awaited), 'the page frames the cards it awaits');
        $faces = static fn(Crawler $cards): array => $cards->each(static fn(Crawler $card): array => [$card->attr('data-jm-face'), $card->attr('data-jm-parts'), $card->filter('.jm-digest__part')->each(static fn(Crawler $part): ?string => $part->attr('data-jm-face'))]);
        static::assertSame([[null, null, []], [null, null, []], [null, null, []], ['gauges', null, []], ['tiles', null, []], [null, '1', ['lines']]], $faces($all));
        static::assertSame($faces($all), $faces($awaited), 'with the face each will have');
        static::assertSame(['2', ''], [$crawler->filter('.jm-digests')->attr('data-jm-far'), $crawler->filter('.jm-digests')->attr('data-jm-short')]);
        static::assertSame(['2', ''], [$awaited->closest('.jm-digests')?->attr('data-jm-far'), $awaited->closest('.jm-digests')?->attr('data-jm-short')]);
        $cards = $all;
        static::assertSame(
            ['/jmonitor/requests?period=1h', '/jmonitor/queries?period=1h', '/jmonitor/exceptions?period=1h', '/jmonitor/cache?period=1h', '/jmonitor/http?period=1h', '/jmonitor/background?period=1h#jm-commands'],
            $cards->each(static fn(Crawler $card): string => (string) $card->filter('a.jm-digest__open')->attr('href')),
        );
        static::assertSame(['ok'], array_values(array_unique($cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-verdict')))));
        static::assertCount(0, $cards->filter('.jm-card__dot'), 'a healthy card has no dot');
        static::assertCount(0, $cards->filter('.jm-digest__value:not(.jm-digest__value--zero)'), 'every figure is at zero or without a value');
        static::assertSame(['Preferences', 'Configuration file'], $crawler->filter('.jm-toolbar #jm-drawer h3')->each(static fn(Crawler $h3): string => $h3->text()));
        static::assertSame(['Server', 'Stack'], $crawler->filter('.jm-stack > section > .jm-card__head > h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertSame(['system', 'php', 'symfony'], $crawler->filter('.jm-stack [data-jm-component]')->each(static fn(Crawler $component): string => (string) $component->attr('data-jm-component')));
        static::assertSame(['/jmonitor/stack/system?period=1h', '/jmonitor/stack/php?period=1h', '/jmonitor/stack/symfony?period=1h'], $crawler->filter('.jm-stack a[data-jm-modal]')->each(static fn(Crawler $link): string => (string) $link->attr('href')));
        $version = $crawler->filter('header .jm-brand + .jm-version > a#jm-version-open');
        static::assertSame(['/jmonitor/jmonitor?period=1h', '/jmonitor/_fragment/jmonitor?period=1h'], [$version->attr('href'), $version->attr('data-jm-modal')]);
        static::assertSame(InstalledVersions::getPrettyVersion('jmonitor/jmonitor-bundle'), $version->filter('.jm-version__name')->text());
        static::assertSame(
            ['Recording', 'Kept for', 'Storage', 'Slow request', 'Slow query', 'N+1', 'Permission', 'Ignored checks'],
            $crawler->filter('#jm-drawer .jm-drawer__name')->each(static fn(Crawler $label): string => $label->text()),
        );
        static::assertSame('jmonitor.dashboard.permission', $crawler->filter('#jm-drawer [data-jm-setting="Permission"] .jm-drawer__key')->text());

        self::ensureKernelShutdown();
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);
        $crawler = $client->request('GET', '/jmonitor/');

        static::assertSame(['jm-digests', 'jm-absent'], self::blocksOf($crawler));
        static::assertCount(1, $crawler->filter('.jm-digests[data-jm-awaited]'));
        static::assertSame(['Preferences', 'Configuration file'], $crawler->filter('.jm-toolbar #jm-drawer h3')->each(static fn(Crawler $h3): string => $h3->text()));
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $recording
     * @param list<string>         $absent
     */
    #[DataProvider('absentCards')]
    public function testACardTheApplicationCannotHaveIsMentionedUnlessItIsTurnedOff(array $options, array $recording, array $absent, ?string $mention): void
    {
        $client = static::createClient($options + ['jmonitor' => ['recording' => $recording + $this->recording()['recording'], 'stack' => false]]);

        foreach (['/jmonitor/', '/jmonitor/?rest=1', '/jmonitor/_fragment'] as $url) {
            $crawler = $client->request('GET', $url);

            static::assertResponseIsSuccessful();
            $titles = $crawler->filter('.jm-digests > .jm-digest')->each(static fn(Crawler $card): string => $card->attr('aria-label') ?? $card->filter('h2')->text());
            static::assertSame(array_values(array_diff(['Requests', 'Queries', 'Exceptions', 'Users', 'Cache', 'HTTP calls', 'Background'], $absent)), $titles, $url);
            static::assertSame($mention === null ? [] : [$mention], $crawler->filter('.jm-digests ~ p.jm-absent')->each(static fn(Crawler $note): string => $note->text()), $url);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>, ?string}> */
    public static function absentCards(): iterable
    {
        $http = 'HTTP calls (HTTP client not enabled)';
        $users = 'Users (SecurityBundle not enabled)';

        yield 'nothing missing' => [['security' => true], [], [], null];
        yield 'neither' => [['http_client' => false], [], ['HTTP calls', 'Users'], 'Not detected: ' . $http . ', ' . $users];
        yield 'no HTTP client' => [['security' => true, 'http_client' => false], [], ['HTTP calls'], 'Not detected: ' . $http];
        yield 'turned off and missing' => [['http_client' => false], ['http_client' => false, 'users' => false], ['HTTP calls', 'Users'], null];
        yield 'turned off' => [['security' => true], ['http_client' => false, 'users' => false, 'cache' => false, 'exceptions' => false, 'sql' => false], ['Queries', 'Exceptions', 'HTTP calls', 'Users', 'Cache'], null];
        yield 'no background work, its queues still counted' => [['security' => true, 'messenger' => true], ['messenger' => false, 'scheduler' => false, 'commands' => false], ['Background'], null];
        yield 'the commands alone' => [['security' => true, 'messenger' => true], ['messenger' => false, 'scheduler' => false], [], null];
    }

    public function testWithoutStorageTheOverviewStillShowsTheStack(): void
    {
        $client = static::createClient(['doctrine' => false]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertSame(['No storage configured'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-stack', 'jm-state'], self::blocksOf($crawler), 'the stack stays above the cause');
        static::assertSame(['Preferences', 'Configuration file'], $crawler->filter('.jm-toolbar #jm-drawer h3')->each(static fn(Crawler $h3): string => $h3->text()));
        static::assertGreaterThan(0, $crawler->filter('.jm-stack .jm-pill[data-jm-component]')->count());
        static::assertSame([1, 0], [$crawler->filter('header span.jm-version__badge')->count(), $crawler->filter('#jm-version-open')->count()], 'the version opens nothing without tables to show');
        static::assertSame('none', $crawler->filter('#jm-drawer [data-jm-setting="Storage"] .jm-drawer__value')->text());
        static::assertCount(0, $crawler->filter('.jm-lead, .jm-guide'));
    }

    public function testRequestsShowsItsSectionsThenItsTableBesideItsSettings(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
            static::assertResponseIsSuccessful();
        }
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"][data-jm-requests="3"]');
        $modal = $crawler->filter('#jm-modal[open]');

        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Overview', $crawler->filter('#jm-main h1')->text());
        static::assertSame(['jm-modal__head', 'jm-modal__body jm-modal__body--split'], $modal->filter('[data-jm-modal-content]')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['jm-modal__aside', 'jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertStringContainsString('jm-modal__frame--wide', (string) $modal->filter('[data-jm-modal-content]')->attr('class'));
        static::assertSame(['Requests', 'last hour'], [$modal->filter('h2#jm-modal-title')->text(), $modal->filter('.jm-modal__period')->text()]);
        static::assertCount(0, $modal->filter('h1, .jm-tile, .jm-mchecks, .jm-mtotals, [data-jm-check], .jm-panel__footnote'));

        $aside = $modal->filter('.jm-modal__aside > section');
        static::assertSame(['jm-detail-requests-config'], $aside->each(static fn(Crawler $card): string => (string) $card->attr('id')));
        static::assertSame(
            [['slow_threshold', '1.0 s'], ['slow_routes', 'none'], ['ignore_routes', 'none']],
            $aside->filter('[data-jm-figure]')->each(static fn(Crawler $figure): array => [(string) $figure->attr('data-jm-figure'), (string) $figure->attr('data-jm-value')]),
        );

        $main = $modal->filter('.jm-modal__main');
        static::assertSame(['Traffic', 'Responses', 'Response time'], $main->filter('h3.jm-dheading')->each(static fn(Crawler $heading): string => $heading->text()));
        static::assertSame(
            ['jm-plot-requests-traffic', 'jm-plot-requests-responses', 'jm-plot-requests-time'],
            $main->filter('figure.jm-plot')->each(static fn(Crawler $plot): string => (string) $plot->attr('id')),
        );
        static::assertSame('3', $main->filter('#jm-detail-requests-traffic [data-jm-figure="Requests"]')->attr('data-jm-value'));
        static::assertSame(
            [['2xx', '3'], ['3xx', '0'], ['4xx', '0'], ['5xx', '0']],
            $main->filter('#jm-detail-requests-responses .jm-slist [data-jm-figure]')->each(static fn(Crawler $line): array => [(string) $line->attr('data-jm-figure'), (string) $line->attr('data-jm-value')]),
        );
        static::assertSame(['Success rate', "100\u{00A0}%"], [$main->filter('.jm-dgauge')->attr('data-jm-figure'), $main->filter('.jm-dgauge')->attr('data-jm-value')]);
        $slow = $main->filter('#jm-detail-requests-time [data-jm-figure="Slow requests"]');
        static::assertSame(['0', '1.0 s or more.'], [$slow->attr('data-jm-value'), $slow->attr('title')]);
        static::assertGreaterThan(0, $main->filter('#jm-plot-requests-responses rect.jm-plot__bar--2xx')->count());
        static::assertGreaterThan(0, $main->filter('#jm-detail-requests-distribution rect.jm-histo__bar')->count());
        static::assertCount(1, $main->filter('#jm-detail-requests-average .jm-dbar'));
        static::assertCount(0, $main->filter('.jm-dheading .jm-tag, .jm-slist .jm-tag'));

        $table = $modal->filter('.jm-modal__main > #jm-routes-wrap');
        static::assertSame('Routes', $table->filter('.jm-card__head > h3')->text());
        static::assertSame(
            ['Route', 'Requests', 'Status', 'Total time', 'Avg', 'p95', 'Where the average goes PHP SQL HTTP', 'Problems'],
            $table->filter('thead th')->each(static fn(Crawler $th): string => trim(str_replace(['↕', '↓', '↑'], '', $th->text()))),
        );
        static::assertSame('2xx 3, 3xx 0, 4xx 0, 5xx 0', $table->filter('tr[data-jm-route="GET app_hello"] .jm-split--status')->attr('title'));
        static::assertSame('Requests × average.', $table->filter('thead th')->eq(3)->attr('title'));
        static::assertSame(
            ['/jmonitor/requests?period=1h&sort=avg&dir=asc', '/jmonitor/_fragment/requests?period=1h&sort=avg&dir=asc', 'jm-routes-sort-avg'],
            [$table->filter('th.is-sorted a.jm-sort')->attr('href'), $table->filter('th.is-sorted a.jm-sort')->attr('data-jm-modal'), $table->filter('th.is-sorted a.jm-sort')->attr('id')],
        );
    }

    public function testAKeyOfTheResponsesHidesAFamilyAndTheLinksOfTheModalKeepItHidden(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_boom"][data-jm-requests="1"]');
        $bars = static fn(Crawler $page): array => $page->filter('#jm-plot-requests-responses rect.jm-plot__bar')->each(static fn(Crawler $bar): string => (string) $bar->attr('class'));
        $keys = static fn(Crawler $page): array => $page->filter('#jm-plot-requests-responses a.jm-plot__toggle')->each(static fn(Crawler $key): array => [(string) $key->attr('id'), urldecode((string) $key->attr('href')), urldecode((string) $key->attr('data-jm-modal')), $key->text()]);

        static::assertSame(['jm-plot__bar jm-plot__bar--2xx', 'jm-plot__bar jm-plot__bar--5xx'], $bars($crawler));
        static::assertSame([
            ['jm-plot-requests-responses-2xx', '/jmonitor/requests?period=1h&hide=2xx', '/jmonitor/_fragment/requests?period=1h&hide=2xx', 'Hide 2xx'],
            ['jm-plot-requests-responses-3xx', '/jmonitor/requests?period=1h&hide=3xx', '/jmonitor/_fragment/requests?period=1h&hide=3xx', 'Hide 3xx'],
            ['jm-plot-requests-responses-4xx', '/jmonitor/requests?period=1h&hide=4xx', '/jmonitor/_fragment/requests?period=1h&hide=4xx', 'Hide 4xx'],
            ['jm-plot-requests-responses-5xx', '/jmonitor/requests?period=1h&hide=5xx', '/jmonitor/_fragment/requests?period=1h&hide=5xx', 'Hide 5xx'],
        ], $keys($crawler));

        foreach (['/jmonitor/requests?hide=5xx,2xx,other', '/jmonitor/_fragment/requests?hide=5xx,2xx,other'] as $address) {
            $hidden = $client->request('GET', $address);

            static::assertResponseIsSuccessful();
            static::assertSame([], $bars($hidden), $address);
            static::assertSame([
                ['jm-plot-requests-responses-2xx', '/jmonitor/requests?period=1h&hide=5xx', '/jmonitor/_fragment/requests?period=1h&hide=5xx', 'Show 2xx'],
                ['jm-plot-requests-responses-3xx', '/jmonitor/requests?period=1h&hide=2xx,3xx,5xx', '/jmonitor/_fragment/requests?period=1h&hide=2xx,3xx,5xx', 'Hide 3xx'],
                ['jm-plot-requests-responses-4xx', '/jmonitor/requests?period=1h&hide=2xx,4xx,5xx', '/jmonitor/_fragment/requests?period=1h&hide=2xx,4xx,5xx', 'Hide 4xx'],
                ['jm-plot-requests-responses-5xx', '/jmonitor/requests?period=1h&hide=2xx', '/jmonitor/_fragment/requests?period=1h&hide=2xx', 'Show 5xx'],
            ], $keys($hidden), $address);
            static::assertSame('/jmonitor/_fragment/requests?period=1h&hide=2xx,5xx', urldecode((string) $hidden->filter('[data-jm-modal-content]')->attr('data-jm-fragment-url')), 'a refresh keeps the families hidden');
            static::assertSame('/jmonitor/requests?period=1h&sort=avg&dir=desc&hide=2xx,5xx', urldecode((string) $hidden->filter('#jm-routes-sort-avg')->attr('href')));
            static::assertSame('/jmonitor/requests?period=1h&sort=problems&dir=desc&hide=2xx,5xx#jm-routes-wrap', urldecode((string) $hidden->filter('[data-jm-check="requests.server_errors"] a')->attr('href')));
            static::assertSame(['1', '1'], [$hidden->filter('.jm-slist [data-jm-figure="2xx"]')->attr('data-jm-value'), $hidden->filter('.jm-slist [data-jm-figure="5xx"]')->attr('data-jm-value')], 'the counts beside the plot stay');
        }

        $client->request('GET', '/jmonitor/requests?hide[]=2xx');
        static::assertResponseIsSuccessful();
        static::assertSame(['jm-plot__bar jm-plot__bar--2xx', 'jm-plot__bar jm-plot__bar--5xx'], $bars($client->getCrawler()), 'an array in place of the families hides none');
    }

    public function testTheOverviewReadsFromItsTitleToItsCards(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
            static::assertResponseIsSuccessful();
        }
        $crawler = self::requestUntil($client, '/jmonitor/overview?rest=1', '.jm-digest [data-jm-figure="Requests"][data-jm-value="3"]');

        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame(['jm-digests', 'jm-absent'], self::blocksOf($crawler));
        static::assertCount(1, $crawler->filter('h1'));
        static::assertCount(0, $crawler->filter('.jm-heading, .jm-heading__text'));
        static::assertSame('Overview', $crawler->filter('.jm-screen--wide > h1.jm-visually-hidden')->text());

        $requests = $crawler->filter('section.jm-digest--requests');
        static::assertSame('/jmonitor/requests?period=1h', $requests->filter('a#jm-digest-requests-open')->attr('href'));
        static::assertSame('Requests', $requests->filter('.jm-digest__head > h2')->text());
        static::assertSame('Requests 3', $crawler->filter('.jm-digest--curve .jm-digest__figure')->first()->text());
        static::assertCount(1, $requests->filter('.jm-digest__group > .jm-curve > svg.jm-sparkline'));
        static::assertSame(['app_hello'], $requests->filter('tbody .jm-digest__name')->each(static fn(Crawler $name): string => $name->text()));
        static::assertCount(0, $crawler->filter('.jm-lead, .jm-checks, .jm-table, .jm-guide, .jm-split, .jm-bar, .jm-digest__table a, .jm-digest__line a'));
        static::assertCount(0, $crawler->filter('.jm-nav'));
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
        $title = static fn(Crawler $crawler): ?string => $crawler->filter('template[data-jm-slot-content="version"] a#jm-version-open')->attr('title');
        $installed = [];
        foreach (['jmonitor/jmonitor-bundle', 'jmonitor/collector'] as $package) {
            $installed[$package] = InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) ?? 'unknown' : 'unknown';
        }
        $released = array_keys(array_filter($installed, static fn(string $version): bool => preg_match('/^v?\d+\.\d+\.\d+$/', $version) === 1));

        $client->request('GET', '/jmonitor/');
        $cards = $client->request('GET', '/jmonitor/_fragment?cards=1');

        static::assertSame([], FakeReleaseSource::journal($journal));
        static::assertSame('JMonitor details', $title($cards), 'no update is known before a refresh');

        $client->request('GET', '/jmonitor/_fragment');
        $refresh = $client->request('GET', '/jmonitor/_fragment');

        static::assertContains('jmonitor/collector', $released, 'the collector is a released dependency: without one, the refresh has nothing to ask');
        static::assertSame($released, FakeReleaseSource::journal($journal), 'only a released version is compared, and its release is kept');
        static::assertSame('JMonitor details · ' . ($released[0] === 'jmonitor/collector' ? 'collector ' : '') . '9.9.9 available', $title($refresh));

        $modal = $client->request('GET', '/jmonitor/jmonitor');

        static::assertContains('https://github.com/jmonitor/collector/releases/tag/v9.9.9', $modal->filter('#jm-modal a.jm-tag')->each(static fn(Crawler $mark): string => (string) $mark->attr('href')));
        static::assertSame($released, FakeReleaseSource::journal($journal), 'a page shows what the refresh put in the cache');
    }

    public function testDeletingAllDataAsksFirstThenLeavesOnlyTheVersionOfTheSchema(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording() + ['stack' => false]]);
        $client->request('GET', '/hello/world');
        self::requestUntil($client, '/jmonitor/requests', '[data-jm-figure="Requests"][data-jm-value="1"]');

        $modal = $client->request('GET', '/jmonitor/jmonitor');

        static::assertResponseIsSuccessful();
        static::assertSame('jmonitor', $modal->filter('#jm-modal[open] [data-jm-modal-content]')->attr('data-jm-modal-content'));
        static::assertSame(['jmonitor_aggregates', 'jmonitor_keys'], $modal->filter('#jm-modal table tbody th')->each(static fn(Crawler $cell): string => $cell->text()));
        $toggle = $modal->filter('#jm-modal button#jm-modal-action-delete');
        static::assertSame(['button', 'jm-modal-confirm-delete'], [$toggle->attr('type'), $toggle->attr('popovertarget')]);
        $confirm = $modal->filter('#jm-modal-confirm-delete[popover]');
        static::assertSame('The metrics recorded so far are lost. The database keeps the room they take on disk.', $confirm->filter('.jm-confirm__text')->text(), 'SQLite keeps the room of a table it empties');
        static::assertSame('/jmonitor/_action/jmonitor', $confirm->filter('form')->attr('action'));
        static::assertGreaterThan(1, (int) str_replace(',', '', (string) $modal->filter('#jm-modal [data-jm-figure="Rows"]')->attr('data-jm-value')));

        // The flush at the end of the request that deletes is then always due.
        TestClock::advance(1);
        $client->request('POST', '/jmonitor/_action/jmonitor', ['action' => 'delete'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        static::assertResponseRedirects('/jmonitor/jmonitor');
        static::assertSame('SAMEORIGIN', $client->getResponse()->headers->get('X-Frame-Options'));
        $tables = $client->getContainer()->get(StorageTablesInterface::class);
        \assert($tables instanceof StorageTablesInterface);
        static::assertSame([0, 1], array_map(static fn(TableUsage $table): int => $table->rows, $tables->usage()));
    }

    public function testBackgroundHasOneCardForTheTasksOneForTheMessagesAndOneForTheCommands(): void
    {
        [$client] = $this->backgroundWithAMessageATaskAndACommand();

        $crawler = $client->request('GET', '/jmonitor/overview?rest=1');
        $row = $crawler->filter('.jm-digests > .jm-digest--background');

        static::assertSame(['group', 'Background', '3'], [$row->attr('role'), $row->attr('aria-label'), $row->attr('data-jm-parts')]);
        static::assertCount(0, $row->filter('.jm-digest__figures, table'));
        $cards = $row->filter('section.jm-card.jm-digest__part');
        static::assertSame(['Scheduled tasks', 'Messages', 'Commands'], $cards->each(static fn(Crawler $card): string => $card->filter('.jm-digest__head > h2')->text()));
        static::assertSame(['next', 'lines', 'lines'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-face')));
        static::assertSame(['', 'Top by runs', 'Top by last run'], $cards->each(static fn(Crawler $card): string => implode(',', $card->filter('.jm-digest__top')->each(static fn(Crawler $top): string => $top->text()))), 'nothing failed, so each card says the figure its face shows; the tasks follow their next run');
        static::assertSame(['app:work', 'Ping', 'app:work'], $cards->each(static fn(Crawler $card): string => $card->filter('.jm-face__name')->first()->text()));
        static::assertSame(Ping::class, $cards->eq(1)->filter('.jm-face__name')->attr('title'), 'a class is whole on hover');
        static::assertSame(['3', 'handled'], [$cards->eq(1)->filter('.jm-face__total')->text(), trim(str_replace('3', '', $cards->eq(1)->filter('.jm-face__figure')->text()))]);
        static::assertCount(1, $cards->eq(0)->filter('.jm-face__lead time[data-jm-at]'), 'a task that ran tells when it runs next');
        static::assertSame(
            ['/jmonitor/background?period=1h#jm-tasks', '/jmonitor/background?period=1h#jm-messages', '/jmonitor/background?period=1h#jm-commands'],
            $cards->each(static fn(Crawler $card): string => (string) $card->filter('a.jm-digest__open')->attr('href')),
        );
        static::assertSame(['/jmonitor/_fragment/background?period=1h'], array_values(array_unique($cards->each(static fn(Crawler $card): string => (string) $card->filter('a.jm-digest__open')->attr('data-jm-modal')))));
        static::assertSame('Requests 1', $crawler->filter('.jm-digest--curve .jm-digest__figure')->first()->text());

        $sorted = $client->request('GET', '/jmonitor/_fragment?cards=1&sorts[background-messages]=runs.asc&sorts[background-commands]=runs.asc')->filter('.jm-digest--background .jm-digest__part');
        static::assertSame(['', 'Bottom by runs', 'Bottom by runs'], $sorted->each(static fn(Crawler $card): string => implode(',', $card->filter('.jm-digest__top')->each(static fn(Crawler $top): string => $top->text()))), 'each card has a sort of its own');
    }

    public function testAServerErrorRaisesItsCheckAndTagsItsRoute(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/boom');
            static::assertResponseStatusCodeSame(500);
        }
        $crawler = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_boom"][data-jm-requests="2"]');
        $modal = $crawler->filter('#jm-modal[open]');

        static::assertSame('2', $modal->filter('#jm-detail-requests-traffic [data-jm-figure="Requests"]')->attr('data-jm-value'));
        static::assertSame(['2', 'jm-tag jm-tag--bad'], [$modal->filter('.jm-slist [data-jm-figure="5xx"]')->attr('data-jm-value'), $modal->filter('.jm-slist [data-jm-figure="5xx"] .jm-tag')->attr('class')]);
        static::assertSame(['Traffic', 'Responses Critical', 'Response time'], $modal->filter('h3.jm-dheading')->each(static fn(Crawler $heading): string => $heading->text()));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--bad'));
        $check = $modal->filter('.jm-mchecks [data-jm-check]');
        static::assertSame([['requests.server_errors', 'bad', 'Critical 2 server errors requests.server_errors']], $check->each(static fn(Crawler $line): array => [(string) $line->attr('data-jm-check'), (string) $line->attr('data-jm-severity'), $line->text()]));
        static::assertSame(['1 critical'], $modal->filter('.jm-mchecks__count')->each(static fn(Crawler $count): string => $count->text()));
        static::assertSame('/jmonitor/requests?period=1h&sort=problems&dir=desc#jm-routes-wrap', $check->filter('a')->attr('href'));
        $tag = $modal->filter('tr[data-jm-route="GET app_boom"] .jm-tag--bad');
        static::assertSame(['2 × 5xx'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/exceptions?period=1h', '/jmonitor/_fragment/exceptions?period=1h'], [$tag->nodeName(), $tag->attr('href'), $tag->attr('data-jm-modal')]);
        static::assertMatchesRegularExpression('/^jm-routes-[0-9a-f]{16}-tag-exceptions$/', (string) $tag->attr('id'));

        $sorted = $client->click($check->filter('a')->link());
        static::assertResponseIsSuccessful();
        static::assertSame('descending', $sorted->filter('#jm-routes-wrap th.is-sorted')->attr('aria-sort'));
        static::assertSame('Problems', trim(str_replace(['↕', '↓', '↑'], '', $sorted->filter('#jm-routes-wrap th.is-sorted')->text())));
        static::assertCount(1, $crawler->filter('#jm-main .jm-digest--requests.jm-digest--awaited'), 'the card behind arrives after the page');
        static::assertCount(1, $client->request('GET', '/jmonitor/_fragment?cards=1')->filter('.jm-digest--requests[data-jm-verdict="bad"]'), 'the card tells the same');
    }

    public function testACheckOfRequestsOnlyShowsInItsOwnModal(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        self::requestUntil($client, '/jmonitor/requests', '#jm-modal [data-jm-check="requests.server_errors"]');

        foreach (['/jmonitor/exceptions', '/jmonitor/_fragment/exceptions', '/jmonitor/cache'] as $uri) {
            $crawler = $client->request('GET', $uri);
            static::assertResponseIsSuccessful($uri);

            static::assertCount(0, $crawler->filter('[data-jm-check], .jm-mchecks'), $uri);
            static::assertCount(1, $crawler->filter('.jm-modal__head .jm-card__dot--ok'), $uri);
        }

        $alert = $client->request('GET', '/jmonitor/cache?rest=1')->filter('.jm-header [data-jm-alert="requests.server_errors"]');
        static::assertSame(['1 server error', 'Requests'], [$alert->filter('.jm-raised__headline')->text(), $alert->filter('.jm-raised__source')->text()]);
        static::assertSame(['/jmonitor/requests?period=1h&sort=problems&dir=desc', '/jmonitor/_fragment/requests?period=1h&sort=problems&dir=desc'], [$alert->attr('href'), $alert->attr('data-jm-modal')]);
    }

    public function testTheModalOfRequestsKeepsItsEmptyState(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame('empty', $modal->filter('[data-jm-modal-content]')->attr('data-jm-state'));
        static::assertSame('Requests', $modal->filter('h2#jm-modal-title')->text());
        static::assertStringContainsString('Waiting for traffic', $modal->filter('.jm-modal__main > .jm-state')->text());
        static::assertCount(0, $modal->filter('.jm-modal__aside, .jm-modal__body--split, .jm-mchecks, table'));
        static::assertCount(1, $crawler->filter('h1'));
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

    public function testTheSortLinksStayInTheModalAndThePeriodIsChosenOnThePage(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/jmonitor/requests?period=6h&sort=avg&dir=asc', 'tr[data-jm-route="GET app_hello"]');

        static::assertSame('/jmonitor/requests?period=6h&sort=avg&dir=desc', $crawler->filter('th.is-sorted a.jm-sort')->attr('href'));
        static::assertSame('ascending', $crawler->filter('th.is-sorted')->attr('aria-sort'));
        static::assertSame('/jmonitor/_fragment/requests?period=6h&sort=avg&dir=desc', $crawler->filter('th.is-sorted a.jm-sort')->attr('data-jm-modal'));
        static::assertSame('/jmonitor/?period=24h', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('last 6 hours', $crawler->filter('#jm-modal .jm-modal__period')->text());
        static::assertSame('/jmonitor/?period=6h', $crawler->filter('#jm-modal a[data-jm-modal-close]')->attr('href'));
        static::assertCount(0, $crawler->filter('tr[data-jm-route="GET app_hello"] td')->eq(5)->filter('.jm-split__text'));
        static::assertMatchesRegularExpression('/^PHP \S+ m?s, SQL 0 ms, HTTP out 0 ms$/', $crawler->filter('tr[data-jm-route="GET app_hello"] td')->eq(5)->filter('.jm-visually-hidden')->text());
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
        static::assertSame('Queries', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());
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
        static::assertStringStartsWith('Problems', trim($crawler->filter('th.is-sorted')->text()), 'a removed sort is the default one, which the repeated query raises');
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
        static::assertSame('ready', $crawler->filter('#jm-modal[open] [data-jm-modal-content]')->attr('data-jm-state'));
        static::assertSame('Queries', $crawler->filter('#jm-modal-title')->text());
        static::assertStringContainsString('demo_items', $crawler->filter('tr[data-jm-query][data-jm-executions="3"]')->text());
    }

    public function testTheQueriesScreenSaysRecordingIsOffWhenNothingIsStored(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);

        $crawler = $client->request('GET', '/jmonitor/queries');

        static::assertResponseIsSuccessful();
        static::assertSame('recording_disabled', $crawler->filter('#jm-modal[open] [data-jm-modal-content]')->attr('data-jm-state'));
        static::assertSame('Queries', $crawler->filter('#jm-modal-title')->text());
        static::assertCount(1, $crawler->filter('#jm-modal .jm-state'));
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
        static::assertNotContains('Queries', $crawler->filter('.jm-digest h2')->each(static fn(Crawler $item): string => $item->text()));

        $client->request('GET', '/jmonitor/queries');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/jmonitor/_fragment/queries');
        static::assertResponseStatusCodeSame(404);
    }

    public function testTheHeaderHoldsTheBrandAndNoTabOfTheApplication(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/requests');

        static::assertCount(0, $crawler->filter('.jm-nav'));
        static::assertSame('/jmonitor/', $crawler->filter('a.jm-brand')->attr('href'));
        static::assertSame('Requests', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());

        $fragment = $client->request('GET', '/jmonitor/_fragment/queries?period=6h');

        static::assertCount(0, $fragment->filter('template[data-jm-slot-content], h1, .jm-screen'));
        static::assertSame(['Queries', 'last 6 hours'], [$fragment->filter('h2#jm-modal-title')->text(), $fragment->filter('.jm-modal__period')->text()]);
        static::assertSame('/jmonitor/?period=6h', $fragment->filter('a[data-jm-modal-close]')->attr('href'));
    }

    public function testTheCardsListTheScreensInOrderAndEachOpensItsModal(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '#jm-main [data-jm-figure="Requests"][data-jm-value="1"]');

        $open = $crawler->filter('#jm-main .jm-digest a.jm-digest__open');
        static::assertSame(['/jmonitor/requests?period=1h', '/jmonitor/queries?period=1h', '/jmonitor/exceptions?period=1h', '/jmonitor/cache?period=1h', '/jmonitor/http?period=1h', '/jmonitor/background?period=1h#jm-commands'], $open->each(static fn(Crawler $link): string => (string) $link->attr('href')));
        static::assertSame(
            ['/jmonitor/_fragment/requests?period=1h', '/jmonitor/_fragment/queries?period=1h', '/jmonitor/_fragment/exceptions?period=1h', '/jmonitor/_fragment/cache?period=1h', '/jmonitor/_fragment/http?period=1h', '/jmonitor/_fragment/background?period=1h'],
            $open->each(static fn(Crawler $link): string => (string) $link->attr('data-jm-modal')),
        );
    }

    public function testEveryScreenOfTheApplicationOpensAsAModalOverThePage(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'security' => true, 'scheduler' => true]);

        foreach (['requests' => 'Requests', 'queries' => 'Queries', 'cache' => 'Cache', 'http' => 'HTTP', 'exceptions' => 'Exceptions', 'users' => 'Users', 'background' => 'Background'] as $path => $label) {
            $screen = $client->request('GET', '/jmonitor/' . $path, ['period' => '6h']);

            static::assertResponseIsSuccessful($path);
            static::assertSame('JMonitor — ' . $label, $screen->filter('title')->text(), $path);
            static::assertSame([$label, 'last 6 hours'], [$screen->filter('#jm-modal[open] h2#jm-modal-title')->text(), $screen->filter('#jm-modal .jm-modal__period')->text()], $path);
            static::assertSame($path, $screen->filter('#jm-modal [data-jm-modal-content]')->attr('data-jm-modal-content'), $path);
            static::assertSame(['Overview'], $screen->filter('h1')->each(static fn(Crawler $h1): string => $h1->text()), $path);
            static::assertSame(['/jmonitor/?period=6h', '/jmonitor/?period=6h'], [$screen->filter('#jm-modal')->attr('data-jm-page-url'), $screen->filter('a.jm-modal__veil')->attr('href')], $path);
            static::assertCount(0, $screen->filter('.jm-heading__text'), $path);
        }
    }

    public function testEachModalCountsItsCriticalAndWarningChecksAndEachCardTakesTheirTone(): void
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
        self::requestUntil($client, '/jmonitor/_fragment?cards=1', '.jm-digest--background[data-jm-verdict="bad"]');
        self::requestUntil($client, '/jmonitor/_fragment?cards=1', '.jm-digest--queries[data-jm-verdict="warn"]');
        self::requestUntil($client, '/jmonitor/requests', '#jm-modal [data-jm-check="requests.server_errors"]');
        self::requestUntil($client, '/jmonitor/requests', '#jm-modal [data-jm-check="requests.slow"]');

        $counts = [];
        foreach (['requests', 'queries', 'cache', 'http', 'exceptions', 'users', 'background'] as $path) {
            $modal = $client->request('GET', '/jmonitor/_fragment/' . $path . '?period=1h');
            static::assertResponseIsSuccessful($path);
            $counts[$path] = [
                $modal->filter('.jm-mchecks__count')->each(static fn(Crawler $count): string => $count->text()),
                $modal->filter('[data-jm-check]')->each(static fn(Crawler $check): string => (string) $check->attr('data-jm-check')),
                substr((string) $modal->filter('.jm-modal__head .jm-card__dot')->attr('class'), \strlen('jm-card__dot jm-card__dot--')),
            ];
        }
        static::assertSame(
            [
                'requests' => [['1 critical', '1 warning'], ['requests.server_errors', 'requests.slow'], 'bad'],
                'queries' => [['1 warning'], ['queries.repeated'], 'warn'],
                'cache' => [[], [], 'ok'],
                'http' => [[], [], 'ok'],
                'exceptions' => [[], [], 'ok'],
                'users' => [[], [], 'ok'],
                'background' => [['1 critical'], ['commands.failed'], 'bad'],
            ],
            $counts,
        );

        $cards = $client->request('GET', '/jmonitor/_fragment?cards=1')->filter('.jm-digests > .jm-digest');
        static::assertSame(
            ['Requests' => 'bad', 'Queries' => 'warn', 'Exceptions' => 'ok', 'Users' => 'ok', 'Cache' => 'ok', 'HTTP calls' => 'ok', 'Background' => 'bad'],
            array_combine(
                $cards->each(static fn(Crawler $card): string => $card->attr('aria-label') ?? $card->filter('h2')->text()),
                $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-verdict')),
            ),
        );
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
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertStringContainsString('jm-modal__frame--wide', (string) $modal->filter('[data-jm-modal-content]')->attr('class'));
        $sections = $modal->filter('.jm-modal__main > section.jm-part');
        static::assertSame(['jm-messages', 'jm-tasks', 'jm-commands'], $sections->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['Messages', 'Scheduled tasks', 'Commands'], $sections->each(static fn(Crawler $section): string => $section->filter('h3.jm-part__title')->text()));
        static::assertCount(0, $modal->filter('.jm-tile, .jm-modal__aside, .jm-mtotals'));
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
        static::assertSame('Background', $crawler->filter('#jm-modal-title')->text());
    }

    public function testBackgroundShowsTheFlowOfItsMessagesOverThreeTablesThatCountTheirRunsBesideTheirTitle(): void
    {
        [$client, $crawler] = $this->backgroundWithAMessageATaskAndACommand();

        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['jm-part jm-card', 'jm-part jm-card', 'jm-part jm-card'], $modal->filter('.jm-modal__main > section')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Background'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Messages sent and handled', 'Messages', 'Scheduled tasks', 'Commands'], $modal->filter('h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-drow', 'jm-part jm-card', 'jm-part jm-card', 'jm-part jm-card'], $modal->filter('.jm-modal__main')->children()->each(static fn(Crawler $block): string => explode(' jm-drow--', (string) $block->attr('class'))[0]));
        static::assertCount(0, $modal->filter('h1, .jm-modal__aside, .jm-modal__lead, .jm-mtotals, .jm-mchecks, [data-jm-check], .jm-panel__header, .jm-panel__meta, .jm-panel__footnote, .jm-tile, .jm-state'));
        foreach (['messages', 'tasks', 'commands'] as $part) {
            static::assertSame(['div', 'div'], $modal->filter('#jm-' . $part)->children()->each(static fn(Crawler $child): string => $child->nodeName()), $part);
            static::assertSame(['jm-panel'], $modal->filter('#jm-' . $part . ' > .jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $part);
        }
        static::assertSame([
            ['Handled', '3', 'Times a worker handled a message, failed and retried attempts included.'],
            ['Sent', '3', 'Messages put in a transport. Above Handled, the workers do not keep up.'],
            ['Peak', 'sent', 'The most messages sent in one minute.'],
            ['Failed', '0', 'Messages that failed for good, without a retry left.'],
            ['Retried', '0', 'Attempts that failed and were tried again.'],
        ], $modal->filter('#jm-detail-messages-flow [data-jm-figure]')->each(static fn(Crawler $figure): array => [(string) $figure->attr('data-jm-figure'), preg_replace('/^[1-3] sent$/', 'sent', (string) $figure->attr('data-jm-value')), (string) $figure->attr('title')]));
        static::assertSame(['Handled', 'Sent', 'Retried', 'Failed'], $modal->filter('#jm-plot-messages-flow .jm-plot__keys > li')->each(static fn(Crawler $key): string => $key->text()));
        static::assertCount(0, $modal->filter('#jm-plot-messages-flow svg.jm-sheet__strip > rect'));
        $badge = static fn(string $part): array => $modal->filter('#jm-' . $part . ' > .jm-card__head > .jm-part__badge')->each(static fn(Crawler $tag): array => [$tag->text(), (string) $tag->attr('title')]);
        static::assertSame([], $badge('messages'));
        static::assertSame([['1 run', 'Runs started by the schedule.']], $badge('tasks'));
        static::assertSame([['1 run', 'Runs of bin/console. Those of a scheduled task count under Scheduled tasks, and internal ones such as cache:clear are not recorded.']], $badge('commands'));
        static::assertSame(
            [['Handled per minute', 'Retried', 'Failed'], ['Run, by duration', 'Failed run'], ['Run, by duration', 'Failed run']],
            array_map(static fn(string $part): array => $modal->filter('#jm-' . $part . ' > .jm-card__head .jm-track-keys__key')->each(static fn(Crawler $key): string => $key->text()), ['messages', 'tasks', 'commands']),
        );
        static::assertSame([true, true, true], array_map(static fn(string $row): bool => $modal->filter($row . ' svg.jm-pulse rect.jm-pulse__bar')->count() > 0, ['#jm-messages tr[data-jm-message]', '#jm-tasks tr[data-jm-task="app:work"]', '#jm-commands tr[data-jm-command="app:work"]']));

        $headers = static fn(string $section): array => $crawler->filter('section#jm-' . $section . ' thead th')->each(static fn(Crawler $th): string => trim(($th->filter('span')->count() > 0 ? $th->filter('span')->first() : $th)->text()));
        $titles = static fn(string $section): array => $crawler->filter('section#jm-' . $section . ' thead th')->each(static fn(Crawler $th): ?string => $th->attr('title'));
        static::assertSame(['Message', 'Activity', 'Sent', 'Handled', 'Avg', 'p95', 'Last run', 'Where the average goes PHP SQL HTTP', 'Problems'], $headers('messages'));
        static::assertSame([null, null, 'Messages put in a transport.', 'Times a worker handled a message, failed and retried attempts included.', null, '95 % of the messages are faster.', 'When a worker last handled one.', null, null], $titles('messages'));
        static::assertSame(['Task', 'Activity', 'Last run', 'Next run', 'Runs', 'Avg', 'Problems'], $headers('tasks'));
        static::assertSame([null, null, null, null, 'Runs in the period. A daily task can show 0 over one hour.', null, null], $titles('tasks'));
        static::assertSame(['Command', 'Activity', 'Runs', 'Avg', 'Max', 'Last run', 'Where the average goes PHP SQL HTTP', 'Problems'], $headers('commands'));
        static::assertSame([null, null, null, null, 'The longest run.', null, null, null], $titles('commands'));
        static::assertSame(['Where the average goes', 'Where the average goes'], $crawler->filter('.jm-part thead .jm-legend-heading > .jm-visually-hidden')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['jm-table jm-table--legend jm-table--tracks', 'jm-table jm-table--tracks', 'jm-table jm-table--legend jm-table--tracks'], $crawler->filter('.jm-part table')->each(static fn(Crawler $table): string => (string) $table->attr('class')));
        static::assertSame([Ping::class], $crawler->filter('section#jm-messages tr[data-jm-message]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-message')));
        static::assertCount(1, $crawler->filter('section#jm-messages tr[data-jm-message] .jm-split'));
        static::assertCount(1, $crawler->filter('section#jm-commands tr[data-jm-command="app:work"] .jm-split'));
        static::assertStringNotContainsString('PHP only', $modal->text());
        static::assertStringNotContainsString('queries', $crawler->filter('section#jm-commands')->text());
        static::assertSame('every 1 second', $crawler->filter('section#jm-tasks tr[data-jm-task="app:work"] .jm-code-detail')->text());
        static::assertSame(
            ['jm-messages-sort-message', '/jmonitor/background?period=1h&sort=messages.message&dir=asc#jm-messages', '/jmonitor/_fragment/background?period=1h&sort=messages.message&dir=asc'],
            [$modal->filter('#jm-messages thead a.jm-sort')->eq(0)->attr('id'), $modal->filter('#jm-messages thead a.jm-sort')->eq(0)->attr('href'), $modal->filter('#jm-messages thead a.jm-sort')->eq(0)->attr('data-jm-modal')],
        );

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

    public function testBackgroundWithoutAnythingRecordedOnlyShowsItsDeclaredTasks(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['Background'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-tasks'], $modal->filter('.jm-modal__main')->children()->each(static fn(Crawler $section): string => (string) $section->attr('id')), 'a part without a table is left out');
        static::assertCount(0, $modal->filter('.jm-modal__aside, .jm-mtotals, [data-jm-figure], svg.jm-pulse rect.jm-pulse__bar'));
        static::assertCount(4, $modal->filter('section#jm-tasks svg.jm-pulse'));
        static::assertCount(4, $modal->filter('section#jm-tasks tr[data-jm-task]'));
        static::assertCount(1, $modal->filter('table'));
        static::assertCount(0, $modal->filter('.jm-mchecks, .jm-state, .jm-tag, .jm-tile'));
    }

    public function testCacheAndHttpShowTheirSheetsAndHttpItsTotalsBesideThem(): void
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
        $cache = self::requestUntil($client, '/jmonitor/cache', '.jm-sheet[data-jm-pool="cache.app"][data-jm-reads="3"]');
        $http = self::requestUntil($client, '/jmonitor/http', '.jm-sheet[data-jm-host="api.example.com:8443"][data-jm-calls="2"]');

        $cache = $cache->filter('#jm-modal[open]');
        $http = $http->filter('#jm-modal[open]');

        foreach (['Cache' => $cache, 'HTTP' => $http] as $label => $crawler) {
            static::assertSame([$label], $crawler->filter('h2')->each(static fn(Crawler $title): string => $title->text()), $label);
            static::assertSame(['Cache' => ['jm-modal__main'], 'HTTP' => ['jm-modal__aside', 'jm-modal__main']][$label], $crawler->filter('.jm-modal__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $label);
            static::assertSame(['jm-sheets'], $crawler->filter('.jm-modal__main')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $label);
            static::assertSame(['Cache' => ['Pools'], 'HTTP' => ['Totals', 'Hosts']][$label], $crawler->filter('h3')->each(static fn(Crawler $title): string => $title->text()), $label);
            static::assertStringContainsString('jm-modal__frame--wide', (string) $crawler->filter('[data-jm-modal-content]')->attr('class'), $label);
            static::assertCount(0, $crawler->filter('h1, section.jm-part, .jm-mchecks, .jm-panel__meta, .jm-panel__footnote, .jm-tag, .jm-tile'), $label);
            static::assertCount(1, $crawler->filter('.jm-modal__head .jm-card__dot--ok'), $label);
        }

        $figures = $cache->filter('.jm-sheet[data-jm-pool="cache.app"] [data-jm-figure]');
        static::assertSame(['Hit rate', 'Reads', 'Misses', 'Writes', 'Deletes'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame(['67 %', '3', '1', '1', '0'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
        static::assertSame(['Hit rate', 'Times your code asked the cache.', 'Reads the cache could not answer.', 'Items saved.', 'Items your code removed. Clearing a pool is not counted.'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('title')));
        static::assertStringContainsString('stroke-dasharray="66.7 100"', $cache->filter('.jm-sheet__main')->html());
        static::assertCount(0, $cache->filter('.jm-sheets__sorts, .jm-sheet__strip, table'));
        static::assertSame(['Hits', 'Misses'], $cache->filter('.jm-sheets__state')->each(static fn(Crawler $key): string => $key->text()));
        static::assertCount(1, $cache->filter('.jm-sheet.jm-sheet--stacked .jm-plot--bars .jm-curve[data-jm-curve-points]'));
        static::assertSame(['jm-card jm-sheet'], $http->filter('.jm-sheet')->each(static fn(Crawler $sheet): string => (string) $sheet->attr('class')), 'a host alone keeps the width of a card');
        $figures = $http->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Calls', 'Time in calls', 'Error responses', 'No answer'], $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame(['2', '0', '0'], [$figures->eq(0)->attr('data-jm-value'), $figures->eq(2)->attr('data-jm-value'), $figures->eq(3)->attr('data-jm-value')]);
        static::assertSame(
            ['Calls your code makes to other sites and APIs through the Symfony HTTP client.', 'Time your code waited for other sites.', 'Answers with a 4xx or 5xx status.', 'Timeouts and network errors.'],
            $figures->each(static fn(Crawler $figure): string => (string) $figure->attr('title')),
        );
        static::assertSame(['Calls', 'Total time', 'Avg', 'Max', 'Problems'], $http->filter('.jm-sheets__sort a span:first-child')->each(static fn(Crawler $label): string => $label->text()));
        static::assertSame(['jm-hosts-sort-calls', 'jm-hosts-sort-total', 'jm-hosts-sort-avg', 'jm-hosts-sort-max', 'jm-hosts-sort-problems'], $http->filter('.jm-sheets__sort a')->each(static fn(Crawler $link): string => (string) $link->attr('id')));
        $sheet = $http->filter('.jm-sheet[data-jm-host="api.example.com:8443"]');
        static::assertSame(['Average time of a call', 'Calls', 'Max', 'Total'], $sheet->filter('[data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertSame('2', $sheet->filter('[data-jm-figure="Calls"]')->attr('data-jm-value'));
        static::assertSame([null, null, 'The slowest call.', 'Time your code waited for this host.'], $sheet->filter('[data-jm-figure]')->each(static fn(Crawler $figure): ?string => $figure->attr('title') === 'Average time of a call' ? null : $figure->attr('title')));
        static::assertCount(1, $sheet->filter('.jm-curve[data-jm-curve-points]'));
        static::assertCount(1, $sheet->filter('.jm-sheet__cell--ok'));
        static::assertCount(0, $http->filter('table'));
        static::assertSame(['cache.app'], $cache->filter('[data-jm-pool]')->each(static fn(Crawler $pool): string => (string) $pool->attr('data-jm-pool')));
        static::assertSame(['app.derived', 'app.plain', 'app.tagged'], $cache->filter('.jm-sheets__idle-name .jm-code')->each(static fn(Crawler $name): string => $name->text()));
        static::assertSame(['api.example.com:8443'], $http->filter('[data-jm-host]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-host')));

        $sorted = static fn(Crawler $page): array => [
            ...$page->filter('th.is-sorted')->each(static fn(Crawler $th): array => [$th->filter('.jm-sort span')->first()->text(), (string) $th->attr('aria-sort')]),
            ...$page->filter('.jm-sheets__sort.is-sorted')->each(static fn(Crawler $sort): array => [$sort->filter('.jm-sort span')->first()->text(), ltrim($sort->filter('.jm-visually-hidden')->text(), ', ')]),
        ];

        foreach (['cache' => null, 'http' => 'Avg'] as $path => $default) {
            foreach (['hits', 'misses', 'deletes', '4xx', '5xx', 'failed', $path . '.problems'] as $removed) {
                $old = $client->request('GET', '/jmonitor/' . $path, ['sort' => $removed, 'dir' => 'asc']);

                static::assertResponseIsSuccessful($path . ' ' . $removed);
                static::assertSame($default === null ? [] : [[$default, 'descending']], $sorted($old), $path . ' ' . $removed);
            }

            $problems = $client->request('GET', '/jmonitor/' . $path, ['sort' => 'problems', 'dir' => 'desc']);

            static::assertSame($default === null ? [] : [['Problems', 'descending']], $sorted($problems), $path . ': a pool alone is not sorted');
        }
    }

    public function testTheFormerAddressesAreNotFound(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        foreach (['commands', 'messages', 'scheduler', 'http-client', 'cache-http'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);

            $client->request('GET', '/jmonitor/_fragment/' . $address);
            static::assertResponseStatusCodeSame(404, '_fragment/' . $address);

            $client->request('POST', '/jmonitor/_action/' . $address, ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            static::assertResponseStatusCodeSame(404, '_action/' . $address);
        }

        foreach (['background', 'cache', 'http', 'stack', '_fragment/background', '_fragment/cache', '_fragment/http', '_fragment/stack'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseIsSuccessful($address);
        }
    }

    public function testABackgroundWithoutActivitySaysThatNothingIsRecordedYet(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['jm-state jm-state--info'], $modal->filter('.jm-modal__body > .jm-modal__main')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Nothing recorded yet', 'Everything your application does without a visitor waiting for the answer shows up here within a few seconds.'], [$modal->filter('.jm-state__title')->text(), $modal->filter('.jm-state__text')->text()]);
        static::assertCount(0, $modal->filter('.jm-modal__aside, #jm-commands, .jm-tag, .jm-mchecks, .jm-tile'));

        $week = $client->request('GET', '/jmonitor/_fragment/background', ['period' => '7d']);
        static::assertSame(['Nothing recorded yet'], $week->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $week->filter('#jm-commands'));
    }

    public function testCacheAndHttpWithoutActivityShowTheirTotalsAtZeroWithoutTableNorText(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        foreach (['cache' => ['0', '—', '0'], 'http' => ['0', '0', '0', '0']] as $path => $values) {
            $modal = $client->request('GET', '/jmonitor/' . $path)->filter('#jm-modal[open]');

            static::assertResponseIsSuccessful($path);
            static::assertSame($values, $modal->filter('.jm-mtotals [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')), $path);
            static::assertCount(0, $modal->filter('.jm-state, .jm-tag, .jm-mchecks, .jm-mtotals svg'), $path);
            static::assertSame(
                $path === 'cache' ? ['app.derived 0', 'app.plain 0', 'app.tagged 0', 'cache.app 0'] : [],
                $modal->filter('.jm-modal__main tr[data-jm-pool]')->each(static fn(Crawler $row): string => $row->attr('data-jm-pool') . ' ' . $row->attr('data-jm-reads')),
                $path,
            );
        }
    }

    public function testBackgroundDisappearsWithoutAnyOfItsSections(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['commands' => ['enabled' => false]] + $this->recording()['recording']]]);

        $crawler = $client->request('GET', '/jmonitor/');
        static::assertNotContains('Background', $crawler->filter('.jm-digest h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertContains('Requests', $crawler->filter('.jm-digest h2')->each(static fn(Crawler $title): string => $title->text()));

        foreach (['background', '_fragment/background', 'commands'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);
        }
        $client->request('POST', '/jmonitor/_action/background', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        static::assertResponseStatusCodeSame(404);
    }

    public function testCacheAndHttpEachDisappearWithoutTheirRecording(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['cache' => false, 'http_client' => false] + $this->recording()['recording']]]);

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '[data-jm-figure="Requests"][data-jm-value="1"]');
        static::assertSame(['requests', 'queries', 'exceptions', 'background'], self::cardsOf($crawler));

        foreach (['cache', '_fragment/cache', 'http', '_fragment/http'] as $address) {
            $client->request('GET', '/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);
        }

        self::ensureKernelShutdown();
        $client = static::createClient(['jmonitor' => ['recording' => ['cache' => false] + $this->recording()['recording']]]);
        $client->request('GET', '/call');
        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '.jm-digest--http .jm-face__value:contains("1")');
        static::assertSame(['requests', 'queries', 'exceptions', 'http', 'background'], self::cardsOf($crawler));
        $client->request('GET', '/jmonitor/cache');
        static::assertResponseStatusCodeSame(404);
        $client->request('GET', '/jmonitor/http');
        static::assertResponseIsSuccessful();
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

        $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertSame(['messages'], self::backgroundSections());
    }

    public function testTheMessagesSectionFollowsMessenger(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame(['commands'], self::backgroundSections());

        self::ensureKernelShutdown();
        $client = static::createClient(['jmonitor' => $this->recording(), 'messenger' => true]);

        $client->request('GET', '/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame(['messages', 'commands'], self::backgroundSections());
    }

    public function testTheQueuesAreOnlyCountedOnceTheModalOfBackgroundIsOpen(): void
    {
        $counting = ['stack' => ['end_of_life' => false, 'symfony' => ['flex' => false, 'advisories' => false, 'messenger' => true]]];
        $client = static::createClient(['jmonitor' => $this->recording() + $counting, 'messenger' => true]);

        foreach (['/jmonitor/', '/jmonitor/requests', '/jmonitor/_fragment'] as $uri) {
            $crawler = $client->request('GET', $uri);

            static::assertResponseIsSuccessful($uri);
            static::assertCount(0, $crawler->filter('.jm-mtally'), $uri);
        }

        $background = $client->request('GET', '/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame(['Queues'], $background->filter('#jm-modal[open] section#jm-messages > .jm-mtally .jm-mtally__label')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-messages'], $background->filter('#jm-modal .jm-modal__main')->children()->each(static fn(Crawler $card): string => (string) $card->attr('id')), 'the queues stand under the title of the messages');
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
        $nextRuns = $crawler->filter('section#jm-tasks tr[data-jm-task]')->each(static fn(Crawler $row): string => $row->filter('td')->eq(2)->text());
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
            ['app:work', 'app:work --times=2', '@' . PurgeTask::class . '::purge', Ping::class],
            $crawler->filter('section#jm-tasks tr[data-jm-task]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-task')),
        );
    }

    public function testATaskDeclaredByAnAttributeIsLabelledByTheServiceMethodItCalls(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'scheduler' => true]);

        $crawler = $client->request('GET', '/jmonitor/background');

        static::assertResponseIsSuccessful();
        $schedules = array_column($crawler->filter('section#jm-tasks tr[data-jm-task]')->each(
            static fn(Crawler $row): array => [(string) $row->attr('data-jm-task'), $row->filter('.jm-code-detail')->text()],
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

        $crawler = $client->request('GET', '/jmonitor/background?rest=1');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(2, substr_count($html, 'Recording is off'), 'once on the page, once in its modal');
        static::assertSame(['Recording is off'], $modal->filter('.jm-modal__main > .jm-state .jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-tasks'], $modal->filter('.jm-modal__main > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['jm-state jm-state--info', 'jm-part jm-card'], $modal->filter('.jm-modal__main')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['Background'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $modal->filter('.jm-modal__aside'));
        static::assertCount(4, $crawler->filter('section#jm-tasks tr[data-jm-task]'));
        static::assertStringNotContainsString('No command ran', $html);
        static::assertStringNotContainsString('No message was sent', $html);
    }

    /**
     * @param array{environment?: string, debug?: bool, jmonitor?: array<string, mixed>, doctrine?: bool, security?: bool, twig?: bool, http_client?: bool, messenger?: bool, scheduler?: bool} $options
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
            withHttpClient: $options['http_client'] ?? true,
            withMessenger: $options['messenger'] ?? false,
            withScheduler: $options['scheduler'] ?? false,
        );
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }

    /** @return list<string> the sections of the Background screen that are available */
    private static function backgroundSections(): array
    {
        $screen = static::getContainer()->get(ScreenRegistry::class)->get('background');
        static::assertInstanceOf(ComposedScreen::class, $screen);

        return array_map(static fn(SectionInterface $section): string => $section->id(), $screen->sections());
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
        static::assertSame(0, (new ApplicationTester($application))->run(['command' => 'app:work'], ['interactive' => false]));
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
        $blocks = ['jm-heading', 'jm-stack', 'jm-lead', 'jm-state', 'jm-checks', 'jm-digests', 'jm-absent'];

        return array_values(array_filter($crawler->filter('.jm-screen > *')->each(
            static fn(Crawler $element): string => array_values(array_intersect($blocks, explode(' ', (string) $element->attr('class'))))[0] ?? '',
        ), static fn(string $block): bool => $block !== ''));
    }

    /**
     * @return array<string, mixed>
     */
    public function testAPeriodLongerThanTheRetentionIsNotOffered(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording() + ['storage' => ['retention' => 86400]]]);

        $crawler = $client->request('GET', '/jmonitor/requests', ['period' => '7d']);

        static::assertSame(['1h', '6h', '24h'], $crawler->filter('.jm-segmented__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('1h', $crawler->filter('.jm-segmented__item[aria-current]')->text());
    }

    /** @return list<string> the screens that have their card on the page */
    private static function cardsOf(Crawler $page): array
    {
        return $page->filter('#jm-main .jm-digest a.jm-digest__open')->each(static fn(Crawler $open): string => substr((string) $open->attr('id'), \strlen('jm-digest-'), -\strlen('-open')));
    }

    private function recording(): array
    {
        return ['recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]];
    }
}
