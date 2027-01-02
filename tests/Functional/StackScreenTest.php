<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Doctrine\DBAL\DriverManager;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FrankenPhpBinary;
use Jmonitor\JmonitorBundle\Stack\Detection\ComponentRegistry;
use Jmonitor\JmonitorBundle\Stack\Detection\PhpDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\SymfonyDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\SystemDetector;
use Jmonitor\JmonitorBundle\Stack\Read\LocalStackReader;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheProbe;
use Jmonitor\JmonitorBundle\Stack\Snapshot\SnapshotProvider;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestClock;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeProcessRunner;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeStatusPages;
use Jmonitor\JmonitorBundle\Tests\Storage\Dbal\ConnectionProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

final class StackScreenTest extends WebTestCase
{
    use PollsThePage;

    private const STACK = ['end_of_life' => false, 'symfony' => ['flex' => false, 'advisories' => false]];
    private const SAME_ORIGIN = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
    private const NGINX = ['SERVER_SOFTWARE' => 'nginx/1.26.2'];
    private const MYSQL_URL = 'JMONITOR_TEST_MYSQL_URL';
    private const PGSQL_URL = 'JMONITOR_TEST_PGSQL_URL';
    private const REDIS_URL = 'JMONITOR_TEST_REDIS_URL';

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-stack-screen-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheAddressOfTheStackIsThePageWithItsTwoCards(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/stack');

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertCount(0, $crawler->filter('#jm-modal[open], .jm-nav, form[action="/jmonitor/_action/stack"]'));
        static::assertSame(['Server', 'Stack'], $crawler->filter('.jm-stack > section > .jm-card__head > h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $crawler->filter('.jm-srv[data-jm-component="system"]'));
        static::assertCount(1, $crawler->filter('.jm-pill[data-jm-component="php"]'));
        static::assertCount(1, $crawler->filter('.jm-pill[data-jm-component="symfony"]'));
    }

    public function testThePageHoldsTheCardOfTheServerAndOnePillPerComponent(): void
    {
        $client = $this->client();

        $client->request('GET', '/jmonitor/');
        $crawler = $client->request('GET', '/jmonitor/?rest=1');

        static::assertResponseIsSuccessful();
        $stack = $crawler->filter('.jm-screen > .jm-stack');
        static::assertSame(['jm-card jm-srv', 'jm-card jm-pills'], $stack->children()->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        $open = $stack->filter('.jm-srv #jm-component-system');
        static::assertSame(['/jmonitor/stack/system?period=1h', '/jmonitor/_fragment/stack/system?period=1h', 'Server details'], [$open->attr('href'), $open->attr('data-jm-modal'), $open->attr('aria-label')]);
        static::assertNotSame('', (string) $stack->filter('.jm-srv [data-jm-node]')->attr('data-jm-node'));
        $pills = $stack->filter('.jm-pills__list a.jm-pill');
        static::assertGreaterThanOrEqual(2, $pills->count());
        static::assertSame($pills->count(), $stack->filter('.jm-pill[data-jm-component]')->count(), 'every pill of a component read opens it');
        static::assertSame(['/jmonitor/stack/php?period=1h', '/jmonitor/_fragment/stack/php?period=1h'], [$stack->filter('#jm-component-php')->attr('href'), $stack->filter('#jm-component-php')->attr('data-jm-modal')]);
        static::assertSame(['PHP', \PHP_VERSION], [$stack->filter('#jm-component-php .jm-pill__name')->text(), $stack->filter('#jm-component-php .jm-pill__version')->text()]);
        static::assertSame('Click a component for its details', $stack->filter('.jm-pills__head .jm-card__mention')->text());
        static::assertSame($pills->count(), $stack->filter('.jm-pill[data-jm-component] > .jm-visually-hidden:first-child')->count(), 'the word of a dot is only told to a screen reader');
        static::assertCount(0, $stack->filter('.jm-mark, .jm-tag, [data-jm-check], details'));
        static::assertCount(0, $crawler->filter('.jm-screen > p.jm-node'));

        $crawler = $client->request('GET', '/jmonitor/stack/php');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — PHP', $crawler->filter('title')->text());
        static::assertSame(['Overview'], $crawler->filter('h1')->each(static fn(Crawler $title): string => $title->text()), 'the page keeps its title under the modal');
        $modal = $crawler->filter('dialog#jm-modal[open]');
        static::assertSame('PHP', $modal->filter('.jm-modal__head[data-jm-component="php"] > h2#jm-modal-title')->text());
        static::assertSame('Read again now', $modal->filter('.jm-modal__head > form.jm-modal__action[action="/jmonitor/_action/stack/php"] button')->text());
        static::assertCount(1, $crawler->filter('form[action^="/jmonitor/_action"]'), 'the action of a component is in its modal alone');
        $notes = $modal->filter('.jm-modal__note')->each(static fn(Crawler $note): string => $note->text());
        static::assertSame([\PHP_VERSION, false], [$modal->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'), \in_array(\PHP_VERSION, $notes, true)], 'the version is in its card, not in the head');
        static::assertMatchesRegularExpression('/^read /', $notes[0] ?? '');
        static::assertCount(0, $modal->filter('h1, .jm-modal__body h2, .jm-heading, .jm-lead, .jm-guide, .jm-checks, .jm-state, .jm-chead, details:not(.jm-fold)'));
        $shown = $modal->text();
        foreach ($modal->filter('.jm-dgauge__word')->each(static fn(Crawler $word): string => $word->text()) as $word) {
            $shown = (string) preg_replace('/' . preg_quote($word, '/') . '/', '', $shown, 1);
        }
        foreach (['Worth a look', 'Nothing to flag', 'Runs your code.', 'The PHP runtime of this web server'] as $gone) {
            static::assertStringNotContainsString($gone, $shown);
        }
        static::assertSame(['', ''], [$modal->filter('p.jm-node')->attr('hidden'), $modal->filter('p.jm-node')->attr('data-jm-node-changed')]);
    }

    public function testTheFirstDisplaySaysReadingOnAPillNeverReadAndAsksForTheRest(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        $pill = $crawler->filter('.jm-pill[data-jm-component="mysql"]');
        static::assertSame(['unknown', 'Unknown MySQL Reading…'], [$pill->attr('data-jm-verdict'), $pill->text()]);
        static::assertCount(1, $crawler->filter('.jm-stack[data-jm-reading]'));
        static::assertCount(1, $crawler->filter('.jm-screen[data-jm-reading]'));
        static::assertSame('Load the rest', $crawler->filter('.jm-rest a[data-jm-rest]')->text());

        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '.jm-pill[data-jm-component="mysql"]:not([data-jm-verdict="unknown"])');

        static::assertStringNotContainsString('Reading…', $crawler->filter('.jm-pill[data-jm-component="mysql"]')->text());
        static::assertMatchesRegularExpression('/^(MariaDB )?\d+\.\d+/', $crawler->filter('.jm-pill[data-jm-component="mysql"] .jm-pill__version')->text());
    }

    public function testThePageShowsTheStackAboveTheCardsOfTheApplication(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['flush_interval' => 1]]]);

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/jmonitor/overview?rest=1', '.jm-digest [data-jm-figure="Requests"][data-jm-value="1"]');

        static::assertResponseIsSuccessful();
        $pills = $crawler->filter('.jm-pills a.jm-pill');
        $paths = array_combine($pills->each(static fn(Crawler $pill): string => $pill->filter('.jm-pill__name')->text()), $pills->each(static fn(Crawler $pill): string => (string) $pill->attr('href')));
        static::assertSame('/jmonitor/stack/php?period=1h', $paths['PHP'] ?? null);
        static::assertSame('/jmonitor/stack/symfony?period=1h', $paths['Symfony'] ?? null);
        static::assertSame('Requests 1', $crawler->filter('.jm-digest [data-jm-figure]')->first()->text());
        static::assertCount(1, $crawler->filter('.jm-screen > .jm-stack + .jm-digests'));
    }

    public function testAnApplicationWithoutDatabaseArrivesOnThePageWithItsStack(): void
    {
        $client = $this->client(['doctrine' => false]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame(['No storage configured'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-component-php', '/jmonitor/stack/php?period=1h'], [$crawler->filter('.jm-pill[data-jm-component="php"]')->attr('id'), $crawler->filter('.jm-pill[data-jm-component="php"]')->attr('href')]);
        static::assertCount(0, $crawler->filter('.jm-digests'), 'the application cannot be read');

        $modal = $client->request('GET', '/jmonitor/stack/php')->filter('dialog#jm-modal[open]');

        static::assertResponseIsSuccessful();
        static::assertSame('PHP', $modal->filter('h2#jm-modal-title')->text());
    }

    public function testAnApplicationWithoutMysqlHasNoMysqlPillAndSaysWhy(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="mysql"]'));
        static::assertSame('No MySQL Doctrine connection found.', self::notDetected($crawler)['MySQL'] ?? null);
    }

    public function testAnApplicationWithoutDoctrineHasNoMysqlAndSaysWhy(): void
    {
        $crawler = $this->client(['doctrine' => false])->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="mysql"]'));
        static::assertCount(0, $crawler->filter('[data-jm-notice="bad"]'));
        static::assertSame('No Doctrine DBAL connection is configured.', self::notDetected($crawler)['MySQL'] ?? null);
    }

    public function testAnApplicationWithoutPostgresqlSaysWhy(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="postgresql"]'));
        static::assertSame('No PostgreSQL Doctrine connection found.', self::notDetected($crawler)['PostgreSQL'] ?? null);
    }

    public function testAnApplicationWithoutRedisSaysWhy(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="redis"]'));
        static::assertSame('No Redis DSN found: set jmonitor.stack.redis.connections, use Redis for a cache pool or the sessions, or set the REDIS_URL environment variable.', self::notDetected($crawler)['Redis'] ?? null);
        static::assertSame('jm-absent-redis-reason', $crawler->filter('#jm-absent-redis')->attr('aria-describedby'), 'the reason is the description of the pill for a screen reader');
    }

    public function testRecordingOffWithoutDataArrivesOnThePageWithItsStack(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['enabled' => false]]]);

        $crawler = $client->request('GET', '/jmonitor/?rest=1');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame(['Recording is off'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertGreaterThan(0, $crawler->filter('.jm-stack .jm-pill[data-jm-component]')->count());
    }

    public function testATestThatLeavesTheStackOutReadsNothingOutsideTheWebServer(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false, 'buffer_dir' => $this->bufferDir]]]);

        $client->request('GET', '/jmonitor/');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/jmonitor/_fragment');
        static::assertResponseIsSuccessful();

        $container = $client->getKernel()->getContainer();
        static::assertFalse($container->getParameter('jmonitor.stack.end_of_life'));
        static::assertFalse($container->getParameter('jmonitor.stack.symfony.flex'));
    }

    public function testAStackRequestIsNotRecorded(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['flush_interval' => 1]]]);

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/jmonitor/stack/php');
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/jmonitor/_fragment/stack/php');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/hello/world');
        $client->request('GET', '/cached');

        $requests = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"]');
        static::assertCount(1, $requests->filter('tr[data-jm-route="GET app_hello"]'));
        $routes = $requests->filter('tr[data-jm-route]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-route'));
        static::assertSame([], preg_grep('/jmonitor/', $routes));

        $cache = self::requestUntil($client, '/jmonitor/cache', '.jm-sheet[data-jm-pool="cache.app"][data-jm-reads="1"]');
        static::assertCount(1, $cache->filter('[data-jm-pool="cache.app"]'));
        static::assertCount(0, $cache->filter('[data-jm-pool="jmonitor.stack.cache"]'));
        static::assertStringNotContainsString('jmonitor.stack', $cache->filter('#jm-modal[open]')->text());
    }

    public function testReadingAComponentAgainIsAProtectedPost(): void
    {
        $client = $this->client();

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/stack/php');

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $client->request('GET', '/jmonitor/_action/stack/php');
        static::assertResponseStatusCodeSame(405);

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'forget'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404, 'the whole stack is not read again at once');

        $client->request('GET', '/jmonitor/stack/php');
        static::assertResponseIsSuccessful();
    }

    public function testASecondRefreshWithinTenSecondsForgetsNothing(): void
    {
        $client = $this->client();
        $readAt = static fn(): ?string => $client->request('GET', '/jmonitor/stack/php')->filter('#jm-modal .jm-modal__head[data-jm-component="php"]')->attr('data-jm-read-at');
        $client->request('GET', '/jmonitor/stack/php');
        static::assertResponseIsSuccessful();

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        $first = $readAt();
        static::assertNotNull($first);

        TestClock::advance(1);

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/stack/php');

        static::assertSame($first, $readAt());
    }

    public function testTheStackOffRemovesItsCardsAndItsModals(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => false]]);

        $client->getCookieJar()->set(new Cookie('jmonitor_tabs', 'php'));
        $crawler = $client->request('GET', '/jmonitor/');
        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('.jm-stack, a[href^="/jmonitor/stack"], .jm-tabs, [data-jm-slot="tabs"], [data-jm-pin]'));
        static::assertCount(1, $crawler->filter('.jm-toolbar #jm-drawer-configuration'));

        foreach (['/jmonitor/stack', '/jmonitor/stack/php', '/jmonitor/_fragment/stack/php', '/jmonitor/dashboards', '/jmonitor/dashboards/php', '/jmonitor/_fragment/dashboards/php'] as $url) {
            $client->request('GET', $url);
            static::assertResponseStatusCodeSame(404, $url);
        }

        foreach (['stack', 'dashboards'] as $parent) {
            $client->request('POST', '/jmonitor/_action/' . $parent . '/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
            static::assertResponseStatusCodeSame(404, $parent);
        }
    }

    public function testEachComponentHasItsModal(): void
    {
        $client = $this->client();

        foreach (['php' => 'PHP', 'symfony' => 'Symfony'] as $id => $label) {
            $crawler = $client->request('GET', '/jmonitor/stack/' . $id);
            $modal = $crawler->filter('dialog#jm-modal[open]');

            static::assertResponseStatusCodeSame(200);
            static::assertSame('JMonitor — ' . $label, $crawler->filter('title')->text());
            static::assertSame([$id, $label], [$modal->filter('.jm-modal__head')->attr('data-jm-component'), $modal->filter('h2#jm-modal-title')->text()]);
            static::assertSame('jm-component-' . $id, $modal->filter('.jm-modal__frame')->attr('data-jm-opener'));
            static::assertCount(1, $crawler->filter('.jm-stack #jm-component-' . $id), 'the pill that opens it is on the page behind');
            static::assertCount(1, $modal->filter('form[action="/jmonitor/_action/stack/' . $id . '"] button'));
            static::assertCount(0, $crawler->filter('.jm-chead'));
        }

        $php = $client->request('GET', '/jmonitor/stack/php')->filter('#jm-modal');
        static::assertContains('Config', $php->filter('section.jm-dcard > .jm-card__head > h3.jm-card__title')->each(static fn(Crawler $title): string => $title->text()));

        $symfony = $client->request('GET', '/jmonitor/stack/symfony')->filter('#jm-modal');
        static::assertSame(['Application', 'php.ini'], $symfony->filter('#jm-detail-recommendations .jm-dlist--compared > .jm-dlist__title > span:first-child')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame('https://symfony.com/doc/current/performance.html', $symfony->filter('a#jm-detail-recommendations-reference')->attr('href'));
        static::assertContains('JmonitorBundle', explode(', ', $symfony->filter('#jm-detail-bundles .jm-names--inline')->text()));
        static::assertCount(0, $symfony->filter('table'), 'the bundles are a list of names, not a table');
    }

    public function testTheModalOfSymfonyListsTheAdvisoriesAndTheAbandonedPackages(): void
    {
        $advisory = static fn(string $package, string $cve, ?string $severity): array => ['packageName' => $package, 'title' => $cve . ': Something <wrong>', 'cve' => $cve, 'link' => 'https://example.org/' . strtolower($cve), 'severity' => $severity, 'affectedVersions' => '<2.0'];
        $client = $this->client([
            'jmonitor' => ['stack' => ['system' => false, 'php' => false, 'symfony' => ['advisories' => true]]],
            'auditReport' => [
                'advisories' => ['twig/twig' => [$advisory('twig/twig', 'CVE-2026-1001', null), $advisory('twig/twig', 'CVE-2026-1002', 'high')], 'symfony/routing' => [$advisory('symfony/routing', 'CVE-2026-1003', 'medium')]],
                'abandoned' => ['swiftmailer/swiftmailer' => 'symfony/mailer'],
            ],
        ]);
        $client->disableReboot();

        $first = $client->request('GET', '/jmonitor/stack/symfony');
        static::assertCount(0, $first->filter('#jm-symfony-advisories-wrap, #jm-detail-abandoned'), 'the first display does not wait for Composer');
        static::assertNotSame('bad', $first->filter('.jm-pill[data-jm-component="symfony"]')->attr('data-jm-verdict'));

        $detail = self::requestUntil($client, '/jmonitor/stack/symfony?rest=1', '#jm-symfony-advisories-wrap tbody tr:nth-child(2)');

        static::assertSame(
            [
                ['twig/twig', '1.0.0', 'CVE-2026-1002 · high Something <wrong> CVE-2026-1001 Something <wrong>'],
                ['symfony/routing', '1.0.0', 'CVE-2026-1003 · medium Something <wrong>'],
            ],
            $detail->filter('#jm-symfony-advisories-wrap tbody tr')->each(static fn(Crawler $row): array => $row->filter('th, td')->each(static fn(Crawler $cell): string => $cell->text())),
        );
        static::assertSame(
            [['https://example.org/cve-2026-1002', 'jm-tag jm-tag--bad'], ['https://example.org/cve-2026-1001', 'jm-tag jm-tag--warn'], ['https://example.org/cve-2026-1003', 'jm-tag jm-tag--warn']],
            $detail->filter('#jm-symfony-advisories-wrap tbody a')->each(static fn(Crawler $link): array => [$link->attr('href'), $link->attr('class')]),
        );
        static::assertSame(['3 advisories', 'jm-tag jm-panel__badge jm-tag--bad'], [$detail->filter('#jm-symfony-advisories-wrap .jm-panel__badge')->text(), $detail->filter('#jm-symfony-advisories-wrap .jm-panel__badge')->attr('class')]);
        static::assertSame('swiftmailer/swiftmailer (use symfony/mailer)', $detail->filter('#jm-detail-abandoned .jm-names')->text());

        $checks = $detail->filter('.jm-cchecks li[data-jm-check]')->each(static fn(Crawler $check): array => [$check->attr('data-jm-check'), $check->attr('data-jm-severity')]);
        static::assertContains(['symfony.advisories', 'bad'], $checks);
        static::assertContains(['symfony.abandoned', 'info'], $checks);
        static::assertStringContainsString('2 packages have known vulnerabilities', $detail->filter('li[data-jm-check="symfony.advisories"] .jm-ccheck__title')->text());

        $runner = $client->getContainer()->get('jmonitor.tests.audit_runner');
        static::assertInstanceOf(FakeProcessRunner::class, $runner);
        static::assertSame([['composer', 'audit', '--no-dev', '--no-plugins', '--format=json']], array_column($runner->calls, 'command'), 'read once, whatever the number of displays');

        $pill = $client->request('GET', '/jmonitor/')->filter('.jm-pill[data-jm-component="symfony"]');
        static::assertSame(['bad', '2 packages have known vulnerabilities'], [$pill->attr('data-jm-verdict'), $pill->attr('title')], 'the pill tells what its modal found');
        static::assertSame($pill->attr('title'), $pill->filter('.jm-visually-hidden')->last()->text());
    }

    public function testAComponentIsAPageUnderTheTopBarOfTheOverview(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/dashboards/php?period=6h');
        $main = $crawler->filter('main#jm-main');

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — PHP', $crawler->filter('title')->text());
        static::assertCount(0, $crawler->filter('dialog, .jm-stack, .jm-screen, [data-jm-modal-content], [data-jm-modal-body], [data-jm-modal-close], [data-jm-opener]'));
        static::assertSame('/jmonitor/_fragment/dashboards/php?period=6h', $main->attr('data-jm-fragment-url'));
        static::assertSame(['php', 'PHP'], [$main->filter('.jm-tabpage > .jm-modal__head')->attr('data-jm-component'), $main->filter('h1#jm-tab-title')->text()]);
        static::assertSame(['PHP'], $crawler->filter('h1')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $main->filter('form[action="/jmonitor/_action/dashboards/php"] button#jm-tab-action-refresh'));
        static::assertContains('Config', $main->filter('section.jm-dcard > .jm-card__head > h3.jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $crawler->filter('.jm-header [data-jm-slot="alerts"]'));
        static::assertCount(1, $main->filter('template[data-jm-slot-content="alerts"]'));

        $period = $crawler->filter('.jm-toolbar .jm-period');
        $items = $period->filter('.jm-segmented__item');

        static::assertSame('The stack is read live', $period->attr('title'));
        static::assertGreaterThan(1, $items->count());
        static::assertCount($items->count(), $period->filter('a[aria-disabled="true"]'));
        static::assertCount(0, $period->filter('a[href], a[data-jm-period]'));
        static::assertSame(['6h'], $period->filter('a[aria-current]')->each(static fn(Crawler $item): string => $item->text()));
        static::assertCount(0, $crawler->filter('.jm-toolbar__note'));

        static::assertCount(1, $crawler->filter('.jm-toolbar [data-jm-tv-toggle]'));
        static::assertCount(1, $crawler->filter('main[data-jm-tv-plain] > [data-jm-tv-head]'));
        static::assertCount(0, $client->request('GET', '/jmonitor/')->filter('main[data-jm-tv-plain], .jm-period a[aria-disabled]'));
    }

    public function testTheDashboardOfTheServerKeepsItsPeriodWhichItsCurvesFollow(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/dashboards/system?period=6h');
        $period = $crawler->filter('.jm-toolbar .jm-period');

        static::assertResponseIsSuccessful();
        static::assertSame('jm-period', $period->attr('class'));
        static::assertCount(0, $period->filter('a[aria-disabled]'));
        static::assertSame(['6h'], $period->filter('a[aria-current]')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('/jmonitor/dashboards/system?period=24h', $period->filter('a[data-jm-period="24h"]')->attr('href'));
        static::assertSame('/jmonitor/_fragment/dashboards/system?period=6h', $crawler->filter('main#jm-main')->attr('data-jm-fragment-url'));
    }

    public function testTheFragmentOfADashboardIsItsFrameAndWhatTheTopBarTells(): void
    {
        $client = $this->client();

        $client->request('GET', '/jmonitor/_fragment/dashboards/php');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringNotContainsString('<html', $html);
        $fragment = new Crawler($html);
        static::assertCount(1, $fragment->filter('.jm-tabpage > .jm-modal__head[data-jm-component="php"]'));
        static::assertSame(['PHP'], $fragment->filter('h1')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $fragment->filter('.jm-screen, .jm-stack, [data-jm-modal-content], [data-jm-modal-body], [data-jm-modal-close]'));
        static::assertCount(1, $fragment->filter('template[data-jm-slot-content="alerts"]'));
    }

    public function testADashboardIsReadAgainAndComesBackToItsPage(): void
    {
        $client = $this->client();

        $client->request('POST', '/jmonitor/_action/dashboards/php', ['action' => 'refresh', 'period' => '6h'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/dashboards/php?period=6h');

        $client->request('POST', '/jmonitor/_action/dashboards/php', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $client->request('POST', '/jmonitor/_action/dashboards/php', ['action' => 'forget'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);
    }

    public function testOnlyADetectedComponentHasADashboard(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        self::answerCommands($client);

        foreach (['/jmonitor/dashboards/nginx' => 200, '/jmonitor/dashboards/apache' => 404, '/jmonitor/_fragment/dashboards/apache' => 404, '/jmonitor/dashboards/memcached' => 404, '/jmonitor/dashboards/php/x' => 404] as $url => $status) {
            $client->request('GET', $url, server: self::NGINX);
            static::assertResponseStatusCodeSame($status, $url);
        }

        $client->request('POST', '/jmonitor/_action/dashboards/apache', ['action' => 'refresh'], server: self::NGINX + self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);

        static::assertCount(1, $client->request('GET', '/jmonitor/dashboards', server: self::NGINX)->filter('.jm-stack'), 'the address of the dashboards is the Overview');
    }

    public function testTheConnectionsOfADashboardLeadToItsPage(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);

        $crawler = $client->request('GET', '/jmonitor/dashboards/mysql?connection=reports');

        static::assertResponseIsSuccessful();
        static::assertSame('/jmonitor/_fragment/dashboards/mysql?connection=reports', $crawler->filter('main#jm-main')->attr('data-jm-fragment-url'));
        static::assertSame(
            ['/jmonitor/dashboards/mysql?connection=main', '/jmonitor/dashboards/mysql?connection=reports'],
            $crawler->filter('.jm-instances__item')->each(static fn(Crawler $item): string => (string) $item->attr('href')),
        );
        static::assertSame(['reports'], $crawler->filter('.jm-instances__item[aria-current] .jm-instances__name')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('/jmonitor/_action/dashboards/mysql', $crawler->filter('form.jm-modal__action')->attr('action'));
        static::assertSame('reports', $crawler->filter('form.jm-modal__action input[name="connection"]')->attr('value'));
    }

    public function testTheRowOfTabsShowsTheOverviewThenTheComponentsTheBrowserPinned(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/?period=6h');
        $row = $crawler->filter('nav.jm-tabs[data-jm-slot="tabs"]');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('header.jm-header + nav.jm-tabs + main#jm-main'));
        static::assertSame(['jm-tab-overview', 'jm-tab-system', 'jm-tab-php', 'jm-tab-symfony'], $row->filter('.jm-tabs__list a')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertSame([], self::shownTabs($crawler), 'nothing is pinned yet');
        static::assertSame(['Overview'], $row->filter('a[aria-current="page"]')->each(static fn(Crawler $tab): string => $tab->text()));
        static::assertSame('/jmonitor/?period=6h', $row->filter('#jm-tab-overview')->attr('href'));
        static::assertSame('/jmonitor/dashboards/php?period=6h', $row->filter('#jm-tab-php')->attr('href'));
        static::assertSame('jm-tabs-menu', $row->filter('button#jm-tabs-add')->attr('popovertarget'));
        static::assertSame(
            ['jm-tabs-pin-system' => 'false', 'jm-tabs-pin-php' => 'false', 'jm-tabs-pin-symfony' => 'false'],
            array_column($row->filter('#jm-tabs-menu[popover] button[role="switch"]')->each(static fn(Crawler $switch): array => [$switch->attr('id'), $switch->attr('aria-checked')]), 1, 0),
        );
        static::assertSame(['Server', 'PHP', 'Symfony'], $row->filter('#jm-tabs-menu .jm-tabmenu__name')->each(static fn(Crawler $name): string => $name->text()));

        $client->getCookieJar()->set(new Cookie('jmonitor_tabs', 'symfony.memcached.apache.php.PHP.php'));
        $crawler = $client->request('GET', '/jmonitor/');
        $row = $crawler->filter('nav.jm-tabs');

        static::assertSame(['symfony', 'php'], self::shownTabs($crawler), 'in the order they were pinned, without a name that is unknown nor a component that is not detected');
        static::assertSame(['Server', 'PHP', 'Symfony'], $row->filter('#jm-tabs-menu .jm-tabmenu__name')->each(static fn(Crawler $name): string => $name->text()), 'the menu keeps the order of the stack');
        static::assertSame(
            ['jm-tabs-pin-system' => 'false', 'jm-tabs-pin-php' => 'true', 'jm-tabs-pin-symfony' => 'true'],
            array_column($row->filter('#jm-tabs-menu button[role="switch"]')->each(static fn(Crawler $switch): array => [$switch->attr('id'), $switch->attr('aria-checked')]), 1, 0),
        );

        $tab = $row->filter('#jm-tab-php');
        $tone = (string) $crawler->filter('.jm-pill[data-jm-component="php"]')->attr('data-jm-verdict');
        static::assertSame(['ok' => 'Healthy', 'warn' => 'Warning', 'bad' => 'Critical', 'unknown' => 'Unknown'][$tone], $tab->filter('.jm-visually-hidden')->text());
        static::assertCount(1, $tab->filter('.jm-tabs__dot.jm-card__dot--' . $tone . '[aria-hidden="true"]'));
        static::assertSame('PHP ' . $tab->filter('.jm-visually-hidden')->text(), $tab->text());
    }

    public function testTheTabDisplayedIsTheCurrentOneEvenWhenItIsNotPinned(): void
    {
        $client = $this->client();
        $client->getCookieJar()->set(new Cookie('jmonitor_tabs', 'symfony'));

        $crawler = $client->request('GET', '/jmonitor/dashboards/symfony');

        static::assertSame(['symfony'], self::shownTabs($crawler));
        static::assertSame(['jm-tab-symfony'], $crawler->filter('.jm-tabs a[aria-current="page"]')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertSame(['symfony', null, ''], self::pinButton($crawler->filter('button#jm-tab-action-pin')));
        static::assertCount(0, $crawler->filter('[data-jm-modal-close]'));

        $crawler = $client->request('GET', '/jmonitor/dashboards/php');

        static::assertSame(['symfony', 'php'], self::shownTabs($crawler));
        static::assertSame(['jm-tab-php'], $crawler->filter('.jm-tabs a[aria-current="page"]')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertSame(['php', '', null], self::pinButton($crawler->filter('button#jm-tab-action-pin')));

        $fragment = $client->request('GET', '/jmonitor/_fragment/dashboards/php');

        static::assertSame(['jm-tab-php'], $fragment->filter('template[data-jm-slot-content="tabs"] a[aria-current="page"]')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertSame(['php', '', null], self::pinButton($fragment->filter('button#jm-tab-action-pin')));
    }

    public function testTheModalOfADetectedComponentPinsItAsATab(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        self::answerCommands($client);
        $client->getCookieJar()->set(new Cookie('jmonitor_tabs', 'nginx'));

        $crawler = $client->request('GET', '/jmonitor/stack/nginx', server: self::NGINX);

        static::assertResponseIsSuccessful();
        static::assertSame(['Overview'], $crawler->filter('.jm-tabs a[aria-current="page"]')->each(static fn(Crawler $tab): string => $tab->text()));
        static::assertSame(['nginx', null, ''], self::pinButton($crawler->filter('#jm-modal button#jm-modal-action-pin')));
        static::assertCount(1, $crawler->filter('#jm-modal form.jm-modal__action + #jm-modal-action-pin + #jm-modal-close'));

        $fragment = $client->request('GET', '/jmonitor/_fragment/stack/php', server: self::NGINX);

        static::assertSame(['php', '', null], self::pinButton($fragment->filter('button#jm-modal-action-pin')));
        static::assertCount(0, $fragment->filter('template[data-jm-slot-content], .jm-tabs'));

        foreach (['/jmonitor/_fragment/stack/apache', '/jmonitor/_fragment/jmonitor', '/jmonitor/_fragment/requests'] as $url) {
            $client->request('GET', $url, server: self::NGINX);
            static::assertResponseIsSuccessful();
            static::assertCount(0, $client->getCrawler()->filter('[data-jm-pin]'), $url);
        }
    }

    public function testTheFragmentOfTheOverviewBringsTheRowOfTabs(): void
    {
        $client = $this->client();
        $client->getCookieJar()->set(new Cookie('jmonitor_tabs', 'php'));

        $page = $client->request('GET', '/jmonitor/')->filter('nav[data-jm-slot="tabs"]');
        $fragment = $client->request('GET', '/jmonitor/_fragment?cards=1')->filter('template[data-jm-slot-content="tabs"]');

        static::assertSame(['jm-tab-overview', 'jm-tab-php', 'jm-tab-system', 'jm-tab-symfony'], $fragment->filter('.jm-tabs__list a')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertSame(['php'], $fragment->filter('[data-jm-pinnable]')->reduce(static fn(Crawler $tab): bool => $tab->attr('hidden') === null)->each(static fn(Crawler $tab): string => (string) $tab->attr('data-jm-pinnable')));
        static::assertSame(
            $page->filter('a, button')->each(static fn(Crawler $control): string => (string) $control->attr('id')),
            $fragment->filter('a, button')->each(static fn(Crawler $control): string => (string) $control->attr('id')),
        );
    }

    public function testUnknownDetailsAreNotFound(): void
    {
        $client = $this->client();

        foreach (['/jmonitor/stack/memcached', '/jmonitor/stack/php/x', '/jmonitor/_fragment/stack/memcached'] as $url) {
            $client->request('GET', $url);
            static::assertResponseStatusCodeSame(404, $url);
        }

        $client->request('POST', '/jmonitor/_action/stack/memcached', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'forget'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);
    }

    public function testTheFragmentOfAComponentIsItsModalAlone(): void
    {
        $client = $this->client();

        $client->request('GET', '/jmonitor/_fragment/stack/php');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringNotContainsString('<html', $html);
        $fragment = new Crawler($html);
        static::assertSame('/jmonitor/_fragment/stack/php', $fragment->filter('.jm-modal__frame[data-jm-modal-content="php"]')->attr('data-jm-fragment-url'));
        static::assertCount(0, $fragment->filter('.jm-screen, .jm-stack, h1'));
        static::assertCount(1, $fragment->filter('[data-jm-component="php"]'));
        static::assertContains('Config', $fragment->filter('.jm-dcard .jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['PHP'], $fragment->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testTheModalOfAnApplicationScreenBuildsNothingOfTheStack(): void
    {
        $client = $this->client(['internals' => true]);
        $client->disableReboot();

        $client->request('GET', '/jmonitor/_fragment/requests');
        static::assertResponseIsSuccessful();

        $container = $client->getKernel()->getContainer();
        foreach ([ComponentRegistry::class, SnapshotProvider::class, LocalStackReader::class, CacheProbe::class, SystemDetector::class, PhpDetector::class, SymfonyDetector::class, StackChecks::class] as $id) {
            static::assertFalse($container->initialized($id), $id);
        }
        static::assertFalse($container->initialized('jmonitor.stack.cache'));
    }

    public function testAnEndpointReadFromAMissingVariableLeavesTheWebServerOutNotTheApplication(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => ['nginx' => ['endpoint' => '%env(NOPE)%']]], 'fakeWebServer' => 'nginx']);
        $client->disableReboot();

        $crawler = $client->request('GET', '/jmonitor/', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        static::assertCount(1, $crawler->filter('.jm-pill[data-jm-component="php"]'));
        static::assertCount(0, $crawler->filter('[data-jm-component="nginx"]'));
        static::assertSame(0, self::statusPages($client)->calls);
    }

    public function testTheStackOffReadsNoStatusPage(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => false], 'fakeWebServer' => 'nginx']);
        $client->disableReboot();

        $client->request('GET', '/jmonitor/stack', server: self::NGINX);
        static::assertResponseStatusCodeSame(404);
        $client->request('GET', '/jmonitor/requests', server: self::NGINX);
        static::assertResponseIsSuccessful();

        static::assertSame(0, self::statusPages($client)->calls);
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>, string, string}>
     */
    public static function webServers(): iterable
    {
        yield 'FrankenPHP' => ['frankenphp', 'FrankenPHP', [], 'http://localhost:2019/metrics', 'Workers · index.php'];
        yield 'Apache' => ['apache', 'Apache', [], 'http://localhost/server-status?auto', 'Workers'];
        yield 'Nginx' => ['nginx', 'Nginx', self::NGINX, 'http://localhost/nginx_status', 'Config'];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('webServers')]
    public function testEachWebServerHasItsPillAndItsModal(string $id, string $label, array $server, string $statusPage, string $section): void
    {
        $client = $this->client(['fakeWebServer' => $id]);
        $client->disableReboot();
        self::answerCommands($client);

        $client->request('GET', '/jmonitor/', server: $server);
        $crawler = $client->request('GET', '/jmonitor/?rest=1', server: $server);

        static::assertResponseStatusCodeSame(200);
        $pill = $crawler->filter('.jm-pill[data-jm-component="' . $id . '"]');
        static::assertCount(1, $pill);
        static::assertSame(['a', '/jmonitor/stack/' . $id . '?period=1h', 'jm-component-' . $id, $label], [$pill->nodeName(), $pill->attr('href'), $pill->attr('id'), $pill->filter('.jm-pill__name')->text()]);
        static::assertContains($pill->attr('data-jm-verdict'), ['ok', 'warn', 'bad']);
        static::assertSame('jm-pill jm-pill--' . $pill->attr('data-jm-verdict'), $pill->attr('class'));
        static::assertStringNotContainsString('Reading…', $pill->text());
        static::assertSame([$statusPage], self::statusPages($client)->urls);
        static::assertStringNotContainsString('serving this page', implode(' ', self::notDetected($crawler)));
        static::assertArrayNotHasKey('Web server', self::notDetected($crawler));

        $crawler = $client->request('GET', '/jmonitor/stack/' . $id, server: $server);

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — ' . $label, $crawler->filter('title')->text());
        $modal = $crawler->filter('dialog#jm-modal[open]');
        static::assertSame([$id, $label], [$modal->filter('.jm-modal__head')->attr('data-jm-component'), $modal->filter('h2#jm-modal-title')->text()]);
        static::assertContains($section, $modal->filter('.jm-fbox__title, .jm-panel__title, .jm-dcard .jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame([$statusPage], self::statusPages($client)->urls, 'the page and its modal read the status page once');
    }

    public function testWithoutAWebServerTheNotDetectedPillSaysSoOnce(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/');

        static::assertSame('FrankenPHP, Apache and Nginx were not found serving this page.', self::notDetected($crawler)['Web server'] ?? null);
        static::assertStringNotContainsString('is not serving this page', implode(' ', self::notDetected($crawler)));
        static::assertSame([], array_intersect(['FrankenPHP', 'Apache', 'Nginx'], array_keys(self::notDetected($crawler))));
        static::assertSame('Not detected Web server', $crawler->filter('#jm-absent-web-server')->text());
    }

    public function testAWorkerScriptNameIsEscaped(): void
    {
        $client = $this->client(['fakeWebServer' => 'frankenphp']);
        $client->disableReboot();
        self::answerCommands($client);
        self::statusPages($client)->replace('worker="/app/public/index.php"', 'worker="<b>x"');

        $client->request('GET', '/jmonitor/stack/frankenphp');
        $crawler = $client->request('GET', '/jmonitor/stack/frankenphp');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseStatusCodeSame(200);
        static::assertSame(['Workers · <b>x', 'Workers · api'], $crawler->filter('dialog#jm-modal section.jm-dcard[id^="jm-detail-workers-"]')->each(static fn(Crawler $card): ?string => $card->attr('aria-label')));
        static::assertSame(['Workers · <b>x', 'Workers · api'], $crawler->filter('dialog#jm-modal section.jm-dcard[id^="jm-detail-workers-"] .jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertStringContainsString('&lt;b&gt;x', $html);
        static::assertStringNotContainsString('<b>x', $html);
    }

    public function testAStatusPageAnsweredByTheApplicationGivesAnUnknownPillAndAnInformativeCheck(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        self::answerCommands($client);
        self::statusPages($client)->answerAsTheApplication();

        $client->request('GET', '/jmonitor/', server: self::NGINX);
        $crawler = $client->request('GET', '/jmonitor/?rest=1', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        $pill = $crawler->filter('.jm-pill[data-jm-component="nginx"]');
        static::assertCount(1, $pill);
        static::assertSame(['unknown', 'jm-pill jm-pill--unknown', 'Unknown'], [$pill->attr('data-jm-verdict'), $pill->attr('class'), $pill->filter('.jm-visually-hidden')->first()->text()]);
        static::assertSame('1.26.2', $pill->filter('.jm-pill__version')->text(), 'the version is read apart from the status page');
        static::assertSame('The Nginx status page could not be read', $pill->attr('title'));
        static::assertSame($pill->attr('title'), $pill->filter('.jm-visually-hidden')->last()->text());
        static::assertStringNotContainsString('answered HTTP 404', (string) $client->getResponse()->getContent(), 'the technical cause stays in the modal');

        $detail = $client->request('GET', '/jmonitor/stack/nginx', server: self::NGINX)->filter('dialog#jm-modal[open]');

        $check = $detail->filter('.jm-cchecks li[data-jm-check="nginx.failed"][data-jm-severity="info"]');
        static::assertCount(1, $check, 'the modal keeps the Info check, with its cause in view');
        static::assertSame(['jm-ccheck jm-ccheck--info', 'Info'], [$check->attr('class'), trim($check->filter('.jm-ccheck__title > .jm-visually-hidden')->text())]);
        static::assertSame('Info The Nginx status page could not be read', $check->filter('.jm-ccheck__title')->text());
        static::assertSame('nginx.failed', $check->filter('code.jm-ccheck__id')->text());
        static::assertStringContainsString('http://localhost/nginx_status answered HTTP 404: it is not a status page.', $check->filter('p.jm-ccheck__cause')->text());
        static::assertSame('Nginx', $detail->filter('h2#jm-modal-title')->text());
        static::assertSame('1.26.2', $detail->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));

        for ($i = 0; $i < 5; ++$i) {
            $client->request('GET', '/jmonitor/_fragment', server: self::NGINX);
            static::assertResponseIsSuccessful();
        }

        static::assertSame(1, self::statusPages($client)->calls);
    }

    public function testWithoutTheNginxCommandThePillKeepsTheVersionOfTheServerSoftware(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        $runner = $client->getContainer()->get(FakeProcessRunner::class);
        static::assertInstanceOf(FakeProcessRunner::class, $runner);
        $runner->answer(null, 'sh: nginx: not found', 127);

        $client->request('GET', '/jmonitor/', server: self::NGINX);
        $crawler = $client->request('GET', '/jmonitor/?rest=1', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        static::assertSame('1.26.2', $crawler->filter('.jm-pill[data-jm-component="nginx"] .jm-pill__version')->text());
        static::assertCount(0, $client->request('GET', '/jmonitor/stack/nginx', server: self::NGINX)->filter('[data-jm-check="nginx.config.failed"]'));
    }

    public function testTheModalOfAWebServerThatDoesNotServeThePageSaysSo(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        self::answerCommands($client);

        $crawler = $client->request('GET', '/jmonitor/stack/apache', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — Apache', $crawler->filter('title')->text());
        $modal = $crawler->filter('dialog#jm-modal[open]');
        static::assertSame('Apache', $modal->filter('h2#jm-modal-title')->text());
        static::assertSame('Apache is not part of this stack', $modal->filter('.jm-notice__title strong')->text());
        static::assertSame('Apache is not serving this page.', $modal->filter('.jm-notice__text')->text());
        static::assertSame([], preg_grep('/server-status/', self::statusPages($client)->urls), 'the status page of Apache is not asked');
    }

    public function testThePageShowsOneMysqlPillForTheTwoConnections(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);

        $client->request('GET', '/jmonitor/');
        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '.jm-pill[data-jm-component="mysql"]:not([data-jm-verdict="unknown"])');

        static::assertResponseIsSuccessful();
        $pill = $crawler->filter('[data-jm-component^="mysql"]');
        static::assertCount(1, $pill);
        static::assertSame('MySQL', $pill->filter('.jm-pill__name')->text());
        static::assertSame(['/jmonitor/stack/mysql?period=1h&connection=main', 'jm-component-mysql'], [$pill->attr('href'), $pill->attr('id')]);
        static::assertMatchesRegularExpression('/^(MariaDB )?\d+\.\d+/', $pill->filter('.jm-pill__version')->text());
        static::assertCount(0, $crawler->filter('.jm-pills .jm-card__more'));
    }

    public function testTheModalOfTheSecondConnectionShowsItsDatabase(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);
        $database = trim((string) parse_url((string) getenv(self::MYSQL_URL), \PHP_URL_PATH), '/');

        $client->request('GET', '/jmonitor/stack/mysql?connection=reports');
        $crawler = self::requestUntil($client, '/jmonitor/stack/mysql?connection=reports&rest=1', 'section.jm-dcard[aria-label="Database · ' . $database . '"]');
        $url = (string) getenv(self::MYSQL_URL);
        $product = stripos((string) DriverManager::getConnection(ConnectionProvider::parse($url))->fetchOne('SELECT VERSION()'), 'mariadb') !== false ? 'MariaDB' : 'MySQL';

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — MySQL', $crawler->filter('title')->text());
        $modal = $crawler->filter('dialog#jm-modal[open]');
        static::assertCount(1, $crawler->filter('[data-jm-component="mysql.reports"]'));
        static::assertSame(
            [$product . ' information', 'Config', 'Version', 'Database · ' . $database, 'Connections', 'Queries', 'InnoDB buffer pool'],
            $modal->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')),
        );
        static::assertCount(0, $modal->filter('.jm-fbox'));
        static::assertSame('MySQL · reports', $modal->filter('.jm-modal__head[data-jm-component="mysql.reports"] > h2#jm-modal-title')->text());
        $notes = $modal->filter('.jm-modal__note')->each(static fn(Crawler $note): string => $note->text());
        static::assertSame(1, \count($notes), 'the version and the address are in the cards');
        static::assertMatchesRegularExpression('/^read /', $notes[0]);
        static::assertMatchesRegularExpression('/^\d+\.\d+/', (string) $modal->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertSame(parse_url($url, \PHP_URL_HOST) . ':' . (parse_url($url, \PHP_URL_PORT) ?? 3306), $modal->filter('#jm-detail-information [data-jm-figure="Address"]')->attr('data-jm-value'));
        static::assertMatchesRegularExpression('/^\d+.(s|min|h|d)\b/u', (string) $modal->filter('#jm-detail-information [data-jm-figure="Uptime"]')->attr('data-jm-value'), 'the server says when it started');
        static::assertMatchesRegularExpression('#^\d+(\.\d)?\x{00A0}%$#u', (string) $modal->filter('#jm-detail-connections [data-jm-figure="Connection usage"]')->attr('data-jm-value'));
        static::assertMatchesRegularExpression('#^[\d,]+\x{00A0}/\x{00A0}[\d,]+$#u', $modal->filter('#jm-detail-connections [data-jm-figure="Connection usage"] .jm-dgauge__detail')->text(normalizeWhitespace: false));
        static::assertCount(0, $modal->filter('#jm-detail-connections .jm-dbar, #jm-detail-innodb .jm-dbar'), 'no bar repeats the share of an arc');
        static::assertCount(2, $modal->filter('.jm-modal__aside > section.jm-dcard'), 'the information and the settings stand beside the rest');
        static::assertCount(0, $modal->filter('.jm-state, .jm-notice'), 'neither an empty state nor a notice stands for the slowest queries');

        $selector = $modal->filter('.jm-modal__body > .jm-modal__nav [data-jm-instances]');
        static::assertSame(['Databases'], $selector->filter('nav')->each(static fn(Crawler $row): string => (string) $row->attr('aria-label')));
        static::assertSame(['/jmonitor/stack/mysql?connection=main', '/jmonitor/stack/mysql?connection=reports'], $selector->filter('a')->each(static fn(Crawler $link): string => (string) $link->attr('href')));
        static::assertSame(['/jmonitor/_fragment/stack/mysql?connection=main', '/jmonitor/_fragment/stack/mysql?connection=reports'], $selector->filter('a')->each(static fn(Crawler $link): string => (string) $link->attr('data-jm-modal')));
        static::assertSame('reports', $selector->filter('a[aria-current="true"] .jm-instances__name')->text());
        static::assertSame('/jmonitor/_fragment/stack/mysql?connection=reports', $modal->filter('.jm-modal__frame')->attr('data-jm-fragment-url'));
        static::assertSame('reports', $modal->filter('form[action="/jmonitor/_action/stack/mysql"] input[name="connection"]')->attr('value'));

        $client->request('GET', '/jmonitor/_fragment/stack/mysql?connection=reports');
        static::assertResponseIsSuccessful();
        static::assertCount(1, (new Crawler((string) $client->getResponse()->getContent()))->filter('[data-jm-component="mysql.reports"]'));

        $client->request('POST', '/jmonitor/_action/stack/mysql', ['action' => 'refresh', 'connection' => 'reports'], server: self::SAME_ORIGIN);
        static::assertResponseRedirects('/jmonitor/stack/mysql?connection=reports');
    }

    public function testADeadMysqlIsCriticalAndTheNextDisplayDoesNotWait(): void
    {
        self::needsMysql();
        $client = $this->client([
            'internals' => true,
            'connections' => ['dead' => ['url' => 'mysql://jmonitor:jmonitor@127.0.0.1:1/jmonitor']],
            'jmonitor' => ['stack' => ['system' => false, 'php' => false]],
        ]);

        $client->request('GET', '/jmonitor/');
        $client->request('GET', '/jmonitor/_fragment');
        static::assertResponseIsSuccessful();
        static::assertTrue($client->getKernel()->getContainer()->initialized('doctrine.dbal.dead_connection'), 'the server was tried once');

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertFalse($client->getKernel()->getContainer()->initialized('doctrine.dbal.dead_connection'), 'the failure is kept: nothing is tried again');
        $pill = $crawler->filter('.jm-pill[data-jm-component="mysql"]');
        static::assertSame(['bad', 'jm-pill jm-pill--bad', '/jmonitor/stack/mysql?period=1h&connection=dead', 'MySQL cannot be reached'], [$pill->attr('data-jm-verdict'), $pill->attr('class'), $pill->attr('href'), $pill->attr('title')]);
        static::assertSame('Critical MySQL MySQL cannot be reached', $pill->text());
        static::assertStringNotContainsString('Connection refused', (string) $client->getResponse()->getContent(), 'the technical cause stays in the modal');
        static::assertCount(0, $crawler->filter('.jm-srv'), 'without the server, the stack stands alone');

        $crawler = $client->request('GET', '/jmonitor/stack/mysql?connection=dead');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('dialog#jm-modal[open]');
        $head = $modal->filter('.jm-modal__head[data-jm-component="mysql.dead"]');
        static::assertSame(['bad', null, null], [$head->attr('data-jm-verdict'), $head->attr('data-jm-reading'), $head->attr('data-jm-read-at')]);
        static::assertSame('MySQL · dead', $head->filter('h2#jm-modal-title')->text());
        static::assertSame(['127.0.0.1:1'], $head->filter('.jm-modal__note')->each(static fn(Crawler $note): string => $note->text()));
        $check = $modal->filter('.jm-cchecks li[data-jm-check="mysql.failed"]');
        static::assertSame(['bad', 'jm-ccheck jm-ccheck--bad', 'Critical'], [$check->attr('data-jm-severity'), $check->attr('class'), trim($check->filter('.jm-ccheck__title > .jm-visually-hidden')->text())]);
        static::assertSame('Critical MySQL cannot be reached', $check->filter('.jm-ccheck__title')->text());
        static::assertStringContainsString('Connection refused', $check->filter('p.jm-ccheck__cause')->text(), 'the cause is in view');
        static::assertCount(1, $modal->filter('[data-jm-check]'));
        static::assertCount(0, $modal->filter('.jm-fbox, .jm-dcard, table, .jm-notice, .jm-state'), 'the head and the card of the check, nothing else');
        static::assertFalse($client->getKernel()->getContainer()->initialized('doctrine.dbal.dead_connection'));
    }

    public function testADeadMysqlWhoseFailureIsIgnoredStillSaysWhyOnItsPill(): void
    {
        self::needsMysql();
        $client = $this->client([
            'connections' => ['dead' => ['url' => 'mysql://jmonitor:jmonitor@127.0.0.1:1/jmonitor']],
            'jmonitor' => ['ignore_checks' => ['mysql.failed'], 'stack' => ['system' => false, 'php' => false]],
        ]);

        $client->request('GET', '/jmonitor/');
        $client->request('GET', '/jmonitor/_fragment');
        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        $pill = $crawler->filter('.jm-pill[data-jm-component="mysql"]');
        static::assertSame(['unknown', 'jm-pill jm-pill--unknown', 'MySQL could not be read'], [$pill->attr('data-jm-verdict'), $pill->attr('class'), $pill->attr('title')]);
        static::assertSame('Unknown MySQL MySQL could not be read', $pill->text());
    }

    public function testADeadPostgresqlSaysWhyOnItsPillAndInTheModalOfEachOfItsConnections(): void
    {
        if (!\is_string(getenv(self::PGSQL_URL))) {
            static::markTestSkipped(self::PGSQL_URL . ' is not set.');
        }
        $dead = ['url' => 'postgresql://jmonitor:jmonitor@127.0.0.1:1/jmonitor', 'server_version' => '17'];
        $client = $this->client([
            'connections' => ['first' => $dead, 'second' => $dead],
            'jmonitor' => ['stack' => ['system' => false, 'php' => false]],
        ]);

        $client->request('GET', '/jmonitor/');
        $client->request('GET', '/jmonitor/_fragment');
        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        $pill = $crawler->filter('[data-jm-component^="postgresql"]');
        static::assertCount(1, $pill, 'one pill for the two connections');
        static::assertSame(['bad', 'PostgreSQL cannot be reached', '/jmonitor/stack/postgresql?period=1h&connection=first'], [$pill->attr('data-jm-verdict'), $pill->attr('title'), $pill->attr('href')]);

        foreach (['first', 'second'] as $connection) {
            $modal = $client->request('GET', '/jmonitor/stack/postgresql?connection=' . $connection)->filter('dialog#jm-modal[open]');

            static::assertResponseIsSuccessful();
            static::assertSame('bad', $modal->filter('.jm-modal__head[data-jm-component="postgresql.' . $connection . '"]')->attr('data-jm-verdict'), $connection);
            $check = $modal->filter('.jm-cchecks li[data-jm-check="postgresql.failed"]');
            static::assertSame(['bad', 'Critical PostgreSQL cannot be reached'], [$check->attr('data-jm-severity'), $check->filter('.jm-ccheck__title')->text()], $connection);
            static::assertNotSame('', $check->filter('p.jm-ccheck__cause')->text(), $connection);
            static::assertCount(0, $modal->filter('.jm-dcard, .jm-fbox, table'), $connection);
        }
    }

    public function testAConnectionInErrorBeyondTheEightReadGivesItsToneToThePillWhichOpensIt(): void
    {
        if (!\is_string(getenv(self::PGSQL_URL))) {
            static::markTestSkipped(self::PGSQL_URL . ' is not set.');
        }
        $names = array_map(static fn(int $i): string => 'pg_' . $i, range(1, 8));
        $client = $this->client([
            'connections' => array_fill_keys($names, ['url' => '%env(' . self::PGSQL_URL . ')%', 'server_version' => '17']),
            'jmonitor' => ['stack' => ['system' => false, 'php' => false, 'symfony' => false, 'postgresql' => ['connections' => [...$names, 'ghost']]]],
        ]);

        $client->request('GET', '/jmonitor/');
        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '.jm-stack:not([data-jm-reading]) .jm-pill[data-jm-component="postgresql"]');

        static::assertResponseIsSuccessful();
        $pill = $crawler->filter('.jm-pill[data-jm-component]');
        static::assertSame(['postgresql'], $pill->each(static fn(Crawler $pill): string => (string) $pill->attr('data-jm-component')));
        static::assertSame(['a', '/jmonitor/stack/postgresql?period=1h&connection=ghost', 'warn', 'PostgreSQL is not available'], [$pill->nodeName(), $pill->attr('href'), $pill->attr('data-jm-verdict'), $pill->attr('title')]);
        static::assertStringNotContainsString('Reading…', $pill->text());
        static::assertCount(0, $crawler->filter('.jm-pills .jm-card__more'), 'the connection shown is not one more');

        $modal = $client->request('GET', '/jmonitor/stack/postgresql?connection=ghost')->filter('dialog#jm-modal[open]');

        static::assertResponseIsSuccessful();
        $check = $modal->filter('.jm-cchecks li[data-jm-check="postgresql.failed"]');
        static::assertSame(['warn', 'Warning PostgreSQL is not available', 'Unknown Doctrine connection "ghost".'], [$check->attr('data-jm-severity'), $check->filter('.jm-ccheck__title')->text(), $check->filter('p.jm-ccheck__cause')->text()]);
    }

    public function testTheDetailOfMysqlIsNotRecorded(): void
    {
        $client = $this->client(['connections' => self::twoConnections(), 'jmonitor' => ['recording' => ['flush_interval' => 1]]]);

        $client->request('GET', '/jmonitor/stack/mysql?connection=main');
        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/jmonitor/stack/mysql?connection=main&rest=1');
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/jmonitor/_fragment/stack/mysql?connection=main');
        $client->request('GET', '/hello/world');

        $requests = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"]');
        static::assertCount(1, $requests->filter('tr[data-jm-route="GET app_hello"]'));
        static::assertSame([], preg_grep('/jmonitor/', $requests->filter('tr[data-jm-route]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-route'))));

        $queries = $client->request('GET', '/jmonitor/queries')->filter('.jm-screen')->text();
        foreach (['GLOBAL STATUS', 'GLOBAL VARIABLES', 'performance_schema', 'information_schema'] as $sql) {
            static::assertStringNotContainsStringIgnoringCase($sql, $queries);
        }
    }

    public function testThePostgresqlModalIsServed(): void
    {
        if (!\is_string(getenv(self::PGSQL_URL))) {
            static::markTestSkipped(self::PGSQL_URL . ' is not set.');
        }
        $client = $this->client(['connections' => ['shop' => ['url' => '%env(' . self::PGSQL_URL . ')%', 'server_version' => '17']]]);

        $client->request('GET', '/jmonitor/stack/postgresql?connection=shop');
        self::requestUntil($client, '/jmonitor/stack/postgresql?connection=shop&rest=1', 'section.jm-dcard[aria-label^="Tables"]');
        $crawler = self::requestUntil($client, '/jmonitor/stack/postgresql?connection=shop&rest=1', '.jm-modal__frame:not([data-jm-reading]) section.jm-dcard[aria-label^="Tables"]');

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — PostgreSQL', $crawler->filter('title')->text());
        $modal = $crawler->filter('dialog#jm-modal[open]');
        $head = $modal->filter('.jm-modal__head[data-jm-component="postgresql.shop"]');
        static::assertCount(1, $head);
        static::assertSame('PostgreSQL · shop', $head->filter('h2#jm-modal-title')->text());
        static::assertCount(1, $head->filter('.jm-modal__note'), 'the version and the address are in the cards');
        $url = (string) getenv(self::PGSQL_URL);
        static::assertMatchesRegularExpression('/^\d+\.\d+$/', (string) $modal->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertSame(parse_url($url, \PHP_URL_HOST) . ':' . (parse_url($url, \PHP_URL_PORT) ?? 5432), $modal->filter('#jm-detail-information [data-jm-figure="Address"]')->attr('data-jm-value'));
        $titles = $modal->filter('section.jm-dcard')->each(static fn(Crawler $section): string => (string) $section->attr('aria-label'));
        static::assertSame(
            ['PostgreSQL information', 'Config', 'Version', 'Database · ' . ltrim((string) parse_url($url, \PHP_URL_PATH), '/'), 'Connections', 'Transactions', 'Shared buffers'],
            \array_slice($titles, 0, 7),
            'the settings stand beside the rest, with the checks',
        );
        static::assertStringStartsWith('Tables · ', $titles[7]);
        static::assertCount(8, $titles);
        static::assertSame(
            ['Connection usage', 'This database', 'Other databases', 'Active', 'Idle', 'Idle in a transaction', 'Blocked sessions', 'Oldest transaction', 'Hidden sessions'],
            $modal->filter('#jm-detail-connections [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')),
        );
        static::assertMatchesRegularExpression('/^\d+.(s|min|h|d)\b/u', (string) $modal->filter('#jm-detail-information [data-jm-figure="Uptime"]')->attr('data-jm-value'), 'the server says when it started');
        static::assertCount(0, $modal->filter('.jm-fbox, .jm-state, [data-jm-instances]'));
    }

    public function testTheRedisModalIsServed(): void
    {
        if (!\is_string(getenv(self::REDIS_URL))) {
            static::markTestSkipped(self::REDIS_URL . ' is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => ['redis' => ['connections' => ['cache' => '%env(' . self::REDIS_URL . ')%']]]]]);
        $client->request('GET', '/jmonitor/stack/redis?connection=cache');
        $crawler = self::requestUntil($client, '/jmonitor/stack/redis?connection=cache&rest=1', 'section.jm-dcard[aria-label="Commands"]');

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — Redis', $crawler->filter('title')->text());
        $modal = $crawler->filter('dialog#jm-modal[open]');
        $head = $modal->filter('.jm-modal__head[data-jm-component="redis.cache"]');
        static::assertCount(1, $head);
        static::assertSame('Redis · cache', $head->filter('h2#jm-modal-title')->text());
        static::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $modal->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertCount(1, $head->filter('.jm-modal__note'), 'the version and the address are in their cards');
        $url = (string) getenv(self::REDIS_URL);
        static::assertSame(parse_url($url, \PHP_URL_HOST) . ':' . (parse_url($url, \PHP_URL_PORT) ?? 6379), $modal->filter('#jm-detail-information [data-jm-figure="Address"]')->attr('data-jm-value'));
        $titles = $modal->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label'));
        static::assertSame(['information', 'Config', 'Version', 'Persistence', 'Memory', 'Connections', 'Commands'], [substr($titles[0], -11), ...\array_slice($titles, 1)]);
        static::assertCount(0, $modal->filter('.jm-fbox, .jm-state, [data-jm-instances]'));
        static::assertSame($modal->filter('table')->count(), $modal->filter('#jm-redis-keys-wrap table')->count(), 'its only table is the one of its keys, when it has some');
    }

    public function testAMissingVariableOnlyBreaksItsRedisServer(): void
    {
        if (!\is_string(getenv(self::REDIS_URL))) {
            static::markTestSkipped(self::REDIS_URL . ' is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => ['redis' => ['connections' => [
            'cache' => ['dsn' => '%env(' . self::REDIS_URL . ')%'],
            'absent' => '%env(JMONITOR_TEST_ABSENT_REDIS_URL)%',
        ]]]]]);

        $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '.jm-stack:not([data-jm-reading]) .jm-pill[data-jm-component="redis"]');

        static::assertResponseIsSuccessful();
        $pill = $crawler->filter('[data-jm-component^="redis"]');
        static::assertCount(1, $pill, 'one pill for the two servers');
        static::assertSame(['warn', 'Redis is not available', '/jmonitor/stack/redis?period=1h&connection=absent'], [$pill->attr('data-jm-verdict'), $pill->attr('title'), $pill->attr('href')], 'the pill opens the server in error');
        static::assertCount(0, $pill->filter('.jm-pill__version'), 'the two servers share no version');

        $cache = self::requestUntil($client, '/jmonitor/stack/redis?connection=cache&rest=1', '#jm-modal .jm-modal__head[data-jm-component="redis.cache"][data-jm-read-at]')->filter('dialog#jm-modal[open]');

        static::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $cache->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertCount(0, $cache->filter('[data-jm-check="redis.failed"]'));

        $absent = $client->request('GET', '/jmonitor/stack/redis?connection=absent')->filter('dialog#jm-modal[open]');

        $check = $absent->filter('.jm-cchecks li[data-jm-check="redis.failed"]');
        static::assertSame(['warn', 'Warning Redis is not available'], [$check->attr('data-jm-severity'), $check->filter('.jm-ccheck__title')->text()]);
        static::assertSame(
            'The DSN of this connection cannot be read: an environment variable is missing ("JMONITOR_TEST_ABSENT_REDIS_URL").',
            $check->filter('p.jm-ccheck__cause')->text(),
        );
        static::assertCount(0, $absent->filter('.jm-dcard, .jm-fbox'));
    }

    public function testAPercentSignInARedisPasswordIsRead(): void
    {
        $url = getenv(self::REDIS_URL);
        if (!\is_string($url) || !\extension_loaded('redis')) {
            static::markTestSkipped(self::REDIS_URL . ' is not set, or the redis extension is not loaded.');
        }
        $user = 'jm_percent_' . bin2hex(random_bytes(4));
        $admin = RedisAdapter::createConnection($url);
        \assert($admin instanceof \Redis);
        $admin->rawCommand('ACL', 'SETUSER', $user, 'on', '>p@ss%40', '+@all', '~*');

        try {
            $dsn = \sprintf('redis://%s:p%%%%40ss%%%%2540@%s:%d', $user, parse_url($url, \PHP_URL_HOST), parse_url($url, \PHP_URL_PORT) ?? 6379);
            $client = $this->client(['jmonitor' => ['stack' => ['redis' => ['connections' => ['percent' => $dsn]]]]]);

            $crawler = self::requestUntil($client, '/jmonitor/?rest=1', '.jm-pill[data-jm-component="redis"]:not([data-jm-verdict="unknown"])');

            $pill = $crawler->filter('.jm-pill[data-jm-component="redis"]');
            static::assertContains($pill->attr('data-jm-verdict'), ['ok', 'warn'], 'the server is read');
            static::assertMatchesRegularExpression('/^(Valkey )?\d+\.\d+\.\d+$/', $pill->filter('.jm-pill__version')->text());
            static::assertCount(0, $client->request('GET', '/jmonitor/_fragment/stack/redis?connection=percent')->filter('[data-jm-check="redis.failed"]'));
        } finally {
            $admin->rawCommand('ACL', 'DELUSER', $user);
            $admin->close();
        }
    }

    /** @return list<string> the tabs of the components the row shows */
    private static function shownTabs(Crawler $crawler): array
    {
        return $crawler->filter('nav.jm-tabs [data-jm-pinnable]')->reduce(static fn(Crawler $tab): bool => $tab->attr('hidden') === null)->each(static fn(Crawler $tab): string => (string) $tab->attr('data-jm-pinnable'));
    }

    /** @return array{?string, ?string, ?string} what the button pins, then the `hidden` of its two words: `Unpin`, `Pin as tab` */
    private static function pinButton(Crawler $button): array
    {
        static::assertSame(['Unpin', 'Pin as tab'], $button->filter('span')->each(static fn(Crawler $word): string => $word->text()));

        return [$button->attr('data-jm-pin'), $button->filter('[data-jm-pinned]')->attr('hidden'), $button->filter('[data-jm-unpinned]')->attr('hidden')];
    }

    /**
     * @return array<string, string> the name of each component not detected => its reason, read in its tooltip
     */
    private static function notDetected(Crawler $crawler): array
    {
        $absent = [];

        foreach ($crawler->filter('.jm-pills__list .jm-pill--off') as $pill) {
            $pill = new Crawler($pill);
            $absent[$pill->filter('.jm-pill__name')->text()] = $crawler->filter('#' . $pill->attr('aria-describedby'))->text();
        }

        return $absent;
    }

    private static function answerCommands(KernelBrowser $client): void
    {
        $runner = $client->getContainer()->get(FakeProcessRunner::class);
        static::assertInstanceOf(FakeProcessRunner::class, $runner);
        $fixtures = \dirname(__DIR__) . '/Stack/Fixtures/Nginx/';

        $runner
            ->answer([FrankenPhpBinary::path(), 'version'], "FrankenPHP v1.13.0 PHP 8.4.26 Caddy v2.11.7\n")
            ->answer(['sh', '-c', 'nginx -V 2>&1'], (string) file_get_contents($fixtures . 'nginx-V.txt'))
            ->answer(['sh', '-c', 'nginx -T'], (string) file_get_contents($fixtures . 'nginx-T.txt'))
            ->answer(['sh', '-c', 'getconf _NPROCESSORS_ONLN'], "4\n");
    }

    private static function statusPages(KernelBrowser $client): FakeStatusPages
    {
        $pages = $client->getContainer()->get(FakeStatusPages::class);
        static::assertInstanceOf(FakeStatusPages::class, $pages);

        return $pages;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function twoConnections(): array
    {
        self::needsMysql();

        return ['main' => ['url' => '%env(' . self::MYSQL_URL . ')%'], 'reports' => ['url' => '%env(' . self::MYSQL_URL . ')%']];
    }

    private static function needsMysql(): void
    {
        if (!\is_string(getenv(self::MYSQL_URL))) {
            static::markTestSkipped(self::MYSQL_URL . ' is not set.');
        }
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, doctrine?: bool, internals?: bool, fakeWebServer?: string, connections?: array<string, array<string, mixed>>, auditReport?: array<string, mixed>} $options
     */
    private function client(array $options = []): KernelBrowser
    {
        $options['jmonitor'] = array_replace_recursive(
            ['recording' => ['enabled' => true, 'buffer_dir' => $this->bufferDir], 'stack' => self::STACK],
            $options['jmonitor'] ?? [],
        );

        return static::createClient($options);
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, doctrine?: bool, internals?: bool, fakeWebServer?: string, connections?: array<string, array<string, mixed>>, auditReport?: array<string, mixed>} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel(
            'test',
            true,
            $options['jmonitor'] ?? [],
            withDoctrine: $options['doctrine'] ?? true,
            withPublicInternals: $options['internals'] ?? false,
            fakeWebServer: $options['fakeWebServer'] ?? null,
            connections: $options['connections'] ?? [],
            auditReport: $options['auditReport'] ?? null,
        );
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }
}
