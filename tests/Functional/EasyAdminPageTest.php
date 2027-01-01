<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\BrowserKit\Cookie;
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
            static::assertSame($id, $crawler->filter('.jm #jm-modal[open] [data-jm-modal-content]')->attr('data-jm-modal-content'), $id);
            static::assertSame(['/admin/jmonitor?period=1h', '/admin/jmonitor/_fragment/' . $id . '?period=1h'], [$crawler->filter('.jm a[data-jm-modal-close]')->attr('href'), explode('&', (string) $crawler->filter('.jm [data-jm-modal-content]')->attr('data-jm-fragment-url'))[0]], $id);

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
        static::assertCount(0, $crawler->filter('.jm #jm-modal[open] .jm-modal__aside'));
        static::assertSame(['jm-tasks'], $crawler->filter('.jm #jm-modal[open] .jm-modal__main')->children()->each(static fn(Crawler $section): string => (string) $section->attr('id')));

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
        static::assertCount(0, $jmonitor->filter('.jm-nav, .jm-header__inner'));
        static::assertSame('/admin/jmonitor?period=1h', $jmonitor->filter('.jm-segmented__item')->eq(0)->attr('href'));
        static::assertSame('/admin/jmonitor?period=24h', $jmonitor->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('/admin/jmonitor/_fragment', $jmonitor->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/admin/jmonitor/requests?period=1h', $jmonitor->filter('a#jm-digest-requests-open')->attr('href'));
        static::assertSame('jm-screen jm-screen--wide', $jmonitor->filter('.jm-screen')->attr('class'));
        static::assertCount(1, $jmonitor->filter('.jm-toolbar button#jm-drawer-toggle[popovertarget="jm-drawer"]'));
        static::assertCount(1, $jmonitor->filter('.jm-toolbar button#jm-tv-toggle[hidden]'));
        static::assertCount(1, $jmonitor->filter('[data-jm-live] > [data-jm-tv-head]'));
        $permission = $jmonitor->filter('.jm-toolbar #jm-drawer [data-jm-setting="Permission"]');
        static::assertSame('Permission access_control only jmonitor.easyadmin.permission', $permission->text(), 'the permission of the host that shows the page');
        foreach (self::urlsOf($jmonitor) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        $client->request('GET', '/admin/jmonitor/_fragment');

        static::assertResponseIsSuccessful();
        static::assertStringContainsString('<template data-jm-slot-content="drawer">', (string) $client->getResponse()->getContent());
        static::assertStringContainsString('<code class="jm-drawer__key">jmonitor.easyadmin.permission</code>', (string) $client->getResponse()->getContent(), 'a refresh under EasyAdmin keeps its permission');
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
        $version = $crawler->filter('.content-header .content-header-title > h1.title > .jm.jm--easyadmin > [data-jm-slot="version"] > a#jm-version-open');
        static::assertSame(['/admin/jmonitor/jmonitor?period=1h', '/admin/jmonitor/_fragment/jmonitor?period=1h'], [$version->attr('href'), $version->attr('data-jm-modal')]);
        static::assertSame('Monitoring', self::titleOf($crawler), 'the title of the page is in the header of EasyAdmin');
        static::assertSame(['Overview'], $jmonitor->filter('.jm-screen > h2.jm-visually-hidden, .jm-screen > .jm-heading > h2.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()), 'the name of the screen is told to a screen reader only');
        static::assertSame(['Requests'], $jmonitor->filter('dialog#jm-modal[open] h2#jm-modal-title')->each(static fn(Crawler $title): string => $title->text()), 'the modal sits in the box of the page, where its styles apply');
        static::assertStringContainsString('JMonitor — Requests', $crawler->filter('title')->text());

        static::assertCount(1, $crawler->filter('.content-header > .content-header-title + .jm.jm--easyadmin[data-jm-theme="auto"] > [data-jm-slot="alerts"]'), 'the counters are beside the title, out of it');

        $actions = $crawler->filter('.content-header .page-actions > .jm');
        static::assertCount(1, $actions, 'the period and Live are in place of the actions of EasyAdmin');
        static::assertSame(['jm jm--easyadmin ea-not-prose', 'auto'], [$actions->attr('class'), $actions->attr('data-jm-theme')]);
        static::assertSame(['jm-toolbar'], $actions->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertCount(1, $actions->filter('nav.jm-period'));
        static::assertCount(1, $crawler->filter('[data-jm-live-toggle]'));
        static::assertCount(1, $actions->filter('[data-jm-live-toggle]'));
        static::assertCount(0, $jmonitor->filter('.jm-toolbar'));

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
        static::assertFalse($response->headers->has('X-Frame-Options'), 'the frames are those the host allows');
    }

    public function testEveryScreenKeepsTheSameHeaderOfEasyAdminAndNoTitleInItsContent(): void
    {
        $client = $this->client();

        foreach (['', '/requests', '/background', '/http', '/stack', '/stack/php'] as $path) {
            $crawler = $client->request('GET', '/admin/jmonitor' . $path);

            static::assertResponseIsSuccessful($path);
            static::assertSame(['Monitoring'], [self::titleOf($crawler)], $path);
            static::assertCount(1, $crawler->filter('.content-header .content-header-title > h1.title'), $path);
            static::assertCount(1, $crawler->filter('.content-header .page-actions > .jm > .jm-toolbar > [data-jm-live-toggle]'), $path);
            static::assertCount(0, $crawler->filter('#main .jm-toolbar, #main .jm-heading__title'), $path);
            static::assertCount(1, $crawler->filter('#main .jm-screen h2.jm-visually-hidden'), $path);
            static::assertCount(0, $crawler->filter('#main .jm-nav, #main .jm-header'), $path);
        }
    }

    public function testARefreshUnderEasyAdminKeepsTheTitleOfItsHeader(): void
    {
        $client = $this->client();

        foreach (['', 'requests', 'background', 'stack', 'stack/php'] as $path) {
            $fragment = $client->request('GET', '/admin/jmonitor/_fragment' . ($path === '' ? '' : '/' . $path));

            static::assertResponseIsSuccessful($path);
            static::assertCount(0, $fragment->filter('h1, .jm-heading__title, .jm-toolbar'), $path . ': a refresh shows no title of its own and no actions, the header of EasyAdmin has them');
            static::assertCount(1, $fragment->filter(\in_array($path, ['requests', 'background', 'stack/php'], true) ? 'h2#jm-modal-title' : '.jm-screen h2.jm-visually-hidden'), $path);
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

    public function testTheModalOfRequestsLeadsFromItsCheckToItsTableUnderEasyAdmin(): void
    {
        $client = $this->client();

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        $crawler = self::requestUntil($client, '/admin/jmonitor/requests', 'tr[data-jm-route="GET app_boom"][data-jm-requests="1"]');
        $modal = $crawler->filter('.jm #jm-modal[open]');

        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Requests', $modal->filter('h2#jm-modal-title')->text());
        static::assertSame(['Traffic', 'Responses Critical', 'Response time'], $modal->filter('h3.jm-dheading')->each(static fn(Crawler $heading): string => $heading->text()));
        static::assertSame(
            ['/admin/jmonitor/requests?period=1h&hide=5xx', '/admin/jmonitor/_fragment/requests?period=1h&hide=5xx'],
            [$modal->filter('#jm-plot-requests-responses-5xx')->attr('href'), $modal->filter('#jm-plot-requests-responses-5xx')->attr('data-jm-modal')],
        );
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-tile'));
        $check = $modal->filter('[data-jm-check="requests.server_errors"] a');
        static::assertSame(['1 server error', '1'], [$check->text(), $modal->filter('.jm-slist [data-jm-figure="5xx"] .jm-tag')->text()]);
        static::assertSame(['/admin/jmonitor/requests?period=1h&sort=problems&dir=desc#jm-routes-wrap', '/admin/jmonitor/_fragment/requests?period=1h&sort=problems&dir=desc'], [$check->attr('href'), $check->attr('data-jm-modal')]);
        $tag = $modal->filter('tr[data-jm-route="GET app_boom"] a.jm-tag--bad');
        static::assertSame(['/admin/jmonitor/exceptions?period=1h', '/admin/jmonitor/_fragment/exceptions?period=1h'], [$tag->attr('href'), $tag->attr('data-jm-modal')]);
        static::assertCount(1, $client->request('GET', '/admin/jmonitor/_fragment?cards=1')->filter('.jm-digest--requests[data-jm-verdict="bad"]'));
    }

    public function testTheModalOfQueriesLeadsFromItsCheckToItsTablesUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['recording' => ['sql' => ['slow_threshold' => 60000]]]]);

        $client->request('GET', '/n-plus-one');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/admin/jmonitor/queries', 'tr[data-jm-nplus1="GET app_n_plus_one"][data-jm-repeats-max="12"]');
        $modal = $crawler->filter('.jm #jm-modal[open]');

        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Queries', $modal->filter('h2#jm-modal-title')->text());
        static::assertSame(['Activity', 'Slow queries', 'Repeated queries (N+1) Warning'], $modal->filter('h3.jm-dheading')->each(static fn(Crawler $heading): string => $heading->text()));
        static::assertSame(
            ['/admin/jmonitor/queries?period=1h&hide=select', '/admin/jmonitor/_fragment/queries?period=1h&hide=select'],
            [$modal->filter('#jm-plot-queries-statements-select')->attr('href'), $modal->filter('#jm-plot-queries-statements-select')->attr('data-jm-modal')],
        );
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-tile'));
        $check = $modal->filter('[data-jm-check="queries.repeated"] a');
        static::assertSame(['1 repeated query (N+1)', '1'], [$check->text(), $modal->filter('#jm-detail-queries-repeats [data-jm-figure="repeated query"]')->attr('data-jm-value')]);
        static::assertSame('/admin/jmonitor/queries?period=1h#jm-nplus1-wrap', $check->attr('href'));
        static::assertSame('/admin/jmonitor/queries?period=1h&all=nplus1#jm-nplus1-wrap', $modal->filter('tr[data-jm-query][data-jm-executions="12"] a.jm-tag--warn')->attr('href'));
        static::assertSame('Repeated queries (N+1)', $modal->filter('#jm-nplus1-wrap')->attr('aria-label'));
        static::assertCount(0, $crawler->filter('.jm .jm-panel__meta'));

        $requests = $client->request('GET', '/admin/jmonitor/requests');
        static::assertResponseIsSuccessful();
        $tag = $requests->filter('.jm tr[data-jm-route="GET app_n_plus_one"] a.jm-tag--warn');
        static::assertSame(['/admin/jmonitor/queries?period=1h&all=nplus1#jm-nplus1-wrap', '/admin/jmonitor/_fragment/queries?period=1h&all=nplus1'], [$tag->attr('href'), $tag->attr('data-jm-modal')]);
    }

    public function testTheModalOfHttpLeadsFromItsCheckToItsTableUnderEasyAdmin(): void
    {
        $client = $this->client();

        $client->request('GET', '/call');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/call-down');
        static::assertResponseIsSuccessful();
        self::requestUntil($client, '/admin/jmonitor/http', '.jm-sheet[data-jm-host="api.example.com:8443"][data-jm-calls="1"]');
        $crawler = self::requestUntil($client, '/admin/jmonitor/http', '.jm-sheet[data-jm-host="down.example.com"][data-jm-calls="1"]');
        $modal = $crawler->filter('.jm #jm-modal[open]');

        static::assertSame(['Monitoring'], [self::titleOf($crawler)]);
        static::assertSame('HTTP', $modal->filter('h2#jm-modal-title')->text());
        $check = $modal->filter('[data-jm-check] a');
        static::assertCount(1, $check);
        static::assertSame(['http.failures', '1 call without an answer', '1 Critical'], [$check->closest('[data-jm-check]')?->attr('data-jm-check'), $check->text(), $modal->filter('[data-jm-figure="No answer"] dd')->text()]);
        static::assertSame('/admin/jmonitor/http?period=1h&sort=problems&dir=desc#jm-hosts-wrap', $check->attr('href'));

        $sorted = $client->request('GET', (string) $check->attr('href'));

        static::assertResponseIsSuccessful();
        static::assertSame(['down.example.com', 'api.example.com:8443'], $sorted->filter('.jm #jm-hosts-wrap .jm-sheet')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-host')));
    }

    public function testTheCardsTakeTheToneOfTheirChecksAndOpenTheirModalUnderEasyAdmin(): void
    {
        $client = $this->client();
        $application = new Application($client->getKernel());
        $application->setAutoExit(false);

        $client->request('GET', '/boom');
        static::assertResponseStatusCodeSame(500);
        static::assertSame(1, (new ApplicationTester($application))->run(['command' => 'app:work', '--fail' => true]));
        self::requestUntil($client, '/admin/jmonitor?rest=1', '.jm .jm-digest--requests[data-jm-verdict="bad"]');
        $crawler = self::requestUntil($client, '/admin/jmonitor?rest=1', '.jm .jm-digest--background[data-jm-verdict="bad"]');

        $jmonitor = $crawler->filter('.jm');
        static::assertCount(0, $jmonitor->filter('.jm-nav'));
        static::assertSame(
            ['requests.server_errors', 'commands.failed'],
            $crawler->filter('.content-header > .jm a[data-jm-alert]:not([href*="/stack/"])')->each(static fn(Crawler $alert): string => (string) $alert->attr('data-jm-alert')),
            'the counters stand beside the title of the page; the checks of the stack depend on the machine',
        );
        static::assertCount(1, $jmonitor->filter('dialog#jm-modal'));
        static::assertCount(0, $jmonitor->filter('dialog#jm-modal[open]'));

        $open = $jmonitor->filter('#jm-digest-background-open');
        static::assertSame(['/admin/jmonitor/background?period=1h#jm-commands', '/admin/jmonitor/_fragment/background?period=1h'], [$open->attr('href'), $open->attr('data-jm-modal')]);

        $background = $client->request('GET', '/admin/jmonitor/background');
        static::assertResponseIsSuccessful();
        static::assertSame('Background', $background->filter('.jm #jm-modal[open] h2#jm-modal-title')->text());

        $fragment = $client->request('GET', '/admin/jmonitor/_fragment/background');
        static::assertResponseIsSuccessful();
        static::assertCount(0, $fragment->filter('template[data-jm-slot-content]'));
        static::assertSame([['commands.failed', 'bad']], $fragment->filter('[data-jm-check]')->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), (string) $check->attr('data-jm-severity')]));
        static::assertSame('/admin/jmonitor/background?period=1h&sort=commands.problems&dir=desc#jm-commands', $fragment->filter('[data-jm-check] a')->attr('href'));
    }

    public function testTheFragmentIsRelayedAsIs(): void
    {
        $client = $this->client();

        $client->request('GET', '/admin/jmonitor/_fragment/requests');
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringContainsString('jm-modal__frame', $html);
        static::assertStringNotContainsString('<html', $html);
        static::assertCount(0, (new Crawler($html))->filter('body.ea'));
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        static::assertFalse($response->headers->has('X-Frame-Options'), 'the frames are those the host allows');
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
        static::assertSame(['jm-card jm-srv', 'jm-card jm-pills'], $crawler->filter('.jm .jm-screen > .jm-stack')->children()->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        static::assertCount(1, $crawler->filter('.jm .jm-pill[data-jm-component="symfony"]'));
        $pill = $crawler->filter('.jm .jm-pill[data-jm-component="php"]');
        static::assertSame(['a', '/admin/jmonitor/stack/php?period=1h', '/admin/jmonitor/_fragment/stack/php?period=1h', 'jm-component-php'], [$pill->nodeName(), $pill->attr('href'), $pill->attr('data-jm-modal'), $pill->attr('id')]);
        static::assertSame('/admin/jmonitor/stack/system?period=1h', $crawler->filter('.jm .jm-srv #jm-component-system')->attr('href'));
        static::assertCount(0, $crawler->filter('.jm h1, .jm #jm-modal[open], .jm p.jm-node'));
        static::assertSame(['Overview'], $crawler->filter('.jm .jm-screen > h2.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $crawler->filter('form[action^="/admin/jmonitor/_action"]'), 'the whole stack is not read again at once');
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
        static::assertCount(1, $crawler->filter('.jm #jm-modal[open] section#jm-messages > .jm-mtally[data-jm-reading]'));
        static::assertSame('Counting…', $crawler->filter('.jm .jm-mtally__status')->text());
        $rest = (string) $crawler->filter('.jm #jm-modal a[data-jm-rest]')->attr('href');
        static::assertStringStartsWith('/admin/jmonitor/background?', $rest);
        static::assertStringContainsString('period=1h', $rest);

        $client->request('GET', '/admin/jmonitor/_fragment/background');
        static::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/admin/jmonitor/background');

        static::assertSame('Queues', $crawler->filter('.jm #jm-modal[open] section#jm-messages > .jm-mtally .jm-mtally__label')->text());
        static::assertSame([['async', '12']], $crawler->filter('.jm .jm-mtally [data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]));
        static::assertCount(0, $crawler->filter('.jm #jm-modal [data-jm-reading]'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testAComponentOpensInItsModalUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/php');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        $modal = $crawler->filter('.jm dialog#jm-modal[open]');
        static::assertSame(['php', 'PHP'], [$modal->filter('.jm-modal__head')->attr('data-jm-component'), $modal->filter('h2#jm-modal-title')->text()]);
        static::assertMatchesRegularExpression('/^read /', $modal->filter('.jm-modal__head .jm-modal__note')->text());
        static::assertCount(1, $modal->filter('.jm-modal__head form[action="/admin/jmonitor/_action/stack/php"] button'));
        static::assertCount(1, $crawler->filter('form[action^="/admin/jmonitor/_action"]'), 'the header of EasyAdmin does not hold the action of a component');
        static::assertCount(1, $crawler->filter('.jm .jm-stack #jm-component-php'), 'the pill that opens it is on the page behind');
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-chead'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        $client->request('POST', '/admin/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/admin/jmonitor/stack/php');
    }

    public function testAComponentIsAPageUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        $crawler = $client->request('GET', '/admin/jmonitor/dashboards/php');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        static::assertSame(['Monitoring'], [self::titleOf($crawler)]);
        static::assertCount(1, $crawler->filter('.content-header .page-actions > .jm > .jm-toolbar .jm-period--off'));
        static::assertCount(1, $crawler->filter('.content-header .page-actions > .jm > .jm-toolbar [data-jm-tv-toggle]'));
        static::assertSame('/admin/jmonitor/_fragment/dashboards/php', $crawler->filter('#main [data-jm-live]')->attr('data-jm-fragment-url'));
        static::assertSame(['php', 'PHP'], [$crawler->filter('#main .jm-tabpage > .jm-modal__head')->attr('data-jm-component'), $crawler->filter('#main h2#jm-tab-title')->text()]);
        static::assertCount(1, $crawler->filter('#main form[action="/admin/jmonitor/_action/dashboards/php"] button#jm-tab-action-refresh'));
        static::assertCount(0, $crawler->filter('.jm h1, .jm dialog, .jm .jm-stack, #main .jm-toolbar'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        static::assertCount(0, $client->request('GET', '/admin/jmonitor/_fragment/dashboards/php')->filter('h1, .jm-toolbar'));

        $client->request('POST', '/admin/jmonitor/_action/dashboards/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/admin/jmonitor/dashboards/php');
    }

    public function testTheRowOfTabsHeadsTheContentUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);
        $client->getCookieJar()->set(new Cookie('jmonitor_tabs', 'php'));

        $crawler = $client->request('GET', '/admin/jmonitor?period=6h');
        $row = $crawler->filter('#main .jm > nav.jm-tabs[data-jm-slot="tabs"]:first-child');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $row);
        static::assertCount(1, $crawler->filter('#main .jm > nav.jm-tabs + [data-jm-live]'));
        static::assertCount(0, $crawler->filter('.content-header .jm-tabs'));
        static::assertSame(['/admin/jmonitor?period=6h', '/admin/jmonitor/dashboards/php?period=6h'], [$row->filter('#jm-tab-overview')->attr('href'), $row->filter('#jm-tab-php')->attr('href')]);
        static::assertSame(['php'], $row->filter('[data-jm-pinnable]')->reduce(static fn(Crawler $tab): bool => $tab->attr('hidden') === null)->each(static fn(Crawler $tab): string => (string) $tab->attr('data-jm-pinnable')));

        $crawler = $client->request('GET', '/admin/jmonitor/dashboards/php');

        static::assertSame(['jm-tab-php'], $crawler->filter('#main .jm-tabs a[aria-current="page"]')->each(static fn(Crawler $tab): string => (string) $tab->attr('id')));
        static::assertSame('php', $crawler->filter('#main button#jm-tab-action-pin')->attr('data-jm-pin'));
        static::assertCount(1, $client->request('GET', '/admin/jmonitor/_fragment/dashboards/php')->filter('template[data-jm-slot-content="tabs"]'));
    }

    public function testAWebServerShowsUnderEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK], 'fakeWebServer' => 'nginx']);
        $client->setServerParameters(self::ADMIN + ['SERVER_SOFTWARE' => 'nginx/1.26.2']);

        $client->request('GET', '/admin/jmonitor');
        $crawler = $client->request('GET', '/admin/jmonitor');

        static::assertResponseIsSuccessful();
        static::assertSame(['a', '/admin/jmonitor/stack/nginx?period=1h'], [$crawler->filter('.jm .jm-pill[data-jm-component="nginx"]')->nodeName(), $crawler->filter('.jm .jm-pill[data-jm-component="nginx"]')->attr('href')]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/nginx');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        $modal = $crawler->filter('.jm dialog#jm-modal[open]');
        static::assertSame(['nginx', 'Nginx'], [$modal->filter('.jm-modal__head')->attr('data-jm-component'), $modal->filter('h2#jm-modal-title')->text()]);
        static::assertContains('Connections', $modal->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')));
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-heading'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testTheMysqlModalShowsUnderEasyAdminWithItsConnection(): void
    {
        $url = 'mysql://jmonitor:jmonitor@127.0.0.1:1/';
        $client = $this->client(['jmonitor' => ['stack' => self::STACK], 'connections' => ['shop' => ['url' => $url . 'shop'], 'a/b é' => ['url' => $url . 'reports']]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/mysql?connection=a/b%20%C3%A9');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        $modal = $crawler->filter('.jm dialog#jm-modal[open]');
        static::assertCount(1, $modal->filter('.jm-modal__head[data-jm-component="mysql.a/b é"]'));
        static::assertSame(
            ['/admin/jmonitor/stack/mysql?connection=shop', '/admin/jmonitor/stack/mysql?connection=a/b%20%C3%A9'],
            $modal->filter('.jm-modal__nav [data-jm-instances] a')->each(static fn(Crawler $link): string => (string) $link->attr('href')),
        );
        static::assertSame(
            ['/admin/jmonitor/_fragment/stack/mysql?connection=shop', '/admin/jmonitor/_fragment/stack/mysql?connection=a/b%20%C3%A9'],
            $modal->filter('.jm-modal__nav [data-jm-instances] a')->each(static fn(Crawler $link): string => (string) $link->attr('data-jm-modal')),
        );
        static::assertSame('/admin/jmonitor/_fragment/stack/mysql?connection=a/b%20%C3%A9', $modal->filter('.jm-modal__frame')->attr('data-jm-fragment-url'));
        static::assertSame('a/b é', $modal->filter('form[action="/admin/jmonitor/_action/stack/mysql"] input[name="connection"]')->attr('value'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }

        $client->request('POST', '/admin/jmonitor/_action/stack/mysql', ['action' => 'refresh', 'connection' => 'a/b é'], server: self::SAME_ORIGIN);
        static::assertResponseRedirects('/admin/jmonitor/stack/mysql?connection=a/b%20%C3%A9');
    }

    public function testThePostgresqlModalShowsUnderEasyAdmin(): void
    {
        if (!\is_string(getenv('JMONITOR_TEST_PGSQL_URL'))) {
            static::markTestSkipped('JMONITOR_TEST_PGSQL_URL is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => self::STACK], 'connections' => ['shop' => ['url' => '%env(JMONITOR_TEST_PGSQL_URL)%', 'server_version' => '17']]]);

        $client->request('GET', '/admin/jmonitor/stack/postgresql?connection=shop');
        $crawler = self::requestUntil($client, '/admin/jmonitor/stack/postgresql?connection=shop&rest=1', '.jm section.jm-dcard[aria-label^="Tables"]');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        $modal = $crawler->filter('.jm dialog#jm-modal[open]');
        $head = $modal->filter('.jm-modal__head[data-jm-component="postgresql.shop"]');
        static::assertSame('PostgreSQL · shop', $head->filter('h2#jm-modal-title')->text(), 'the head of a modal is the same under EasyAdmin');
        static::assertCount(1, $head->filter('.jm-modal__note'), 'the version and the address are in the cards');
        static::assertCount(0, $crawler->filter('.jm h1, .jm .jm-chead'));
        static::assertCount(1, $modal->filter('section.jm-dcard[aria-label^="Tables"]'));
        static::assertSame('shop', $modal->filter('form[action="/admin/jmonitor/_action/stack/postgresql"] input[name="connection"]')->attr('value'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testTheRedisModalShowsUnderEasyAdmin(): void
    {
        if (!\is_string(getenv('JMONITOR_TEST_REDIS_URL'))) {
            static::markTestSkipped('JMONITOR_TEST_REDIS_URL is not set.');
        }
        $client = $this->client(['jmonitor' => ['stack' => self::STACK + ['redis' => ['connections' => ['cache' => (string) getenv('JMONITOR_TEST_REDIS_URL')]]]]]);

        $client->request('GET', '/admin/jmonitor/stack/redis?connection=cache');
        $crawler = self::requestUntil($client, '/admin/jmonitor/stack/redis?connection=cache&rest=1', '.jm section.jm-dcard[aria-label="Commands"]');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body.ea'));
        $modal = $crawler->filter('.jm dialog#jm-modal[open]');
        $head = $modal->filter('.jm-modal__head[data-jm-component="redis.cache"]');
        static::assertSame('Redis · cache', $head->filter('h2#jm-modal-title')->text());
        static::assertCount(1, $head->filter('.jm-modal__note'), 'the version and the address are in the cards');
        static::assertSame(['Persistence', 'Memory', 'Connections', 'Commands'], \array_slice($modal->filter('section.jm-dcard')->each(static fn(Crawler $card): string => (string) $card->attr('aria-label')), 3));
        static::assertSame('cache', $modal->filter('form[action="/admin/jmonitor/_action/stack/redis"] input[name="connection"]')->attr('value'));
        foreach (self::urlsOf($crawler->filter('.jm')) as $url) {
            static::assertStringStartsWith('/admin/jmonitor', $url);
        }
    }

    public function testReadingAComponentAgainWorksThroughEasyAdmin(): void
    {
        $client = $this->client(['jmonitor' => ['stack' => self::STACK]]);

        $crawler = $client->request('GET', '/admin/jmonitor/stack/php');
        static::assertCount(1, $crawler->filter('.jm #jm-modal form[action="/admin/jmonitor/_action/stack/php"] button'));

        $client->request('POST', '/admin/jmonitor/_action/stack/php', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/admin/jmonitor/stack/php');

        $client->request('POST', '/admin/jmonitor/_action/stack/php', ['action' => 'refresh'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $client->request('POST', '/admin/jmonitor/_action/stack', ['action' => 'refresh'], server: self::SAME_ORIGIN);
        static::assertResponseStatusCodeSame(404);

        $client->request('GET', '/admin/jmonitor/stack/php');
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
        static::assertSame('0 runs', $crawler->filter('.jm-notice__title strong')->text());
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

        $crawler = $client->request('GET', '/admin/jmonitor/requests?rest=1');

        static::assertResponseIsSuccessful();
        static::assertSame('recording_disabled', $crawler->filter('.jm #jm-modal[open] [data-jm-modal-content]')->attr('data-jm-state'));
        static::assertSame(['Recording is off', 'Recording is off'], $crawler->filter('.jm .jm-state__title')->each(static fn(Crawler $title): string => $title->text()), 'on the page and in its modal');
    }

    /** The title of the page in the header of EasyAdmin, without the version beside it. */
    private static function titleOf(Crawler $crawler): string
    {
        $version = $crawler->filter('h1 .jm')->text();

        return trim(str_replace($version, '', $crawler->filter('h1')->text()));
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
