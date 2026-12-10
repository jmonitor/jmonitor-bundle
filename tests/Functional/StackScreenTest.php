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
use Jmonitor\JmonitorBundle\Stack\Read\StackSummary;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheProbe;
use Jmonitor\JmonitorBundle\Stack\Snapshot\SnapshotProvider;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeProcessRunner;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeStatusPages;
use Jmonitor\JmonitorBundle\Tests\Storage\Dbal\ConnectionProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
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

    public function testTheStackScreenListsPhpAndSymfony(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/jmonitor/stack');

        static::assertResponseStatusCodeSame(200);
        static::assertCount(1, $crawler->filter('[data-jm-component="php"]'));
        static::assertCount(1, $crawler->filter('[data-jm-component="symfony"]'));
        static::assertSame('JMonitor — Stack', $crawler->filter('title')->text());
        $entries = $crawler->filter('.jm-nav__item');
        static::assertMatchesRegularExpression('/^Stack\b/', $entries->last()->text());
        static::assertSame($entries->last()->attr('href'), $crawler->filter('.jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame('/jmonitor/stack', $crawler->filter('.jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame('All components', $crawler->filter('.jm-subnav__item[aria-current="page"]')->text());
        static::assertCount(1, $crawler->filter('form[action="/jmonitor/_action/stack"] button'));
    }

    public function testTheStackScreenHoldsItsTabsItsTilesAndTheLineUnderThem(): void
    {
        $client = $this->client();

        $client->request('GET', '/jmonitor/stack');
        $crawler = $client->request('GET', '/jmonitor/stack?rest=1');

        static::assertResponseIsSuccessful();
        static::assertSame(['jm-heading__title'], $crawler->filter('.jm-screen h1')->each(static fn(Crawler $title): string => (string) $title->attr('class')));
        static::assertSame('Stack', $crawler->filter('.jm-screen h1')->text());
        static::assertSame(['jm-heading', 'jm-ctiles'], $crawler->filter('.jm-screen')->children()->reduce(static fn(Crawler $child): bool => !\in_array($child->nodeName(), ['template', 'p'], true))->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(['section', 'p'], $crawler->filter('.jm-ctiles')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        static::assertCount(0, $crawler->filter('.jm-heading__text, .jm-lead, .jm-checks, .jm-guide, .jm-components, .jm-component, .jm-mark, .jm-screen details'));
        static::assertStringNotContainsString('Worth a look', $crawler->filter('.jm-screen')->text());
        static::assertStringNotContainsString('Nothing to flag', $crawler->filter('.jm-screen')->text());
        static::assertSame(substr_count($crawler->filter('.jm-screen')->text(), 'Healthy'), $crawler->filter('.jm-screen .jm-visually-hidden')->reduce(static fn(Crawler $word): bool => $word->text() === 'Healthy')->count(), 'the word of a healthy dot is only told to a screen reader');
        static::assertSame('Read again now', $crawler->filter('form[action="/jmonitor/_action/stack"] button')->text());
        $tiles = $crawler->filter('section.jm-ctiles__row[aria-label="Components"] > a.jm-ctile');
        static::assertGreaterThanOrEqual(2, $tiles->count());
        static::assertSame($tiles->count(), $crawler->filter('.jm-ctile')->count(), 'every tile leads to its detail');
        static::assertSame('/jmonitor/stack/php', $crawler->filter('#jm-component-php')->attr('href'));
        static::assertSame('PHP', $crawler->filter('#jm-component-php h2.jm-ctile__name')->text());
        static::assertSame(\PHP_VERSION, $crawler->filter('#jm-component-php .jm-ctile__version')->text());
        static::assertSame(['Environment', 'Debug'], array_keys(self::figures($crawler->filter('[data-jm-component="symfony"]'))));
        static::assertCount(0, $crawler->filter('.jm-ctile__line[data-jm-severity="info"]'));
        $line = $crawler->filter('.jm-screen > p.jm-node');
        static::assertSame(['', ''], [$line->attr('hidden'), $line->attr('data-jm-node-changed')]);
        static::assertNotSame('', (string) $line->attr('data-jm-node'));

        $crawler = $client->request('GET', '/jmonitor/stack/php');

        static::assertResponseIsSuccessful();
        static::assertSame('Read again now', $crawler->filter('form[action="/jmonitor/_action/stack/php"] button')->text());
        static::assertSame(['h1.jm-chead__name PHP'], $crawler->filter('h1')->each(static fn(Crawler $title): string => $title->nodeName() . '.' . $title->attr('class') . ' ' . $title->text()), 'the head of the component is the only title of the page');
        static::assertSame([\PHP_VERSION, 0], [$crawler->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'), $crawler->filter('[data-jm-component="php"] .jm-chead__version')->count()], 'the version is in its card, not in the head');
        static::assertSame(['jm-chead'], \array_slice($crawler->filter('.jm-screen')->children()->reduce(static fn(Crawler $child): bool => !\in_array($child->nodeName(), ['template', 'p'], true))->each(static fn(Crawler $child): string => (string) $child->attr('class')), 0, 1));
        static::assertCount(0, $crawler->filter('.jm-heading, .jm-lead, .jm-guide, .jm-ctiles, .jm-checks, .jm-screen .jm-state, .jm-screen details:not(.jm-cchecks__card)'));
        $shown = $crawler->filter('.jm-screen')->text();
        foreach ($crawler->filter('.jm-dgauge__word')->each(static fn(Crawler $word): string => $word->text()) as $word) {
            $shown = (string) preg_replace('/' . preg_quote($word, '/') . '/', '', $shown, 1);
        }
        foreach (['Worth a look', 'Nothing to flag', 'Healthy', 'Runs your code.', 'The PHP runtime of this web server'] as $gone) {
            static::assertStringNotContainsString($gone, $shown, $gone . ', but under a gauge');
        }
        static::assertSame(['', ''], [$crawler->filter('p.jm-node')->attr('hidden'), $crawler->filter('p.jm-node')->attr('data-jm-node-changed')]);
        static::assertCount(1, $crawler->filter('[data-jm-node]'));
    }

    public function testTheFirstDisplaySaysReadingOnceOnATileNeverReadAndAsksForTheRest(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);

        $crawler = $client->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        $tile = $crawler->filter('[data-jm-component="mysql.main"]');
        static::assertSame(['', 'unknown', null], [$tile->attr('data-jm-reading'), $tile->attr('data-jm-verdict'), $tile->attr('data-jm-read-at')]);
        static::assertSame('Unknown MySQL · main Reading…', $tile->text());
        static::assertCount(0, $tile->filter('[data-jm-figure], .jm-ctile__line'));
        static::assertCount(1, $crawler->filter('.jm-screen[data-jm-reading]'));
        static::assertSame('Load the rest', $crawler->filter('.jm-rest a[data-jm-rest]')->text());
        static::assertSame('Stack', $crawler->filter('.jm-screen > .jm-heading > h1')->text());

        $crawler = self::requestUntil($client, '/jmonitor/stack?rest=1', '[data-jm-component="mysql.main"][data-jm-read-at]');

        static::assertCount(0, $crawler->filter('[data-jm-component="mysql.main"][data-jm-reading], .jm-ctile__reading'));
        static::assertSame(['Connections', 'Queries', 'Buffer pool hit rate'], array_keys(self::figures($crawler->filter('[data-jm-component="mysql.main"]'))));
    }

    public function testTheOverviewListsTheComponentsOfTheStack(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['flush_interval' => 1]]]);

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/jmonitor/overview', 'a#jm-screen-requests .jm-card__value:contains("1")');

        static::assertResponseIsSuccessful();
        $card = $crawler->filter('section.jm-card[aria-labelledby="jm-card-components"]');
        static::assertSame('Components read now', $card->filter('.jm-card__head')->text());
        $rows = $card->filter('a.jm-card__row');
        $names = $rows->each(static fn(Crawler $row): string => $row->filter('.jm-card__name')->text());
        $paths = array_combine($names, $rows->each(static fn(Crawler $row): string => (string) $row->attr('href')));
        static::assertSame('/jmonitor/stack/php', $paths['PHP'] ?? null);
        static::assertSame('/jmonitor/stack/symfony', $paths['Symfony'] ?? null);
        static::assertSame('jm-component-php', $card->filter('a.jm-card__row[href="/jmonitor/stack/php"]')->attr('id'));
        static::assertSame('1', $crawler->filter('a#jm-screen-requests .jm-card__value')->text());
        static::assertSame('Overview', $crawler->filter('.jm-nav__item[aria-current="page"]')->text());
    }

    public function testAnApplicationWithoutDatabaseArrivesOnTheOverviewWithItsStack(): void
    {
        $client = $this->client(['doctrine' => false]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame(['No storage configured'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame('jm-component-php', $crawler->filter('a.jm-card__row[href="/jmonitor/stack/php"]')->attr('id'));
        static::assertCount(0, $crawler->filter('#jm-card-application'), 'the application cannot be read');
    }

    public function testAnApplicationWithoutMysqlHasNoMysqlCardAndSaysWhy(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="mysql"]'));
        static::assertSame('No MySQL Doctrine connection found.', self::notDetected($crawler)['MySQL'] ?? null);
    }

    public function testAnApplicationWithoutDoctrineHasNoMysqlAndSaysWhy(): void
    {
        $crawler = $this->client(['doctrine' => false])->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="mysql"]'));
        static::assertCount(0, $crawler->filter('[data-jm-notice="bad"]'));
        static::assertSame('No Doctrine DBAL connection is configured.', self::notDetected($crawler)['MySQL'] ?? null);
    }

    public function testAnApplicationWithoutPostgresqlSaysWhy(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="postgresql"]'));
        static::assertSame('No PostgreSQL Doctrine connection found.', self::notDetected($crawler)['PostgreSQL'] ?? null);
    }

    public function testAnApplicationWithoutRedisSaysWhy(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-jm-component^="redis"]'));
        static::assertSame('No Redis DSN found: set jmonitor.stack.redis.connections, use Redis for a cache pool or the sessions, or set the REDIS_URL environment variable.', self::notDetected($crawler)['Redis'] ?? null);
        $hidden = $crawler->filter('.jm-ctiles__absent[title^="No Redis DSN found"] > .jm-visually-hidden');
        static::assertSame($hidden->closest('.jm-ctiles__absent')?->attr('title'), $hidden->text(), 'the reason is also told to a screen reader');
    }

    public function testRecordingOffWithoutDataArrivesOnTheOverviewWithItsStack(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['enabled' => false]]]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Overview', $crawler->filter('title')->text());
        static::assertSame(['Recording is off'], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertGreaterThan(0, $crawler->filter('#jm-card-components ~ * .jm-card__row, section[aria-labelledby="jm-card-components"] .jm-card__row')->count());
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
            $client->request('GET', '/jmonitor/stack');
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/jmonitor/_fragment/stack');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/hello/world');
        $client->request('GET', '/cached');

        $requests = self::requestUntil($client, '/jmonitor/requests', 'tr[data-jm-route="GET app_hello"]');
        static::assertCount(1, $requests->filter('tr[data-jm-route="GET app_hello"]'));
        $routes = $requests->filter('tr[data-jm-route]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-route'));
        static::assertSame([], preg_grep('/jmonitor/', $routes));

        $cache = self::requestUntil($client, '/jmonitor/cache', 'tr[data-jm-pool="cache.app"][data-jm-reads="1"]');
        static::assertCount(1, $cache->filter('tr[data-jm-pool="cache.app"]'));
        static::assertCount(0, $cache->filter('tr[data-jm-pool="jmonitor.stack.cache"]'));
        static::assertStringNotContainsString('jmonitor.stack', $cache->filter('.jm-screen')->text());
    }

    public function testRefreshIsAProtectedPost(): void
    {
        $client = $this->client();

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/stack');

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $client->request('GET', '/jmonitor/_action/stack');
        static::assertResponseStatusCodeSame(405);

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'forget'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);
    }

    public function testASecondRefreshWithinTenSecondsForgetsNothing(): void
    {
        $client = $this->client();
        $client->request('GET', '/jmonitor/stack');
        static::assertResponseIsSuccessful();

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        $readAt = $client->request('GET', '/jmonitor/stack')->filter('[data-jm-component="php"]')->attr('data-jm-read-at');
        static::assertNotNull($readAt);

        $start = time();
        while (time() === $start) {
            usleep(10_000);
        }

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/stack');

        static::assertSame($readAt, $client->request('GET', '/jmonitor/stack')->filter('[data-jm-component="php"]')->attr('data-jm-read-at'));
    }

    public function testTheStackOffRemovesTheEntryAndTheScreen(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => false]]);

        $crawler = $client->request('GET', '/jmonitor/requests');
        static::assertResponseIsSuccessful();
        static::assertNotContains('Stack', $crawler->filter('.jm-nav__item')->each(static fn(Crawler $item): string => $item->text()));

        $client->request('GET', '/jmonitor/stack');
        static::assertResponseStatusCodeSame(404);

        $client->request('POST', '/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);
    }

    public function testEachComponentHasItsDetail(): void
    {
        $client = $this->client();

        foreach (['php' => 'PHP', 'symfony' => 'Symfony'] as $id => $label) {
            $crawler = $client->request('GET', '/jmonitor/stack/' . $id);

            static::assertResponseStatusCodeSame(200);
            static::assertSame('JMonitor — ' . $label, $crawler->filter('title')->text());
            static::assertSame('/jmonitor/stack', $crawler->filter('.jm-nav__item[aria-current="page"]')->attr('href'));
            static::assertSame('/jmonitor/stack/' . $id, $crawler->filter('.jm-subnav__item[aria-current="page"]')->attr('href'));
            static::assertSame('/jmonitor/stack', $crawler->filter('.jm-subnav__item')->first()->attr('href'));
            static::assertCount(1, $crawler->filter('[data-jm-component="' . $id . '"]'));
            static::assertCount(0, $crawler->filter('[data-jm-component="' . $id . '"] a'));
            static::assertCount(1, $crawler->filter('form[action="/jmonitor/_action/stack/' . $id . '"] button'));
        }

        $php = $client->request('GET', '/jmonitor/stack/php');
        static::assertContains('Config', $php->filter('section.jm-dcard > .jm-card__head > h2.jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['PHP'], $php->filter('h1')->each(static fn(Crawler $title): string => $title->text()));

        $symfony = $client->request('GET', '/jmonitor/stack/symfony');
        static::assertSame(['Symfony'], $symfony->filter('h1')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Recommendations', 'Bundles'], $symfony->filter('#jm-detail-application [role="tab"]')->each(static fn(Crawler $tab): string => trim($tab->text('', false), " \n0123456789")));
        static::assertContains('JmonitorBundle', explode(', ', $symfony->filter('#jm-detail-application .jm-names--inline')->text()));
        static::assertCount(0, $symfony->filter('.jm-screen table'), 'the bundles are a list of names, not a table');
    }

    public function testWhatADetailFindsShowsOnEveryOtherScreen(): void
    {
        $client = $this->client([
            'jmonitor' => ['stack' => ['system' => false, 'php' => false, 'symfony' => ['advisories' => true]]],
            'auditReport' => [
                'advisories' => ['twig/twig' => [['packageName' => 'twig/twig', 'title' => 'Something wrong', 'cve' => 'CVE-2026-1002', 'link' => 'https://example.org/cve-2026-1002', 'severity' => 'high', 'affectedVersions' => '<2.0']]],
                'abandoned' => [],
            ],
        ]);
        $client->disableReboot();
        $tab = '[data-jm-slot="subnav"] .jm-subnav__item[href="/jmonitor/stack/symfony"]';
        $badge = '[data-jm-slot="nav-stack"] .jm-nav__badge';

        $client->request('GET', '/jmonitor/');
        $before = $client->request('GET', '/jmonitor/stack/php');
        static::assertCount(1, $before->filter($tab));
        static::assertCount(0, $before->filter($tab . ' .jm-mark, ' . $badge), 'the Overview starts no slow read');

        self::requestUntil($client, '/jmonitor/stack/symfony?rest=1', $badge . '--bad');

        $other = $client->request('GET', '/jmonitor/stack/php');
        static::assertSame('Critical', $other->filter($tab . ' .jm-mark')->text());
        static::assertSame('jm-nav__badge jm-nav__badge--bad', $other->filter($badge)->attr('class'));
        static::assertSame('jm-nav__badge jm-nav__badge--bad', $client->request('GET', '/jmonitor/requests')->filter($badge)->attr('class'));
    }

    public function testWithoutASummaryADetailKeepsTheTabsOfTheStackWithoutABadge(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => ['redis' => ['enabled' => true]]]]);
        $tabs = static fn(Crawler $crawler): array => $crawler->filter('[data-jm-slot="subnav"] .jm-subnav__item')->each(static fn(Crawler $tab): string => (string) $tab->attr('href'));

        $detail = $client->request('GET', '/jmonitor/stack/php');
        $unread = $client->request('GET', '/jmonitor/stack/redis');

        static::assertCount(0, $detail->filter('[data-jm-slot="subnav"] .jm-subnav__item:not([aria-current]) .jm-mark, [data-jm-slot="nav-stack"] .jm-nav__badge'));

        $stack = $tabs($client->request('GET', '/jmonitor/stack'));

        static::assertContains('/jmonitor/stack/redis', $stack, 'a component none of whose instances is read has its tab');
        static::assertSame($stack, $tabs($detail));
        static::assertSame($stack, $tabs($unread));
    }

    public function testTheDetailOfSymfonyListsTheAdvisoriesAndTheAbandonedPackages(): void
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

        $overview = $client->request('GET', '/jmonitor/stack');
        static::assertSame('bad', $overview->filter('[data-jm-component="symfony"]')->attr('data-jm-verdict'));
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

    public function testADetailRefreshesItselfAndComesBack(): void
    {
        $client = $this->client();

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/stack/php');

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/jmonitor/stack/php');

        $client->request('POST', '/jmonitor/_action/stack/php', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $client->request('GET', '/jmonitor/stack/php');
        static::assertResponseIsSuccessful();
    }

    public function testTheFragmentOfADetailIsItsContent(): void
    {
        $client = $this->client();

        $client->request('GET', '/jmonitor/_fragment/stack/php');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringNotContainsString('<html', $html);
        $fragment = new Crawler($html);
        static::assertCount(1, $fragment->filter('.jm-screen'));
        static::assertCount(1, $fragment->filter('[data-jm-component="php"]'));
        static::assertSame('/jmonitor/stack/php', $fragment->filter('.jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertContains('Config', $fragment->filter('.jm-dcard .jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['PHP'], $fragment->filter('h1')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testAnApplicationScreenBuildsNothingOfTheStackButItsPool(): void
    {
        $client = $this->client(['internals' => true]);
        $client->disableReboot();

        $client->request('GET', '/jmonitor/requests');
        static::assertResponseIsSuccessful();

        $container = $client->getKernel()->getContainer();
        foreach ([ComponentRegistry::class, SnapshotProvider::class, LocalStackReader::class, CacheProbe::class, SystemDetector::class, PhpDetector::class, SymfonyDetector::class, StackChecks::class] as $id) {
            static::assertFalse($container->initialized($id), $id);
        }
        static::assertTrue($container->initialized(StackSummary::class));
        static::assertTrue($container->initialized('jmonitor.stack.cache'));
    }

    public function testAnEndpointReadFromAMissingVariableLeavesTheWebServerOutNotTheApplication(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => ['nginx' => ['endpoint' => '%env(NOPE)%']]], 'fakeWebServer' => 'nginx']);
        $client->disableReboot();

        $crawler = $client->request('GET', '/jmonitor/stack', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        static::assertCount(1, $crawler->filter('[data-jm-component="php"]'));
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
     * @return iterable<string, array{string, string, array<string, string>, string, array<string, string>, ?string, string}>
     */
    public static function webServers(): iterable
    {
        yield 'FrankenPHP' => ['frankenphp', 'FrankenPHP', [], 'http://localhost:2019/metrics', ['Threads' => '1 / 4', 'Queue' => '0'], 'Worker mode', 'Workers'];
        yield 'Apache' => ['apache', 'Apache', [], 'http://localhost/server-status?auto', ['Workers' => '3 / 50', 'Requests' => '—'], null, 'Scoreboard'];
        yield 'Nginx' => ['nginx', 'Nginx', self::NGINX, 'http://localhost/nginx_status', ['Connections' => '12 / 3072', 'Requests' => '—'], null, 'Config: core & system'];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $vitals
     */
    #[DataProvider('webServers')]
    public function testEachWebServerHasItsCardAndItsDetail(string $id, string $label, array $server, string $statusPage, array $vitals, ?string $note, string $section): void
    {
        $client = $this->client(['fakeWebServer' => $id]);
        $client->disableReboot();
        self::answerCommands($client);

        $client->request('GET', '/jmonitor/stack', server: $server);
        $crawler = $client->request('GET', '/jmonitor/stack?rest=1', server: $server);

        static::assertResponseStatusCodeSame(200);
        $card = $crawler->filter('[data-jm-component="' . $id . '"]');
        static::assertCount(1, $card);
        static::assertSame($vitals, self::figures($card));
        static::assertSame($note, $card->attr('title'));
        static::assertSame(['a', '/jmonitor/stack/' . $id, 'jm-component-' . $id], [$card->nodeName(), $card->attr('href'), $card->attr('id')]);
        $severities = $card->filter('.jm-ctile__line')->each(static fn(Crawler $line): string => (string) $line->attr('data-jm-severity'));
        static::assertSame(['jm-card jm-ctile', 'jm-card__dot jm-card__dot--' . ($severities[0] ?? $card->attr('data-jm-verdict')) . ' jm-ctile__dot'], [$card->attr('class'), $card->filter('.jm-ctile__dot')->attr('class')]);
        static::assertSame([], array_values(array_diff($severities, ['bad', 'warn'])));
        static::assertCount(0, $card->filter('.jm-mark, .jm-ctile__reading'));
        static::assertSame([$statusPage], self::statusPages($client)->urls);
        static::assertStringNotContainsString('serving this page', implode(' ', self::notDetected($crawler)));
        static::assertArrayNotHasKey('Web server', self::notDetected($crawler));

        $crawler = $client->request('GET', '/jmonitor/stack/' . $id, server: $server);

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — ' . $label, $crawler->filter('title')->text());
        static::assertSame('/jmonitor/stack', $crawler->filter('.jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame('/jmonitor/stack/' . $id, $crawler->filter('.jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertCount(1, $crawler->filter('[data-jm-component="' . $id . '"]'));
        static::assertContains($section, $crawler->filter('.jm-fbox__title, .jm-panel__title, .jm-dcard .jm-card__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame([$label], $crawler->filter('h1')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testWithoutAWebServerTheNotDetectedLineSaysSoOnce(): void
    {
        $crawler = $this->client()->request('GET', '/jmonitor/stack');

        static::assertSame('FrankenPHP, Apache and Nginx were not found serving this page.', self::notDetected($crawler)['Web server'] ?? null);
        static::assertStringNotContainsString('is not serving this page', implode(' ', self::notDetected($crawler)));
        static::assertSame([], array_intersect(['FrankenPHP', 'Apache', 'Nginx'], array_keys(self::notDetected($crawler))));
        static::assertSame('Not detected', $crawler->filter('.jm-ctiles__foot > .jm-ctiles__label')->text());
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
        static::assertCount(1, $crawler->filter('tr[data-jm-worker="<b>x"]'));
        static::assertStringContainsString('&lt;b&gt;x', $html);
        static::assertStringNotContainsString('<b>x', $html);
    }

    public function testAStatusPageAnsweredByTheApplicationGivesAnInformativeCard(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        self::answerCommands($client);
        self::statusPages($client)->answerAsTheApplication();

        $client->request('GET', '/jmonitor/stack', server: self::NGINX);
        $crawler = $client->request('GET', '/jmonitor/stack?rest=1', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        $card = $crawler->filter('[data-jm-component="nginx"]');
        static::assertCount(1, $card);
        static::assertSame(['unknown', 'jm-card__dot jm-card__dot--unknown jm-ctile__dot'], [$card->attr('data-jm-verdict'), $card->filter('.jm-ctile__dot')->attr('class')]);
        static::assertCount(0, $card->filter('[data-jm-figure], .jm-ctile__reading'));
        static::assertSame('1.26.2', $card->filter('.jm-ctile__version')->text(), 'the version is read apart from the status page');
        $line = $card->filter('.jm-ctile__line');
        static::assertSame(['nginx.failed', 'unknown'], [$line->attr('data-jm-check'), $line->attr('data-jm-severity')]);
        static::assertSame(['jm-card__message jm-card__message--unknown jm-ctile__line', 'Unknown'], [$line->attr('class'), $line->filter('.jm-visually-hidden')->first()->text()]);
        static::assertSame('The Nginx status page could not be read', $line->filter('.jm-ctile__title')->text());
        static::assertStringContainsString('http://localhost/nginx_status answered HTTP 404: it is not a status page.', (string) $line->attr('title'));
        static::assertSame($line->attr('title'), $line->filter('.jm-visually-hidden')->last()->text());
        static::assertCount(1, $crawler->filter('[data-jm-check]'));

        $detail = $client->request('GET', '/jmonitor/stack/nginx', server: self::NGINX);

        $check = $detail->filter('.jm-cchecks li[data-jm-check="nginx.failed"][data-jm-severity="info"]');
        static::assertCount(1, $check, 'the detail keeps the Info check, with its cause in view');
        static::assertSame(['jm-card__item jm-ccheck jm-ccheck--info', 'Info'], [$check->attr('class'), trim($check->filter('.jm-ccheck__title > .jm-visually-hidden')->text())]);
        static::assertSame('Info The Nginx status page could not be read', $check->filter('.jm-ccheck__title')->text());
        static::assertSame('nginx.failed', $check->filter('code.jm-ccheck__id')->text());
        static::assertStringContainsString('http://localhost/nginx_status answered HTTP 404: it is not a status page.', $check->filter('p.jm-ccheck__cause')->text());
        static::assertSame(['Nginx'], $detail->filter('h1')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame('1.26.2', $detail->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));

        for ($i = 0; $i < 5; ++$i) {
            $client->request('GET', '/jmonitor/_fragment/stack', server: self::NGINX);
            static::assertResponseIsSuccessful();
        }

        static::assertSame(1, self::statusPages($client)->calls);
    }

    public function testWithoutTheNginxCommandTheCardKeepsTheVersionOfTheServerSoftware(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        $runner = $client->getContainer()->get(FakeProcessRunner::class);
        static::assertInstanceOf(FakeProcessRunner::class, $runner);
        $runner->answer(null, 'sh: nginx: not found', 127);

        $client->request('GET', '/jmonitor/stack', server: self::NGINX);
        $crawler = $client->request('GET', '/jmonitor/stack?rest=1', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        static::assertSame('1.26.2', $crawler->filter('[data-jm-component="nginx"] .jm-ctile__version')->text());
        static::assertCount(0, $crawler->filter('[data-jm-check="nginx.config.failed"]'));
        static::assertCount(0, $client->request('GET', '/jmonitor/stack/nginx', server: self::NGINX)->filter('[data-jm-check="nginx.config.failed"]'));
    }

    public function testADetailOfAWebServerThatDoesNotServeThePageSaysSo(): void
    {
        $client = $this->client(['fakeWebServer' => 'nginx']);
        $client->disableReboot();
        self::answerCommands($client);

        $crawler = $client->request('GET', '/jmonitor/stack/apache', server: self::NGINX);

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — Apache', $crawler->filter('title')->text());
        static::assertSame('Apache is not part of this stack', $crawler->filter('.jm-notice__title strong')->text());
        static::assertSame('Apache is not serving this page.', $crawler->filter('.jm-notice__text')->text());
        static::assertSame(0, self::statusPages($client)->calls);
    }

    public function testTheOverviewShowsOneMysqlCardForTheTwoConnections(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);

        $client->request('GET', '/jmonitor/stack');
        $crawler = self::requestUntil($client, '/jmonitor/stack', '[data-jm-component="mysql.main"][data-jm-read-at]');

        static::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-jm-component="mysql.main"]');
        static::assertCount(1, $card);
        static::assertCount(0, $crawler->filter('[data-jm-component="mysql.reports"]'));
        static::assertSame('MySQL · main', $card->filter('.jm-ctile__name')->text());
        static::assertSame(['/jmonitor/stack/mysql?connection=main', 'jm-component-mysql.main'], [$card->attr('href'), $card->attr('id')]);
        static::assertMatchesRegularExpression('/^(MySQL|MariaDB) \d+\.\d+/', $card->filter('.jm-ctile__version')->text());
        static::assertStringEndsWith(' · 2 connections', (string) $card->attr('title'));
        static::assertStringNotContainsString('2 connections', $card->text());
        static::assertSame(['Connections', 'Queries', 'Buffer pool hit rate'], array_keys(self::figures($card)));
        static::assertNull($crawler->filter('.jm-ctiles__more')->getNode(0));
        static::assertSame('/jmonitor/stack/mysql', $crawler->filter('.jm-subnav__item')->last()->attr('href'));
    }

    public function testTheDetailOfTheSecondConnectionShowsItsDatabase(): void
    {
        $client = $this->client(['connections' => self::twoConnections()]);
        $database = trim((string) parse_url((string) getenv(self::MYSQL_URL), \PHP_URL_PATH), '/');

        $client->request('GET', '/jmonitor/stack/mysql?connection=reports');
        $crawler = self::requestUntil($client, '/jmonitor/stack/mysql?connection=reports&rest=1', 'section.jm-dcard[aria-label="Database · ' . $database . '"]');
        $url = (string) getenv(self::MYSQL_URL);
        $product = stripos((string) DriverManager::getConnection(ConnectionProvider::parse($url))->fetchOne('SELECT VERSION()'), 'mariadb') !== false ? 'MariaDB' : 'MySQL';

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — MySQL', $crawler->filter('title')->text());
        static::assertCount(1, $crawler->filter('[data-jm-component="mysql.reports"]'));
        static::assertSame(
            ['Version', 'Settings', $product . ' information', 'Traffic and pressure', 'InnoDB engine', 'Efficiency and friction', 'Database · ' . $database],
            $crawler->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')),
        );
        static::assertCount(0, $crawler->filter('.jm-fbox'));
        static::assertSame(['MySQL · reports'], $crawler->filter('h1.jm-chead__name')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $crawler->filter('.jm-chead__version, .jm-chead__note'), 'the version and the address are in the cards');
        static::assertMatchesRegularExpression('/^\d+\.\d+/', (string) $crawler->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertSame(parse_url($url, \PHP_URL_HOST) . ':' . (parse_url($url, \PHP_URL_PORT) ?? 3306), $crawler->filter('#jm-detail-information [data-jm-figure="Address"]')->attr('data-jm-value'));
        static::assertMatchesRegularExpression('#^\d+\x{00A0}/\x{00A0}\d+$#u', $crawler->filter('#jm-detail-traffic figure[data-jm-figure="Connection usage"] .jm-dgauge__detail')->text('', false));
        static::assertCount(1, $crawler->filter('#jm-detail-traffic figure[data-jm-figure="Connection usage"] .jm-dgauge__fill'));
        static::assertCount(0, $crawler->filter('.jm-screen .jm-state, .jm-notice, .jm-heading'), 'neither an empty state nor a notice stands for the slowest queries');

        $selector = $crawler->filter('.jm-chead + [data-jm-instances]');
        static::assertSame(['Databases'], $selector->filter('nav')->each(static fn(Crawler $row): string => (string) $row->attr('aria-label')));
        static::assertSame(['/jmonitor/stack/mysql?connection=main', '/jmonitor/stack/mysql?connection=reports'], $selector->filter('a')->each(static fn(Crawler $link): string => (string) $link->attr('href')));
        static::assertSame('reports', $selector->filter('a[aria-current="true"] .jm-instances__name')->text());
        static::assertSame('/jmonitor/_fragment/stack/mysql?connection=reports', $crawler->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('reports', $crawler->filter('form[action="/jmonitor/_action/stack/mysql"] input[name="connection"]')->attr('value'));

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

        $client->request('GET', '/jmonitor/stack');
        $client->request('GET', '/jmonitor/_fragment/stack');
        static::assertResponseIsSuccessful();
        static::assertTrue($client->getKernel()->getContainer()->initialized('doctrine.dbal.dead_connection'), 'the server was tried once');

        $crawler = $client->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertFalse($client->getKernel()->getContainer()->initialized('doctrine.dbal.dead_connection'), 'the failure is kept: nothing is tried again');
        $card = $crawler->filter('[data-jm-component="mysql.dead"]');
        static::assertSame(['bad', 'jm-card__dot jm-card__dot--bad jm-ctile__dot', '/jmonitor/stack/mysql?connection=dead', '127.0.0.1:1'], [$card->attr('data-jm-verdict'), $card->filter('.jm-ctile__dot')->attr('class'), $card->attr('href'), $card->attr('title')]);
        static::assertCount(0, $card->filter('[data-jm-figure], .jm-ctile__reading'));
        $check = $crawler->filter('[data-jm-check="mysql.failed"]');
        static::assertCount(1, $check);
        static::assertSame('bad', $check->attr('data-jm-severity'));
        static::assertSame(['jm-card__message jm-card__message--bad jm-ctile__line', 'Critical'], [$check->attr('class'), $check->filter('.jm-visually-hidden')->first()->text()]);
        static::assertSame('MySQL cannot be reached', $check->filter('.jm-ctile__title')->text());
        static::assertStringContainsString('Connection refused', (string) $check->attr('title'));
        static::assertSame($check->attr('title'), $check->filter('.jm-visually-hidden')->last()->text());
        static::assertSame('Critical MySQL · dead Critical MySQL cannot be reached ' . $check->attr('title'), preg_replace('/^(Critical MySQL · dead) (?:MySQL|MariaDB) \S+ /', '$1 ', $card->text()));
        $badge = $crawler->filter('[data-jm-slot="nav-stack"] .jm-nav__badge');
        static::assertCount(1, $badge);
        static::assertSame('jm-nav__badge jm-nav__badge--bad', $badge->attr('class'));
        static::assertSame('1', $badge->getNode(0)?->firstChild?->textContent);
        static::assertStringStartsWith('1 critical at the last read of the stack', (string) $badge->attr('title'));

        $crawler = $client->request('GET', '/jmonitor/stack/mysql?connection=dead');

        static::assertResponseIsSuccessful();
        $head = $crawler->filter('.jm-screen > div.jm-chead[data-jm-component="mysql.dead"]');
        static::assertSame(['bad', null, null], [$head->attr('data-jm-verdict'), $head->attr('data-jm-reading'), $head->attr('data-jm-read-at')]);
        static::assertSame('MySQL · dead', $head->filter('h1.jm-chead__name')->text());
        static::assertSame(['127.0.0.1:1'], $head->filter('.jm-chead__note')->each(static fn(Crawler $note): string => $note->text()));
        $check = $crawler->filter('.jm-cchecks li[data-jm-check="mysql.failed"]');
        static::assertSame(['bad', 'jm-card__item jm-ccheck jm-ccheck--bad', 'Critical'], [$check->attr('data-jm-severity'), $check->attr('class'), trim($check->filter('.jm-ccheck__title > .jm-visually-hidden')->text())]);
        static::assertSame('Critical MySQL cannot be reached', $check->filter('.jm-ccheck__title')->text());
        static::assertStringContainsString('Connection refused', $check->filter('p.jm-ccheck__cause')->text(), 'the cause is in view');
        static::assertCount(1, $crawler->filter('[data-jm-check]'));
        static::assertCount(0, $crawler->filter('.jm-fbox, .jm-dcard, .jm-screen table, .jm-notice, .jm-screen .jm-state, .jm-heading'), 'the head and the card of the check, nothing else');
        static::assertFalse($client->getKernel()->getContainer()->initialized('doctrine.dbal.dead_connection'));
    }

    public function testADeadMysqlWhoseFailureIsIgnoredStillSaysWhyItShowsNoFigure(): void
    {
        self::needsMysql();
        $client = $this->client([
            'connections' => ['dead' => ['url' => 'mysql://jmonitor:jmonitor@127.0.0.1:1/jmonitor']],
            'jmonitor' => ['stack' => ['system' => false, 'php' => false, 'ignore_checks' => ['mysql.failed']]],
        ]);

        $client->request('GET', '/jmonitor/stack');
        $client->request('GET', '/jmonitor/_fragment/stack');
        $crawler = $client->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-jm-component="mysql.dead"]');
        static::assertSame(['unknown', 'jm-card__dot jm-card__dot--unknown jm-ctile__dot'], [$card->attr('data-jm-verdict'), $card->filter('.jm-ctile__dot')->attr('class')]);
        static::assertCount(0, $card->filter('[data-jm-figure], .jm-ctile__reading'));
        $line = $card->filter('.jm-ctile__line');
        static::assertSame(['mysql.failed', 'unknown', 'Unknown', 'MySQL could not be read'], [$line->attr('data-jm-check'), $line->attr('data-jm-severity'), $line->filter('.jm-visually-hidden')->first()->text(), $line->filter('.jm-ctile__title')->text()]);
        static::assertStringContainsString('Connection refused', (string) $line->attr('title'));
        static::assertSame($line->attr('title'), $line->filter('.jm-visually-hidden')->last()->text());
        static::assertCount(0, $crawler->filter('[data-jm-slot="nav-stack"] .jm-nav__badge'));
    }

    public function testADeadPostgresqlSaysWhyOnTheTileOfEachOfItsConnections(): void
    {
        if (!\is_string(getenv(self::PGSQL_URL))) {
            static::markTestSkipped(self::PGSQL_URL . ' is not set.');
        }
        $dead = ['url' => 'postgresql://jmonitor:jmonitor@127.0.0.1:1/jmonitor', 'server_version' => '17'];
        $client = $this->client([
            'connections' => ['first' => $dead, 'second' => $dead],
            'jmonitor' => ['stack' => ['system' => false, 'php' => false]],
        ]);

        $client->request('GET', '/jmonitor/stack');
        $client->request('GET', '/jmonitor/_fragment/stack');
        $crawler = $client->request('GET', '/jmonitor/stack');

        static::assertResponseIsSuccessful();
        foreach (['first', 'second'] as $connection) {
            $card = $crawler->filter('[data-jm-component="postgresql.' . $connection . '"]');
            static::assertCount(1, $card, $connection);
            static::assertCount(0, $card->filter('[data-jm-figure], .jm-ctile__reading'), $connection);
            $line = $card->filter('.jm-ctile__line');
            static::assertCount(1, $line, $connection);
            static::assertSame(['postgresql.failed', 'bad', 'Critical', 'PostgreSQL cannot be reached'], [$line->attr('data-jm-check'), $line->attr('data-jm-severity'), $line->filter('.jm-visually-hidden')->first()->text(), $line->filter('.jm-ctile__title')->text()], $connection);
            static::assertNotSame('', (string) $line->attr('title'), $connection);
            static::assertSame('/jmonitor/stack/postgresql?connection=' . $connection, $card->attr('href'), $connection);
        }
    }

    public function testAConnectionInErrorBeyondTheEightReadKeepsItsTileWithTheWarningTheBadgeCounts(): void
    {
        if (!\is_string(getenv(self::PGSQL_URL))) {
            static::markTestSkipped(self::PGSQL_URL . ' is not set.');
        }
        $names = array_map(static fn(int $i): string => 'pg_' . $i, range(1, 8));
        $client = $this->client([
            'connections' => array_fill_keys($names, ['url' => '%env(' . self::PGSQL_URL . ')%', 'server_version' => '17']),
            'jmonitor' => ['stack' => ['system' => false, 'php' => false, 'symfony' => false, 'postgresql' => ['connections' => [...$names, 'ghost']]]],
        ]);

        $client->request('GET', '/jmonitor/stack');
        $crawler = self::requestUntil($client, '/jmonitor/stack?rest=1', '[data-jm-component="postgresql.pg_8"][data-jm-read-at]');

        static::assertResponseIsSuccessful();
        static::assertSame([...array_map(static fn(string $name): string => 'postgresql.' . $name, $names), 'postgresql.ghost'], $crawler->filter('.jm-ctile')->each(static fn(Crawler $tile): string => (string) $tile->attr('data-jm-component')));
        $ghost = $crawler->filter('[data-jm-component="postgresql.ghost"]');
        static::assertSame(['a', '/jmonitor/stack/postgresql?connection=ghost', 'unknown', 'jm-card__dot jm-card__dot--warn jm-ctile__dot', null], [$ghost->nodeName(), $ghost->attr('href'), $ghost->attr('data-jm-verdict'), $ghost->filter('.jm-ctile__dot')->attr('class'), $ghost->attr('data-jm-reading')]);
        static::assertCount(0, $ghost->filter('[data-jm-figure], .jm-ctile__reading'));
        $line = $ghost->filter('.jm-ctile__line');
        static::assertSame(['postgresql.failed', 'warn', 'Warning', 'PostgreSQL is not available', 'Unknown Doctrine connection "ghost".'], [$line->attr('data-jm-check'), $line->attr('data-jm-severity'), $line->filter('.jm-visually-hidden')->first()->text(), $line->filter('.jm-ctile__title')->text(), $line->attr('title')]);
        static::assertCount(0, $crawler->filter('.jm-ctiles__more'), 'the connection shown is not one more');
        $warnings = $crawler->filter('.jm-ctile__line[data-jm-severity="warn"]')->count();
        $critical = $crawler->filter('.jm-ctile__line[data-jm-severity="bad"]')->count();
        static::assertGreaterThanOrEqual(1, $warnings);

        $badge = $client->request('GET', '/jmonitor/stack?rest=1')->filter('[data-jm-slot="nav-stack"] .jm-nav__badge');
        static::assertSame(
            array_values(array_filter([$critical > 0 ? $critical . ' critical' : null, $warnings === 1 ? '1 warning' : $warnings . ' warnings'])),
            $badge->each(static fn(Crawler $pill): string => (string) preg_replace('/ at the last read.*$/', '', (string) $pill->attr('title'))),
            'the badge of the Stack entry counts what the tiles show',
        );

        $client->request('GET', '/jmonitor/stack/postgresql?connection=ghost');
        static::assertResponseIsSuccessful();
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

    public function testThePostgresqlDetailIsServed(): void
    {
        if (!\is_string(getenv(self::PGSQL_URL))) {
            static::markTestSkipped(self::PGSQL_URL . ' is not set.');
        }
        $client = $this->client(['connections' => ['shop' => ['url' => '%env(' . self::PGSQL_URL . ')%', 'server_version' => '17']]]);

        $client->request('GET', '/jmonitor/stack/postgresql?connection=shop');
        self::requestUntil($client, '/jmonitor/stack/postgresql?connection=shop&rest=1', 'section.jm-dcard[aria-label="Tables"]');
        $crawler = self::requestUntil($client, '/jmonitor/stack/postgresql?connection=shop&rest=1', '.jm-screen:not([data-jm-reading])');

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — PostgreSQL', $crawler->filter('title')->text());
        $card = $crawler->filter('[data-jm-component="postgresql.shop"]');
        static::assertCount(1, $card);
        static::assertSame('PostgreSQL · shop', $card->filter('h1.jm-chead__name')->text());
        static::assertCount(0, $card->filter('.jm-chead__version, .jm-chead__note'), 'the version and the address are in the cards');
        $url = (string) getenv(self::PGSQL_URL);
        static::assertMatchesRegularExpression('/^\d+\.\d+$/', (string) $crawler->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertSame(parse_url($url, \PHP_URL_HOST) . ':' . (parse_url($url, \PHP_URL_PORT) ?? 5432), $crawler->filter('#jm-detail-information [data-jm-figure="Address"]')->attr('data-jm-value'));
        static::assertSame(
            ['Version', 'Shared buffers', 'Settings', 'PostgreSQL information', 'Connections and activity', 'Cache and I/O', 'Sessions and locks', 'Tables'],
            $crawler->filter('section.jm-dcard')->each(static fn(Crawler $section): string => (string) $section->attr('aria-label')),
        );
        static::assertSame(['Connection usage', 'This database', 'Active', 'Transactions', 'Rollbacks'], $crawler->filter('#jm-detail-activity [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-figure')));
        static::assertCount(0, $crawler->filter('.jm-fbox'));
        static::assertCount(0, $crawler->filter('.jm-screen .jm-state, .jm-heading'));
        static::assertCount(0, $crawler->filter('[data-jm-instances]'));
    }

    public function testTheRedisDetailIsServed(): void
    {
        if (!\is_string(getenv(self::REDIS_URL))) {
            static::markTestSkipped(self::REDIS_URL . ' is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => ['redis' => ['connections' => ['cache' => '%env(' . self::REDIS_URL . ')%']]]]]);
        $client->request('GET', '/jmonitor/stack/redis?connection=cache');
        $crawler = self::requestUntil($client, '/jmonitor/stack/redis?connection=cache&rest=1', 'section.jm-dcard[aria-label="Performance"]');

        static::assertResponseStatusCodeSame(200);
        static::assertSame('JMonitor — Redis', $crawler->filter('title')->text());
        $card = $crawler->filter('[data-jm-component="redis.cache"]');
        static::assertCount(1, $card);
        static::assertSame('Redis · cache', $card->filter('h1.jm-chead__name')->text());
        static::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $crawler->filter('#jm-detail-version [data-jm-figure="Version"]')->attr('data-jm-value'));
        static::assertCount(0, $card->filter('.jm-chead__version, .jm-chead__note'), 'the version and the address are in their cards');
        $url = (string) getenv(self::REDIS_URL);
        static::assertSame(parse_url($url, \PHP_URL_HOST) . ':' . (parse_url($url, \PHP_URL_PORT) ?? 6379), $crawler->filter('#jm-detail-information [data-jm-figure="Address"]')->attr('data-jm-value'));
        $titles = $crawler->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label'));
        static::assertSame('Version', $titles[0]);
        static::assertSame(['Execution mode', 'information', 'Persistence', 'Memory', 'Performance'], [$titles[1], substr($titles[2], -11), ...\array_slice($titles, 3)]);
        static::assertCount(0, $crawler->filter('.jm-fbox, .jm-screen table, .jm-screen .jm-state, .jm-heading'));
        static::assertCount(0, $crawler->filter('[data-jm-instances]'));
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

        $crawler = self::requestUntil($client, '/jmonitor/stack', '[data-jm-component="redis.cache"][data-jm-read-at]');

        static::assertResponseIsSuccessful();
        static::assertMatchesRegularExpression('/^(Redis|Valkey) \d+\.\d+\.\d+$/', $crawler->filter('[data-jm-component="redis.cache"] .jm-ctile__version')->text());
        static::assertCount(0, $crawler->filter('[data-jm-component="redis.cache"] .jm-ctile__line'));
        $absent = $crawler->filter('[data-jm-component="redis.absent"]');
        static::assertSame(['unknown', 'jm-card__dot jm-card__dot--warn jm-ctile__dot'], [$absent->attr('data-jm-verdict'), $absent->filter('.jm-ctile__dot')->attr('class')]);
        static::assertCount(0, $absent->filter('[data-jm-figure], .jm-ctile__reading'));
        static::assertSame(['redis.failed', 'warn', 'Warning', 'Redis is not available'], [$absent->filter('.jm-ctile__line')->attr('data-jm-check'), $absent->filter('.jm-ctile__line')->attr('data-jm-severity'), $absent->filter('.jm-ctile__line .jm-visually-hidden')->first()->text(), $absent->filter('.jm-ctile__title')->text()]);
        static::assertSame(
            'The DSN of this connection cannot be read: an environment variable is missing ("JMONITOR_TEST_ABSENT_REDIS_URL").',
            $absent->filter('.jm-ctile__line')->attr('title'),
        );
        static::assertSame($absent->filter('.jm-ctile__line')->attr('title'), $absent->filter('.jm-ctile__line .jm-visually-hidden')->last()->text());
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

            $crawler = self::requestUntil($client, '/jmonitor/stack', '[data-jm-component="redis.percent"][data-jm-read-at]');

            static::assertCount(0, $crawler->filter('[data-jm-component="redis.percent"] .jm-ctile__line'));
            static::assertSame(['Memory', 'Hit rate', 'Commands'], array_keys(self::figures($crawler->filter('[data-jm-component="redis.percent"]'))));
            static::assertMatchesRegularExpression('/^(Redis|Valkey) \d+\.\d+\.\d+$/', $crawler->filter('[data-jm-component="redis.percent"] .jm-ctile__version')->text());
        } finally {
            $admin->rawCommand('ACL', 'DELUSER', $user);
            $admin->close();
        }
    }

    /**
     * @return array<string, string> label => value of a tile of the overview, with ordinary spaces
     */
    private static function figures(Crawler $tile): array
    {
        $figures = [];

        foreach ($tile->filter('[data-jm-figure]') as $figure) {
            $figure = new Crawler($figure);
            $shown = $figure->filter('dd > [aria-hidden]')->count() === 1 ? $figure->filter('dd > [aria-hidden]') : $figure->filter('dd');
            $figures[(string) $figure->attr('data-jm-figure')] = str_replace("\u{00A0}", ' ', $shown->text('', false));
        }

        return $figures;
    }

    /**
     * @return array<string, string> the name of each component not detected => its reason, read on hover
     */
    private static function notDetected(Crawler $crawler): array
    {
        $absent = [];

        foreach ($crawler->filter('.jm-ctiles__foot > .jm-ctiles__absent') as $name) {
            $absent[trim((string) $name->firstChild?->textContent)] = (string) (new Crawler($name))->attr('title');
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
