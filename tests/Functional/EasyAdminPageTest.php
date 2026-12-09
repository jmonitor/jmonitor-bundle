<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

#[Group('easyadmin')]
final class EasyAdminPageTest extends WebTestCase
{
    use PollsThePage;

    private const ADMIN = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test'];
    private const USER = ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'test'];
    private const SUPER = ['PHP_AUTH_USER' => 'super', 'PHP_AUTH_PW' => 'test'];
    private const SAME_ORIGIN = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
    private const STACK = ['end_of_life' => false, 'symfony' => ['flex' => false, 'advisories' => false]];

    private const VARIABLES = ['JMONITOR_TEST_PERMISSION', 'JMONITOR_TEST_ABSENT'];

    private string $bufferDir;

    /** @var array<string, array{mixed, mixed, string|false}> */
    private static array $savedVariables = [];

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            self::$savedVariables[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            self::unsetVariable($name);
        }
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-easyadmin-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach (self::$savedVariables as $name => [$env, $server, $process]) {
            self::unsetVariable($name);
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($process !== false) {
                putenv($name . '=' . $process);
            }
        }
        self::$savedVariables = [];
        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheScreensShowInsideTheBackOffice(): void
    {
        $client = $this->client(['messenger' => true, 'scheduler' => true]);

        foreach (['requests', 'queries', 'cache', 'http', 'exceptions', 'users', 'background'] as $id) {
            $crawler = $client->request('GET', '/admin/jmonitor/' . $id);

            static::assertResponseIsSuccessful($id);
            $current = $crawler->filter('.jm .jm-subnav__item[aria-current="page"]');
            if ($current->count() === 0) {
                $current = $crawler->filter('.jm .jm-nav__item[aria-current="page"]');
            }
            static::assertMatchesRegularExpression('#^/admin/jmonitor/' . $id . '(\?|$)#', (string) $current->attr('href'), $id);

            $urls = self::urlsOf($crawler->filter('.jm'));
            static::assertNotEmpty($urls, $id);
            foreach ($urls as $url) {
                static::assertStringStartsWith('/admin/jmonitor', $url, $id);
            }
        }
    }

    public function testTheComposedScreenShowsItsSectionsInsideTheBackOffice(): void
    {
        $client = $this->client(['messenger' => true, 'scheduler' => true]);

        $crawler = $client->request('GET', '/admin/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertSame(['jm-messages', 'jm-tasks', 'jm-commands'], $crawler->filter('.jm .jm-screen > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));

        foreach (['commands', 'messages', 'scheduler', 'http-client', 'cache-http'] as $address) {
            $client->request('GET', '/admin/jmonitor/' . $address);
            static::assertResponseStatusCodeSame(404, $address);

            $client->request('GET', '/admin/jmonitor/_fragment/' . $address);
            static::assertResponseStatusCodeSame(404, '_fragment/' . $address);

            $client->request('POST', '/admin/jmonitor/_action/' . $address, ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            static::assertResponseStatusCodeSame(404, '_action/' . $address);
        }
    }

    public function testTheEmptyPathOpensTheOverviewAndItsLinksStayUnderIt(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/admin/jmonitor');

        static::assertResponseIsSuccessful();
        $jmonitor = $crawler->filter('.jm');
        static::assertSame('Overview', $jmonitor->filter('.jm-nav__item[aria-current="page"]')->text());
        static::assertSame('/admin/jmonitor?period=1h', $jmonitor->filter('.jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame('/admin/jmonitor?period=24h', $jmonitor->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('/admin/jmonitor/_fragment', $jmonitor->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/admin/jmonitor/requests?period=1h', $jmonitor->filter('a#jm-screen-requests')->attr('href'));
        static::assertCount(1, $jmonitor->filter('.jm-columns'));
        $permission = $jmonitor->filter('section[aria-labelledby="jm-card-configuration"] .jm-card__setting')->reduce(static fn(Crawler $setting): bool => $setting->filter('.jm-card__label')->text() === 'Permission');
        static::assertSame(['jmonitor.easyadmin.permission', 'Permission access_control only'], [$permission->attr('title'), $permission->text()], 'the permission of the host that shows the page');
        foreach (self::urlsOf($jmonitor) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        $client->request('GET', '/admin/jmonitor/_fragment');

        static::assertResponseIsSuccessful();
        static::assertStringContainsString('jm-columns', (string) $client->getResponse()->getContent());
        static::assertStringContainsString('title="jmonitor.easyadmin.permission"', (string) $client->getResponse()->getContent(), 'a refresh under EasyAdmin keeps its permission');
    }

    public function testThePageSitsInTheFrameOfEasyAdmin(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/admin/jmonitor/requests');
        $response = $client->getResponse();

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        $jmonitor = $crawler->filter('#main.content-body > .jm');
        static::assertCount(1, $jmonitor);
        static::assertSame('div', $jmonitor->nodeName());
        static::assertSame('jm jm--easyadmin ea-not-prose', $jmonitor->attr('class'));
        static::assertSame('auto', $jmonitor->attr('data-jm-theme'));
        static::assertCount(0, $crawler->filter('.jm-brand'));
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Monitoring', trim($crawler->filter('.content-header .content-header-title > h1.title')->text()), 'the title of the page is in the header of EasyAdmin');
        static::assertSame(['Requests'], $jmonitor->filter('.jm-screen > h2.jm-visually-hidden, .jm-screen > .jm-heading > h2.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()), 'the name of the screen is told to a screen reader only');
        static::assertStringContainsString('JMonitor — Requests', $crawler->filter('title')->text());

        $actions = $crawler->filter('.content-header .page-actions > .jm');
        static::assertCount(1, $actions, 'the period and Live are in place of the actions of EasyAdmin');
        static::assertSame(['jm jm--easyadmin ea-not-prose', 'auto'], [$actions->attr('class'), $actions->attr('data-jm-theme')]);
        static::assertSame(['jm-toolbar'], $actions->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(1, $actions->filter('nav.jm-period'));
        static::assertCount(1, $crawler->filter('[data-jm-live-toggle]'));
        static::assertCount(1, $actions->filter('[data-jm-live-toggle]'));
        static::assertCount(0, $jmonitor->filter('.jm-toolbar'));
        static::assertSame(['Requests', 'Queries'], \array_slice($jmonitor->filter('.jm-header > .jm-header__screens[data-jm-slot="subnav"] > nav.jm-subnav > a')->each(static fn(Crawler $tab): string => $tab->filter('span')->first()->text()), 0, 2));

        $stylesheets = $crawler->filter('head link[rel="stylesheet"]')->each(static fn(Crawler $node): string => (string) $node->attr('href'));
        static::assertGreaterThan(1, \count($stylesheets));
        static::assertStringStartsWith('/bundles/jmonitor/jmonitor-easyadmin.css?v=', end($stylesheets));
        static::assertStringStartsWith('/bundles/jmonitor/jmonitor.css?v=', $stylesheets[\count($stylesheets) - 2]);
        static::assertStringContainsString('/bundles/easyadmin/', $stylesheets[0]);

        $scripts = $crawler->filter('head script[src]');
        static::assertGreaterThan(1, $scripts->count());
        static::assertStringContainsString('/bundles/easyadmin/', (string) $scripts->first()->attr('src'));
        static::assertStringStartsWith('/bundles/jmonitor/jmonitor.js?v=', (string) $scripts->last()->attr('src'));
        static::assertNotNull($scripts->last()->attr('defer'));

        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function testEveryScreenKeepsTheSameHeaderOfEasyAdminAndNoTitleInItsContent(): void
    {
        $client = $this->client();

        foreach (['', '/requests', '/background', '/http', '/stack', '/stack/php'] as $path) {
            $crawler = $client->request('GET', '/admin/jmonitor' . $path);

            static::assertResponseIsSuccessful($path);
            static::assertSame(['Monitoring'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => trim($h1->text())), $path);
            static::assertCount(1, $crawler->filter('.content-header .content-header-title > h1.title'), $path);
            static::assertCount(1, $crawler->filter('.content-header .page-actions > .jm > .jm-toolbar > [data-jm-live-toggle]'), $path);
            static::assertCount(0, $crawler->filter('#main .jm-toolbar, #main .jm-heading__title'), $path);
            static::assertCount(1, $crawler->filter('#main .jm-screen h2.jm-visually-hidden'), $path);
            static::assertSame(['Overview', 'Application', 'Stack'], $crawler->filter('#main .jm-header .jm-nav__item')->each(static fn(Crawler $item): string => trim((string) $item->getNode(0)?->firstChild?->textContent)), $path);
        }
    }

    public function testARefreshUnderEasyAdminKeepsTheTitleOfItsHeader(): void
    {
        $client = $this->client();

        foreach (['', 'requests', 'background', 'stack', 'stack/php'] as $path) {
            $fragment = $client->request('GET', '/admin/jmonitor/_fragment' . ($path === '' ? '' : '/' . $path));

            static::assertResponseIsSuccessful($path);
            static::assertCount(0, $fragment->filter('h1, .jm-heading__title, .jm-toolbar'), $path . ': a refresh shows no title of its own and no actions, the header of EasyAdmin has them');
            static::assertCount(1, $fragment->filter('.jm-screen h2.jm-visually-hidden'), $path);
        }
    }

    public function testAMenuLinkWrittenForJmonitorEasyadminBundleStillOpensThePage(): void
    {
        $client = $this->client();

        $crawler = $client->request('GET', '/admin');

        static::assertResponseIsSuccessful();
        $link = $crawler->filter('.sidebar-wrapper a[href="http://localhost/admin/jmonitor"]');
        static::assertCount(1, $link);

        $client->click($link->link());
        static::assertResponseIsSuccessful();
        static::assertCount(1, $client->getCrawler()->filter('.jm .jm-screen'));
    }

    public function testTheMenuItemStaysSelectedOnEveryScreen(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        foreach (['/admin/jmonitor', '/admin/jmonitor?period=1h', '/admin/jmonitor/requests', '/admin/jmonitor/stack/php'] as $url) {
            $crawler = $client->request('GET', $url);
            static::assertResponseIsSuccessful($url);

            $selected = $crawler->filter('.sidebar-wrapper a[aria-current="page"]');
            static::assertSame(['http://localhost/admin/jmonitor'], $selected->each(static fn(Crawler $node): string => (string) $node->attr('href')), $url);
        }
    }

    public function testEveryDashboardHasItsOwnPage(): void
    {
        $client = $this->client();
        $client->setServerParameters(self::USER);
        $actions = 0;

        foreach (['requests', 'probe'] as $id) {
            $crawler = $client->request('GET', '/staff/jmonitor/' . $id);
            static::assertResponseIsSuccessful($id);

            $jmonitor = $crawler->filter('.jm');
            $urls = self::urlsOf($jmonitor);
            $forms = $jmonitor->filter('[action]')->each(static fn(Crawler $node): string => (string) $node->attr('action'));
            $actions += \count($forms);
            static::assertNotEmpty($urls, $id);
            foreach ([...$urls, ...$forms] as $url) {
                static::assertStringStartsWith('/staff/jmonitor', $url, $id);
            }
        }
        static::assertGreaterThan(0, $actions);
    }

    public function testAnEmbeddedScreenShowsTheSameDataAsTheStandaloneOne(): void
    {
        $client = $this->client();
        $row = 'tr[data-jm-route="GET app_hello"][data-jm-requests="3"]';

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
        }
        $embedded = self::requestUntil($client, '/admin/jmonitor/requests', $row);
        static::assertCount(1, $embedded->filter($row));

        $standalone = $client->request('GET', '/jmonitor/requests');
        static::assertCount(1, $standalone->filter($row));
    }

    public function testTheRequestsScreenReadsFromItsTilesToItsTableUnderEasyAdmin(): void
    {
        $client = $this->client();

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        $crawler = self::requestUntil($client, '/admin/jmonitor/requests', 'tr[data-jm-route="GET app_boom"][data-jm-requests="1"]');

        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Requests', $crawler->filter('.jm .jm-screen > h2.jm-visually-hidden')->text());
        static::assertSame(['Requests', 'Average', 'p95', 'Server errors', 'Slow requests'], $crawler->filter('.jm .jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-lead, .jm .jm-checks, .jm [data-jm-check], .jm .jm-guide, .jm .jm-heading'));
        $tile = $crawler->filter('.jm a.jm-tile.jm-tile--bad');
        static::assertSame(['1', 'Critical'], [$tile->filter('.jm-tile__value')->text(), $tile->filter('.jm-tag')->text()]);
        static::assertSame('/admin/jmonitor/requests?period=1h&sort=problems&dir=desc#jm-routes-wrap', $tile->attr('href'));
        static::assertSame('/admin/jmonitor/exceptions?period=1h', $crawler->filter('.jm tr[data-jm-route="GET app_boom"] a.jm-tag--bad')->attr('href'));
        static::assertSame('1 critical in the last hour', $crawler->filter('.jm .jm-subnav__item[aria-current="page"] .jm-nav__badge')->attr('title'));
    }

    public function testTheQueriesScreenLeadsFromItsTilesToItsTablesUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['sql' => ['slow_threshold' => 60000]]]]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/admin/jmonitor/queries', 'tr[data-jm-nplus1="GET app_n_plus_one"][data-jm-repeats-max="12"]');

        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Queries', $crawler->filter('.jm .jm-screen > h2.jm-visually-hidden')->text());
        static::assertSame(['Queries', 'SQL time', 'Slow queries', 'Repeated queries'], $crawler->filter('.jm .jm-tile__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-lead, .jm .jm-checks, .jm [data-jm-check], .jm .jm-guide, .jm .jm-heading, .jm .jm-cards'));
        $tile = $crawler->filter('.jm a.jm-tile.jm-tile--warn');
        static::assertSame(['1', 'Warning'], [$tile->filter('.jm-tile__value')->text(), $tile->filter('.jm-tag')->text()]);
        static::assertSame('/admin/jmonitor/queries?period=1h&sort=total&dir=desc#jm-nplus1-wrap', $tile->attr('href'));
        static::assertSame('/admin/jmonitor/queries?period=1h&sort=total&dir=desc#jm-nplus1-wrap', $crawler->filter('.jm tr[data-jm-query][data-jm-executions="12"] a.jm-tag--warn')->attr('href'));
        static::assertSame('Repeated queries (N+1)', $crawler->filter('.jm h2#jm-nplus1-title')->text());
        static::assertCount(0, $crawler->filter('.jm .jm-panel__meta'));

        $requests = $client->request('GET', '/admin/jmonitor/requests');
        static::assertResponseIsSuccessful();
        static::assertSame('/admin/jmonitor/queries?period=1h#jm-nplus1-wrap', $requests->filter('.jm tr[data-jm-route="GET app_n_plus_one"] a.jm-tag--warn')->attr('href'));
    }

    public function testTheCacheAndHttpScreenLeadsFromItsTileToItsTableUnderEasyAdmin(): void
    {
        $client = $this->client();

        $client->request('GET', '/call');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/call-down');
        static::assertResponseIsSuccessful();
        self::requestUntil($client, '/admin/jmonitor/http', 'tr[data-jm-host="api.example.com:8443"][data-jm-calls="1"]');
        $crawler = self::requestUntil($client, '/admin/jmonitor/http', 'tr[data-jm-host="down.example.com"][data-jm-calls="1"]');

        static::assertSame(['Monitoring'], $crawler->filter('h1')->each(static fn(Crawler $h1): string => trim($h1->text())));
        static::assertSame(['HTTP'], $crawler->filter('.jm .jm-screen > h2.jm-visually-hidden')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertCount(0, $crawler->filter('.jm .jm-lead, .jm .jm-checks, .jm .jm-guide, .jm [data-jm-check]'));
        $tile = $crawler->filter('.jm a.jm-tile');
        static::assertCount(1, $tile);
        static::assertSame(['No answer', '1', 'Critical'], [$tile->filter('.jm-tile__label')->text(), $tile->filter('.jm-tile__value')->text(), $tile->filter('.jm-tag--bad')->text()]);
        static::assertSame('/admin/jmonitor/http?period=1h&sort=problems&dir=desc#jm-hosts-wrap', $tile->attr('href'));
        static::assertSame('1 critical in the last hour', $crawler->filter('.jm .jm-subnav__item[aria-current="page"] .jm-nav__badge')->attr('title'));

        $sorted = $client->request('GET', (string) $tile->attr('href'));

        static::assertResponseIsSuccessful();
        static::assertSame(['down.example.com', 'api.example.com:8443'], $sorted->filter('.jm #jm-hosts-wrap tbody tr')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-host')));
    }

    public function testTheNavigationHasThreeEntriesAndBackgroundIsACardOfApplicationUnderEasyAdmin(): void
    {
        $client = $this->client();
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        static::assertSame(1, (new ApplicationTester($application))->run(['command' => 'app:work', '--fail' => true]));
        $badge = '.jm [data-jm-slot="nav-application"] .jm-nav__badge--bad[title="2 critical in the last hour"]';
        $crawler = self::requestUntil($client, '/admin/jmonitor/requests', $badge);

        $jmonitor = $crawler->filter('.jm');
        static::assertSame(['Overview', 'Application', 'Stack'], $jmonitor->filter('.jm-nav__item')->each(static fn(Crawler $item): string => trim((string) $item->getNode(0)?->firstChild?->textContent)));
        static::assertSame(['/admin/jmonitor?period=1h', '/admin/jmonitor/requests?period=1h', '/admin/jmonitor/stack?period=1h'], $jmonitor->filter('.jm-nav__item')->each(static fn(Crawler $item): string => (string) $item->attr('href')));
        static::assertSame(['2'], $jmonitor->filter('[data-jm-slot="nav-application"] .jm-nav__badge')->each(static fn(Crawler $pill): string => (string) $pill->getNode(0)?->firstChild?->textContent));

        $cards = $jmonitor->filter('.jm-header nav.jm-subnav[aria-label="Application"] .jm-subnav__item');
        static::assertSame(
            [
                'Requests' => ['1 critical in the last hour'],
                'Queries' => [],
                'Cache' => [],
                'HTTP' => [],
                'Exceptions' => [],
                'Users' => [],
                'Background' => ['1 critical in the last hour'],
                'Probe' => [],
            ],
            array_combine(
                $cards->each(static fn(Crawler $card): string => $card->filter('span:first-of-type')->text()),
                $cards->each(static fn(Crawler $card): array => $card->filter('.jm-nav__badge')->each(static fn(Crawler $pill): string => (string) $pill->attr('title'))),
            ),
        );
        static::assertSame('/admin/jmonitor/background?period=1h', $cards->eq(6)->attr('href'));
        static::assertSame([1, 1, 1, 1, 1, 1, 1, 0], $cards->each(static fn(Crawler $card): int => $card->filter('svg.jm-icon[aria-hidden="true"]')->count()));

        $background = $client->request('GET', '/admin/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame('Application', trim((string) $background->filter('.jm .jm-nav__item[aria-current="page"]')->getNode(0)?->firstChild?->textContent));
        static::assertSame('Background', $background->filter('.jm .jm-subnav__item[aria-current="page"] span:first-of-type')->text());

        $fragment = $client->request('GET', '/admin/jmonitor/_fragment/background');
        static::assertResponseIsSuccessful();
        static::assertSame(['2 critical in the last hour'], $fragment->filter('template[data-jm-slot-content="nav-application"] .jm-nav__badge')->each(static fn(Crawler $pill): string => (string) $pill->attr('title')));
    }

    public function testTheFragmentIsRelayedAsIs(): void
    {
        $client = $this->client();

        $client->request('GET', '/admin/jmonitor/_fragment/requests');
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringContainsString('jm-screen', $html);
        static::assertStringNotContainsString('<html', $html);
        static::assertCount(0, (new Crawler($html))->filter('body.ea'));
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function testSortAndPeriodLinksStayOnThePage(): void
    {
        $client = $this->client();

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/admin/jmonitor/requests?period=6h&sort=avg&dir=asc', 'tr[data-jm-route="GET app_hello"]');

        static::assertSame('/admin/jmonitor/requests?period=6h&sort=avg&dir=desc', $crawler->filter('th.is-sorted a.jm-sort')->attr('href'));
    }

    public function testTheActionOfTheProbeScreenRunsThroughEasyAdmin(): void
    {
        $client = $this->client();

        $client->request('POST', '/admin/jmonitor/_action/probe', ['action' => 'ping'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/admin/jmonitor/probe');

        $crawler = $client->request('GET', '/admin/jmonitor/probe');
        static::assertCount(1, $crawler->filter('tr[data-jm-probe-runs="1"]'));

        $client->setServerParameters(self::USER);
        $client->request('POST', '/staff/jmonitor/_action/probe', ['action' => 'ping'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/staff/jmonitor/probe');
    }

    public function testTheStackShowsUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="php"]'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="symfony"]'));
        static::assertSame('/admin/jmonitor/stack', $crawler->filter('.jm .jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame(['a', '/admin/jmonitor/stack/php', 'jm-component-php'], [$crawler->filter('.jm [data-jm-component="php"]')->nodeName(), $crawler->filter('.jm [data-jm-component="php"]')->attr('href'), $crawler->filter('.jm [data-jm-component="php"]')->attr('id')]);
        static::assertCount(0, $crawler->filter('.jm h1'));
        static::assertSame(['Stack'], $crawler->filter('.jm .jm-screen > h2.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(1, $crawler->filter('.jm .jm-screen > .jm-ctiles > section.jm-ctiles__row[aria-label="Components"]'));
        static::assertCount(0, $crawler->filter('.jm .jm-lead, .jm .jm-checks, .jm .jm-guide, .jm .jm-heading, .jm .jm-components, .jm .jm-component'));
        static::assertSame(['', ''], [$crawler->filter('.jm p.jm-node[data-jm-node]')->attr('hidden'), $crawler->filter('.jm p.jm-node[data-jm-node]')->attr('data-jm-node-changed')]);
        static::assertSame('Read again now', $crawler->filter('.jm form[action="/admin/jmonitor/_action/stack"] button')->text());
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testTheQueuesShowUnderEasyAdmin(): void
    {
        $client = $this->client([
            'jmonitor' => ['stack' => ['end_of_life' => false, 'symfony' => ['flex' => false, 'advisories' => false, 'messenger' => true]]],
            'messenger' => true,
            'queuesOutput' => '{"transports":["async"]}' . "\n" . '{"name":"async","count":12}' . "\n",
        ]);

        $crawler = $client->request('GET', '/admin/jmonitor/background');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm .jm-screen > section#jm-messages > .jm-part__body > .jm-tiles > .jm-tally[data-jm-reading]'));
        static::assertSame('Counting…', $crawler->filter('.jm section#jm-messages .jm-tally__status')->text());
        $rest = (string) $crawler->filter('.jm a[data-jm-rest]')->attr('href');
        static::assertStringStartsWith('/admin/jmonitor/background?', $rest);
        static::assertStringContainsString('period=1h', $rest);

        $client->request('GET', '/admin/jmonitor/_fragment/background');
        static::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/admin/jmonitor/background');

        static::assertSame('Queues', $crawler->filter('.jm .jm-screen > section#jm-messages > .jm-part__body > .jm-tiles > .jm-tally .jm-tile__label')->text());
        static::assertSame([['async', '12']], $crawler->filter('.jm .jm-tally [data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]));
        static::assertCount(0, $crawler->filter('.jm [data-jm-reading]'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testADetailShowsUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/php');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="php"]'));
        static::assertSame('/admin/jmonitor/stack', $crawler->filter('.jm .jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame('/admin/jmonitor/stack/php', $crawler->filter('.jm .jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertCount(1, $crawler->filter('.jm form[action="/admin/jmonitor/_action/stack/php"] button'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        $client->request('POST', '/admin/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/admin/jmonitor/stack/php');
    }

    public function testAWebServerShowsUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK], 'fakeWebServer' => 'nginx']);
        $client->setServerParameters(self::ADMIN + ['SERVER_SOFTWARE' => 'nginx/1.26.2']);

        $client->request('GET', '/admin/jmonitor/stack');
        $crawler = $client->request('GET', '/admin/jmonitor/stack');

        static::assertResponseIsSuccessful();
        static::assertSame(['a', '/admin/jmonitor/stack/nginx'], [$crawler->filter('.jm [data-jm-component="nginx"]')->nodeName(), $crawler->filter('.jm [data-jm-component="nginx"]')->attr('href')]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/nginx');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="nginx"]'));
        static::assertSame('/admin/jmonitor/stack', $crawler->filter('.jm .jm-nav__item[aria-current="page"]')->attr('href'));
        static::assertSame('/admin/jmonitor/stack/nginx', $crawler->filter('.jm .jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertContains('Connections', $crawler->filter('.jm section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')));
        static::assertSame(['Nginx'], $crawler->filter('.jm h2.jm-chead__name.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $crawler->filter('.jm h1'));
        static::assertCount(0, $crawler->filter('.jm .jm-heading'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testTheMysqlDetailShowsUnderEasyAdminWithItsConnection(): void
    {
        $url = 'mysql://jmonitor:jmonitor@127.0.0.1:1/';
        $client = $this->client(['jmonitor' => ['stack' => self::STACK], 'connections' => ['shop' => ['url' => $url . 'shop'], 'a/b é' => ['url' => $url . 'reports']]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/mysql?connection=a/b%20%C3%A9');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="mysql.a/b é"]'));
        static::assertSame('/admin/jmonitor/stack/mysql', $crawler->filter('.jm .jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertSame(
            ['/admin/jmonitor/stack/mysql?connection=shop', '/admin/jmonitor/stack/mysql?connection=a/b%20%C3%A9'],
            $crawler->filter('.jm [data-jm-instances] a')->each(static fn(Crawler $link): string => (string) $link->attr('href')),
        );
        static::assertSame('/admin/jmonitor/_fragment/stack/mysql?connection=a/b%20%C3%A9', $crawler->filter('.jm [data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('a/b é', $crawler->filter('.jm form[action="/admin/jmonitor/_action/stack/mysql"] input[name="connection"]')->attr('value'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        $client->request('POST', '/admin/jmonitor/_action/stack/mysql', ['action' => 'refresh', 'connection' => 'a/b é'], server: self::SAME_ORIGIN);
        static::assertResponseRedirects('/admin/jmonitor/stack/mysql?connection=a/b%20%C3%A9');
    }

    public function testThePostgresqlDetailShowsUnderEasyAdmin(): void
    {
        if (!\is_string(getenv('JMONITOR_TEST_PGSQL_URL'))) {
            static::markTestSkipped('JMONITOR_TEST_PGSQL_URL is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => self::STACK], 'connections' => ['shop' => ['url' => '%env(JMONITOR_TEST_PGSQL_URL)%', 'server_version' => '17']]]);

        $client->request('GET', '/admin/jmonitor/stack/postgresql?connection=shop');
        $crawler = self::requestUntil($client, '/admin/jmonitor/stack/postgresql?connection=shop&rest=1', '.jm section.jm-dcard[aria-label="Tables"]');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="postgresql.shop"]'));
        static::assertCount(0, $crawler->filter('.jm [data-jm-component="postgresql.shop"] .jm-chead__version, .jm [data-jm-component="postgresql.shop"] .jm-chead__line'), 'under EasyAdmin, a component read just now shows neither its version nor its address');
        static::assertSame('jm-chead jm-chead--bare', $crawler->filter('.jm [data-jm-component="postgresql.shop"]')->attr('class'));
        static::assertSame(['PostgreSQL · shop'], $crawler->filter('.jm h2.jm-chead__name.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $crawler->filter('.jm h1'));
        static::assertCount(1, $crawler->filter('.jm section.jm-dcard[aria-label="Tables"]'));
        static::assertSame('/admin/jmonitor/stack/postgresql', $crawler->filter('.jm .jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertSame('shop', $crawler->filter('.jm form[action="/admin/jmonitor/_action/stack/postgresql"] input[name="connection"]')->attr('value'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testTheRedisDetailShowsUnderEasyAdmin(): void
    {
        if (!\is_string(getenv('JMONITOR_TEST_REDIS_URL'))) {
            static::markTestSkipped('JMONITOR_TEST_REDIS_URL is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => self::STACK + ['redis' => ['connections' => ['cache' => (string) getenv('JMONITOR_TEST_REDIS_URL')]]]]]);

        $client->request('GET', '/admin/jmonitor/stack/redis?connection=cache');
        $crawler = self::requestUntil($client, '/admin/jmonitor/stack/redis?connection=cache&rest=1', '.jm section.jm-dcard[aria-label="Performance"]');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertCount(1, $crawler->filter('.jm [data-jm-component="redis.cache"]'));
        static::assertCount(0, $crawler->filter('.jm [data-jm-component="redis.cache"] .jm-chead__version, .jm [data-jm-component="redis.cache"] .jm-chead__line'), 'under EasyAdmin, a component read just now shows neither its version nor its address');
        static::assertSame('jm-chead jm-chead--bare', $crawler->filter('.jm [data-jm-component="redis.cache"]')->attr('class'));
        static::assertSame(['Persistence', 'Memory', 'Performance'], \array_slice($crawler->filter('.jm section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')), 3));
        static::assertSame('/admin/jmonitor/stack/redis', $crawler->filter('.jm .jm-subnav__item[aria-current="page"]')->attr('href'));
        static::assertSame('cache', $crawler->filter('.jm form[action="/admin/jmonitor/_action/stack/redis"] input[name="connection"]')->attr('value'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testRefreshWorksThroughEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack');
        static::assertCount(1, $crawler->filter('.jm form[action="/admin/jmonitor/_action/stack"] button'));

        $client->request('POST', '/admin/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/admin/jmonitor/stack');

        $client->request('POST', '/admin/jmonitor/_action/stack', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $client->request('GET', '/admin/jmonitor/stack');
        static::assertResponseIsSuccessful();
    }

    public function testWithCsrfTheActionNeedsTheTokenOfThePage(): void
    {
        $client = $this->client(['csrf' => true]);

        $crawler = $client->request('GET', '/admin/jmonitor/probe');
        static::assertResponseIsSuccessful();
        $token = $crawler->filter('.jm form[action="/admin/jmonitor/_action/probe"] input[name="token"]');
        static::assertCount(1, $token);

        $client->request('POST', '/admin/jmonitor/_action/probe', ['action' => 'ping'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(403);

        $client->request('POST', '/admin/jmonitor/_action/probe', ['action' => 'ping', 'token' => (string) $token->attr('value')], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
    }

    public function testWithoutPermissionEveryUserOfTheBackOfficeSeesThePage(): void
    {
        $client = $this->client();

        $client->request('GET', '/staff/jmonitor', server: self::USER);

        static::assertResponseStatusCodeSame(200);
    }

    public function testWithoutAPathRuleThePermissionIsTheOnlyGuard(): void
    {
        $client = $this->client(['jmonitor' => ['easyadmin' => ['permission' => 'ROLE_ADMIN']], 'open' => true]);
        $client->setServerParameters([]);

        foreach ([[], self::USER] as $user) {
            $status = $user === [] ? 401 : 403;
            $client->request('GET', '/admin/jmonitor', server: $user);
            static::assertResponseStatusCodeSame($status);
            $client->request('GET', '/admin/jmonitor/_fragment/probe', server: $user);
            static::assertResponseStatusCodeSame($status);
            $client->request('POST', '/admin/jmonitor/_action/probe', ['action' => 'ping'], server: $user + self::SAME_ORIGIN);
            static::assertResponseStatusCodeSame($status);
        }

        $client->request('GET', '/admin/jmonitor', server: self::ADMIN);
        static::assertResponseStatusCodeSame(200);

        self::ensureKernelShutdown();
        $client = $this->client(['open' => true]);
        $client->setServerParameters([]);

        $client->request('GET', '/admin/jmonitor');
        static::assertResponseStatusCodeSame(200);
    }

    public function testThePermissionComesOnTopOfTheBackOffice(): void
    {
        $client = $this->client(['jmonitor' => ['easyadmin' => ['permission' => 'ROLE_SUPER_ADMIN']]]);

        $client->request('GET', '/admin/jmonitor', server: self::SUPER);
        static::assertResponseStatusCodeSame(200);

        $client->request('GET', '/admin/jmonitor');
        static::assertResponseStatusCodeSame(403);
        $client->request('GET', '/admin/jmonitor/_fragment/probe');
        static::assertResponseStatusCodeSame(403);
        $client->request('POST', '/admin/jmonitor/_action/probe', ['action' => 'ping'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', '/admin/jmonitor/probe', server: self::SUPER);
        static::assertResponseStatusCodeSame(200);
        static::assertSame('0', $crawler->filter('.jm-tile__value')->text());
        static::assertCount(0, $crawler->filter('tr[data-jm-probe-runs]'));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function emptyPermissions(): iterable
    {
        yield 'variable empty' => ['%env(JMONITOR_TEST_PERMISSION)%', ''];
        yield 'variable empty, with a default' => ['%env(default::JMONITOR_TEST_PERMISSION)%', ''];
        yield 'variable absent, with a default' => ['%env(default::JMONITOR_TEST_PERMISSION)%', null];
    }

    #[DataProvider('emptyPermissions')]
    public function testAnEmptyPermissionAtRuntimeOpensNothing(string $permission, ?string $variable): void
    {
        if ($variable !== null) {
            self::setVariable('JMONITOR_TEST_PERMISSION', $variable);
        }
        $client = $this->client(['jmonitor' => ['easyadmin' => ['permission' => $permission]]]);
        $client->setServerParameters(self::SUPER);

        $client->request('GET', '/admin/jmonitor');
        static::assertResponseStatusCodeSame(403);
        $client->request('GET', '/admin/jmonitor/_fragment/probe');
        static::assertResponseStatusCodeSame(403);
        $client->request('POST', '/admin/jmonitor/_action/probe', ['action' => 'ping'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(403);
    }

    public function testAMissingPermissionVariableOnlyBreaksThePageOfJmonitor(): void
    {
        $client = $this->client(['jmonitor' => ['easyadmin' => ['permission' => '%env(JMONITOR_TEST_ABSENT)%']]]);

        $client->request('GET', '/hello/world');
        static::assertResponseStatusCodeSame(200);
        $client->request('GET', '/admin');
        static::assertResponseStatusCodeSame(200);
        $client->request('GET', '/admin/jmonitor');
        static::assertResponseStatusCodeSame(500);
    }

    public function testTheAssetsCarryTheNonceOfTheApplication(): void
    {
        $client = $this->client(['nonce' => true]);

        $crawler = $client->request('GET', '/admin/jmonitor/requests');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('script[src*="/bundles/jmonitor/"][nonce="n0nce"]'));
        static::assertCount(2, $crawler->filter('link[rel="stylesheet"][href*="/bundles/jmonitor/"][nonce="n0nce"]'));

        self::ensureKernelShutdown();
        $client = $this->client();

        $crawler = $client->request('GET', '/admin/jmonitor/requests');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('script[src*="/bundles/jmonitor/"]'));
        static::assertCount(2, $crawler->filter('link[rel="stylesheet"][href*="/bundles/jmonitor/"]'));
        static::assertCount(0, $crawler->filter('script[src*="/bundles/jmonitor/"][nonce]'));
        static::assertCount(0, $crawler->filter('link[href*="/bundles/jmonitor/"][nonce]'));
    }

    public function testAnOldTabAddressIsNotFound(): void
    {
        $client = $this->client();

        $client->request('GET', '/admin/jmonitor/mysql');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/admin/jmonitor/Nope');
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/admin/jmonitor/_action/probe');
        static::assertResponseStatusCodeSame(405);
    }

    public function testThePageSaysWhenRecordingIsOff(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['enabled' => false]]]);

        $crawler = $client->request('GET', '/admin/jmonitor/requests');

        static::assertResponseIsSuccessful();
        static::assertSame('recording_disabled', $crawler->filter('.jm-screen')->attr('data-jm-state'));
    }

    private static function setVariable(string $name, string $value): void
    {
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }

    private static function unsetVariable(string $name): void
    {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }

    /**
     * @return list<string>
     */
    private static function urlsOf(Crawler $jmonitor): array
    {
        return [
            ...$jmonitor->filter('[href]')->each(static fn(Crawler $node): string => (string) $node->attr('href')),
            ...$jmonitor->filter('[data-jm-fragment-url]')->each(static fn(Crawler $node): string => (string) $node->attr('data-jm-fragment-url')),
        ];
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, messenger?: bool, scheduler?: bool, csrf?: bool, nonce?: bool, open?: bool, fakeWebServer?: string, queuesOutput?: string, connections?: array<string, array<string, mixed>>} $options
     */
    private function client(array $options = []): KernelBrowser
    {
        $options['jmonitor'] = array_replace_recursive(
            ['easyadmin' => true, 'recording' => ['enabled' => true, 'flush_interval' => 1, 'buffer_dir' => $this->bufferDir]],
            $options['jmonitor'] ?? [],
        );
        $client = static::createClient($options);
        $client->setServerParameters(self::ADMIN);

        return $client;
    }

    /**
     * @param array{environment?: string, debug?: bool, jmonitor?: array<string, mixed>, messenger?: bool, scheduler?: bool, csrf?: bool, nonce?: bool, open?: bool, fakeWebServer?: string, queuesOutput?: string, connections?: array<string, array<string, mixed>>} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel(
            $options['environment'] ?? 'test',
            $options['debug'] ?? true,
            $options['jmonitor'] ?? [],
            withMessenger: $options['messenger'] ?? false,
            withScheduler: $options['scheduler'] ?? false,
            withEmbedHost: true,
            withCsrf: $options['csrf'] ?? false,
            withEasyAdmin: true,
            withCspNonce: $options['nonce'] ?? false,
            withOpenBackOffice: $options['open'] ?? false,
            fakeWebServer: $options['fakeWebServer'] ?? null,
            queuesOutput: $options['queuesOutput'] ?? null,
            connections: $options['connections'] ?? [],
        );
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }
}
