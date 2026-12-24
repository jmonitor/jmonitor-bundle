<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Embed\GalleryScreen;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\Embed\GalleryTalliedSection;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

final class EmbeddedPageTest extends WebTestCase
{
    use PollsThePage;

    private const ADMIN = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test'];

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-embedded-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheScreensShowUnderTheRoutesOfTheHost(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'messenger' => true, 'scheduler' => true, 'security' => true]);
        $client->setServerParameters(self::ADMIN);

        foreach (['requests', 'queries', 'cache', 'http', 'exceptions', 'users', 'background'] as $id) {
            $crawler = $client->request('GET', '/back-office/monitoring/' . $id);

            static::assertResponseIsSuccessful($id);
            static::assertSame($id, $crawler->filter('.jm #jm-modal[open] [data-jm-modal-content]')->attr('data-jm-modal-content'), $id);
            static::assertStringStartsWith('/back-office/monitoring-fragment/' . $id . '?', (string) $crawler->filter('.jm [data-jm-modal-content]')->attr('data-jm-fragment-url'), $id);

            $urls = [
                ...$crawler->filter('.jm [href]')->each(static fn(Crawler $node): string => (string) $node->attr('href')),
                ...$crawler->filter('.jm [data-jm-fragment-url]')->each(static fn(Crawler $node): string => (string) $node->attr('data-jm-fragment-url')),
            ];
            static::assertNotEmpty($urls, $id);
            foreach ($urls as $url) {
                static::assertStringStartsWith('/back-office/', $url, $id);
                static::assertStringContainsString('menu=3', $url, $id);
                static::assertStringNotContainsString('/jmonitor/', $url, $id);
            }
        }
    }

    public function testThePageSitsInTheFrameOfTheHost(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/back-office/monitoring/requests');
        $response = $client->getResponse();

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('body[data-host="back-office"]'));
        $jmonitor = $crawler->filter('.jm');
        static::assertCount(1, $jmonitor);
        static::assertSame('div', $jmonitor->nodeName());
        static::assertSame('light', $jmonitor->attr('data-jm-theme'));
        static::assertCount(0, $jmonitor->filter('.jm-brand'));
        static::assertStringNotContainsString('<main', $jmonitor->html());
        static::assertCount(1, $crawler->filter('head link[rel="stylesheet"][href^="/bundles/jmonitor/jmonitor.css?v="]'));
        static::assertCount(1, $crawler->filter('head script[src^="/bundles/jmonitor/jmonitor.js?v="]'));
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        static::assertFalse($response->headers->has('X-Frame-Options'), 'the frames are those the host allows');
    }

    public function testAnEmbeddedScreenShowsTheSameDataAsTheStandaloneOne(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);
        $row = 'tr[data-jm-route="GET app_hello"][data-jm-requests="3"]';

        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world');
        }
        $embedded = self::requestUntil($client, '/back-office/monitoring/requests', $row);
        static::assertCount(1, $embedded->filter($row));

        $standalone = $client->request('GET', '/jmonitor/requests');
        static::assertCount(1, $standalone->filter($row));
    }

    public function testTheFragmentIsRelayedAsIs(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/back-office/monitoring-fragment/requests');
        $response = $client->getResponse();
        $html = (string) $response->getContent();

        static::assertResponseIsSuccessful();
        static::assertStringContainsString('jm-modal__frame', $html);
        static::assertStringNotContainsString('<html', $html);
        static::assertStringNotContainsString('data-host', $html);
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        static::assertFalse($response->headers->has('X-Frame-Options'), 'the frames are those the host allows');
    }

    public function testSortAndPeriodLinksKeepTheParametersOfTheHost(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        $crawler = self::requestUntil($client, '/back-office/monitoring/requests?menu=3&period=6h&sort=avg&dir=asc', 'tr[data-jm-route="GET app_hello"]');

        static::assertSame('/back-office/monitoring/requests?menu=3&period=6h&sort=avg&dir=desc', $crawler->filter('th.is-sorted a.jm-sort')->attr('href'));
    }

    public function testEmbeddedRequestsAreNotRecorded(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        foreach (['requests', 'queries', 'background', 'cache', 'http', 'probe'] as $id) {
            $client->request('GET', '/back-office/monitoring/' . $id);
            static::assertResponseIsSuccessful();
            $client->request('GET', '/back-office/monitoring-fragment/' . $id);
            static::assertResponseIsSuccessful();
        }
        $client->request('POST', '/back-office/monitoring-action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        static::assertResponseStatusCodeSame(303);

        $crawler = $this->assertNoBackOfficeRequestIsRecorded($client);
        static::assertSame(['GET app_hello'], $crawler->filter('tr[data-jm-route]')->each(static fn(Crawler $row): string => (string) $row->attr('data-jm-route')));
    }

    public function testARequestRefusedByTheHostIsNotRecorded(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'security' => true]);

        $client->request('GET', '/back-office/monitoring/');
        static::assertResponseStatusCodeSame(401);

        $client->setServerParameters(self::ADMIN);
        $this->assertNoBackOfficeRequestIsRecorded($client);
    }

    public function testARequestRefusedByTheFirewallIsNotRecorded(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'security' => true]);

        $client->request('GET', '/back-office/locked/');
        static::assertResponseStatusCodeSame(401);

        $client->setServerParameters(self::ADMIN);
        $this->assertNoBackOfficeRequestIsRecorded($client);
    }

    public function testAHostThatOnlyCallsTheServiceIsCoveredOnceItsControllerRuns(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'security' => true]);

        $client->request('GET', '/back-office/unmarked/', server: self::ADMIN);
        static::assertResponseStatusCodeSame(200);
        $client->request('GET', '/back-office/unmarked/');
        static::assertResponseStatusCodeSame(401);

        $client->setServerParameters(self::ADMIN);
        $crawler = $this->assertNoBackOfficeRequestIsRecorded($client);
        static::assertCount(0, $crawler->filter('tr[data-jm-route$=" back_office_unmarked"]'));
    }

    public function testTheActionOfTheProbeScreenRunsThroughTheHost(): void
    {
        $client = static::createClient();

        $client->request('POST', '/back-office/monitoring-action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/back-office/monitoring/probe?menu=3');

        $crawler = $client->request('GET', '/back-office/monitoring/probe');
        static::assertCount(1, $crawler->filter('tr[data-jm-probe-runs="1"]'));
    }

    public function testADefaultScreenWithAnActionPostsItToItsOwnAddress(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'probeFirst' => true]);

        $crawler = $client->request('GET', '/jmonitor/');

        static::assertResponseIsSuccessful();
        static::assertSame('JMonitor — Probe', $crawler->filter('title')->text());
        static::assertSame('/jmonitor/_action/probe', $crawler->filter('.jm-toolbar form')->attr('action'));

        $client->request('POST', '/jmonitor/_action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        static::assertResponseRedirects('/jmonitor/probe', 303);
        static::assertCount(1, $client->request('GET', '/jmonitor/')->filter('tr[data-jm-probe-runs="1"]'));

        $hosted = $client->request('GET', '/back-office/monitoring/');

        static::assertSame('/back-office/monitoring-action/probe?menu=3', $hosted->filter('.jm-toolbar form')->attr('action'));
    }

    public function testAHostKeepsTheConnectionInItsOwnUrls(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/back-office/monitoring/probe?connection=a%2Fb%20%C3%A9');

        static::assertResponseIsSuccessful();
        static::assertSame('/back-office/monitoring-fragment/probe?menu=3&connection=a/b%20%C3%A9', $crawler->filter('.jm [data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('a/b é', $crawler->filter('.jm form input[type="hidden"][name="connection"]')->attr('value'));

        $client->request('GET', '/back-office/monitoring-fragment/probe?connection=a%2Fb%20%C3%A9');
        static::assertResponseIsSuccessful();

        $client->request('POST', '/back-office/monitoring-action/probe', ['action' => 'ping', 'connection' => 'a/b é'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        static::assertResponseStatusCodeSame(303);
        static::assertResponseRedirects('/back-office/monitoring/probe?menu=3&connection=a/b%20%C3%A9');
    }

    public function testTheActionIsRefusedFromAnotherSite(): void
    {
        $client = static::createClient();

        $client->request('POST', '/back-office/monitoring-action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);

        $crawler = $client->request('GET', '/back-office/monitoring/probe');
        static::assertSame('0 runs', $crawler->filter('.jm-notice__title strong')->text());
        static::assertCount(0, $crawler->filter('tr[data-jm-probe-runs]'));
    }

    public function testWithCsrfTheFormCarriesATokenThatTheActionRequires(): void
    {
        $client = static::createClient(['csrf' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/probe');
        static::assertResponseIsSuccessful();
        $form = $crawler->filter('.jm form[action="/back-office/monitoring-action/probe?menu=3"]');
        static::assertCount(1, $form->filter('input[name="action"][value="ping"]'));
        $token = $form->filter('input[name="token"]');
        static::assertCount(1, $token);
        static::assertNotSame('', (string) $token->attr('value'));

        $client->request('POST', '/back-office/monitoring-action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        static::assertResponseStatusCodeSame(403);

        $client->request('POST', '/back-office/monitoring-action/probe', ['action' => 'ping', 'token' => (string) $token->attr('value')], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        static::assertResponseStatusCodeSame(303);

        $crawler = $client->request('GET', '/back-office/monitoring/probe');
        static::assertCount(1, $crawler->filter('tr[data-jm-probe-runs="1"]'));
    }

    public function testOnARouteDeclaredStatelessTheActionNeedsNoTokenButTheSameOrigin(): void
    {
        $client = static::createClient(['csrf' => true]);

        $crawler = $client->request('GET', '/back-office/stateless/probe');
        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('.jm form input[name="action"][value="ping"]'));
        static::assertCount(0, $crawler->filter('.jm form input[name="token"]'));

        $client->request('POST', '/back-office/stateless-action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        static::assertResponseStatusCodeSame(403);
        $crawler = $client->request('GET', '/back-office/stateless/probe');
        static::assertSame('0 runs', $crawler->filter('.jm-notice__title strong')->text());

        $client->request('POST', '/back-office/stateless-action/probe', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        static::assertResponseStatusCodeSame(303);
        $crawler = $client->request('GET', '/back-office/stateless/probe');
        static::assertCount(1, $crawler->filter('tr[data-jm-probe-runs="1"]'));
    }

    public function testAScreenShowsBlocksInDifferentStates(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/back-office/monitoring/probe');

        static::assertResponseIsSuccessful();
        $screen = $crawler->filter('.jm-screen');
        static::assertSame('mixed', $screen->attr('data-jm-state'));
        static::assertSame(['jm-notice jm-notice--info', 'jm-state jm-state--info'], $screen->filter('.jm-screen > .jm-heading ~ :not(template)')->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame('0 runs', $screen->filter('.jm-notice__title strong')->text());
        static::assertSame('Nothing probed yet', $screen->filter('.jm-state .jm-state__title')->text());
    }

    public function testAnotherBackOfficeKeepsTheActionsInTheHeaderOfThePageAndOneTitlePerPage(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'messenger' => true, 'scheduler' => true, 'security' => true]);
        $client->setServerParameters(self::ADMIN);

        foreach (['requests' => 'Requests', 'background' => 'Background', 'stack/php' => 'PHP', 'stack' => null] as $id => $modal) {
            $crawler = $client->request('GET', '/back-office/monitoring/' . $id);

            static::assertResponseIsSuccessful($id);
            static::assertCount(1, $crawler->filter('.jm .jm-header > .jm-header__inner > .jm-toolbar'), $id);
            static::assertCount(1, $crawler->filter('.jm .jm-header > .jm-header__inner > .jm-toolbar [data-jm-live-toggle]'), $id);
            static::assertCount(1, $crawler->filter('h1'), $id);
            static::assertSame('Overview', $crawler->filter('.jm-screen h1.jm-visually-hidden')->text(), $id);

            if ($modal === null) {
                static::assertCount(0, $crawler->filter('#jm-modal[open]'), 'the address of the stack is the page alone');
            } else {
                static::assertSame($modal, $crawler->filter('.jm dialog#jm-modal[open] h2#jm-modal-title')->text(), $id);
            }
        }

        $component = $client->request('GET', '/back-office/monitoring/stack/php');

        static::assertSame('Read again now', $component->filter('#jm-modal[open] .jm-modal__head form.jm-modal__action button')->text(), 'the action of a component is in its modal, whatever the host');
        static::assertCount(0, $component->filter('.jm-toolbar form'));
    }

    public function testTheGalleryRendersEveryBlock(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $screen = $crawler->filter('.jm-screen');
        static::assertCount(0, $crawler->filter('#jm-modal'));
        foreach (['[data-jm-node]', '[data-jm-notice]', '[data-jm-check][data-jm-severity]', '[data-jm-component][data-jm-verdict]', '[data-jm-component][data-jm-reading]', '.jm-chead', '.jm-cchecks', '.jm-fboxes'] as $selector) {
            static::assertGreaterThan(0, $screen->filter($selector)->count(), $selector);
        }
        foreach (['bad', 'warn', 'ok', 'unknown', 'info'] as $tone) {
            static::assertGreaterThan(0, $screen->filter('.jm-mark--' . $tone)->count(), $tone);
        }
    }

    public function testTheGalleryShowsATableOfRoutes(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame('Gallery', $crawler->filter('.jm-screen > .jm-heading > h1')->text());
        $table = $crawler->filter('#jm-gallery-routes-wrap');
        static::assertCount(4, $table->filter('.jm-bar svg[aria-hidden="true"]'));
        static::assertSame([3, 1, 2, 0], $table->filter('.jm-split')->each(static fn(Crawler $split): int => $split->filter('rect')->count()));
        static::assertCount(3, $table->filter('.jm-tag'));
    }

    public function testTheGalleryShowsATableWithoutItsLineOfTitle(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        static::assertCount(1, $crawler->filter('h1'));
        $table = $crawler->filter('#jm-gallery-slim-wrap');
        static::assertSame('Routes without their line of title', $table->attr('aria-label'));
        $panel = $table->closest('.jm-panel');
        static::assertNotNull($panel);
        static::assertSame('div', $panel->nodeName());
        static::assertCount(0, $panel->filter('.jm-panel__header'));
        static::assertSame('3 more routes not shown', $panel->filter('.jm-panel__footer')->text());
        static::assertSame('95 % of the requests are faster.', $table->filter('thead th')->eq(2)->attr('title'));
        static::assertSame('Where the average goes PHP SQL HTTP', $table->filter('thead th')->eq(3)->text());
        static::assertSame(['a', 'span', 'span'], $table->filter('.jm-tag')->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertStringStartsWith('/back-office/monitoring/gallery?', (string) $table->filter('a.jm-tag')->attr('href'));
        static::assertSame('Requests that matched no route.', $table->filter('code.jm-route--unmatched')->attr('title'));
    }

    public function testTheGalleryShowsLinksToATableAndATableWithoutItsCount(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $table = $crawler->filter('#jm-gallery-repeated-wrap');
        static::assertSame('jm-gallery-repeated-title', $table->attr('aria-labelledby'));
        $panel = $table->closest('.jm-panel');
        static::assertNotNull($panel);
        static::assertSame(['section', 'jm-gallery-repeated-title'], [$panel->nodeName(), $panel->attr('aria-labelledby')]);
        static::assertSame('Repeated queries without their count', $panel->filter('.jm-panel__header > h2')->text());
        static::assertCount(0, $panel->filter('.jm-panel__meta'));
        static::assertSame('2 more queries not shown', $panel->filter('.jm-panel__footer')->text());
        static::assertSame(['a', 'span', 'a'], $table->filter('.jm-tag')->each(static fn(Crawler $tag): string => $tag->nodeName()));
        static::assertSame(
            ['/back-office/monitoring/gallery?menu=3#jm-gallery-routes-wrap', '/back-office/monitoring/gallery-composed?menu=3#jm-failing-wrap'],
            $table->filter('a.jm-tag')->each(static fn(Crawler $a): string => (string) $a->attr('href')),
        );
    }

    public function testTheGalleryShowsNestedRows(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $table = $crawler->filter('#jm-gallery-nested-wrap');
        static::assertSame(['', 'jm-row--nested', 'jm-row--nested', ''], $table->filter('tbody tr')->each(static fn(Crawler $row): string => (string) $row->attr('class')));
    }

    public function testTheGalleryShowsAComposedScreen(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery-composed');

        static::assertResponseIsSuccessful();
        static::assertSame('Gallery composed', $crawler->filter('#jm-modal[open] h2#jm-modal-title')->text());
        static::assertSame(['jm-failing', 'jm-steady', 'jm-unbriefed'], $crawler->filter('#jm-modal .jm-modal__main > section.jm-part')->each(static fn(Crawler $section): string => (string) $section->attr('id')));
        static::assertSame(['', '', 'jm-row--nested'], $crawler->filter('#jm-steady tbody tr')->each(static fn(Crawler $row): string => (string) $row->attr('class')));
    }

    public function testTheGalleryShowsATiledSectionWithItsTableAndOneWithoutData(): void
    {
        $client = static::createClient(['gallery' => true, 'jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery-tiled');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame('Gallery tiled', $modal->filter('h2#jm-modal-title')->text());
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame(['section#jm-uploads.jm-part jm-card'], $modal->filter('.jm-modal__main > section')->each(static fn(Crawler $section): string => 'section#' . $section->attr('id') . '.' . $section->attr('class')), 'a part without data only has its totals');
        static::assertSame(['Checks', 'Uploads', 'Webhooks'], $modal->filter('.jm-modal__aside > section h3')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['div', 'div'], $modal->filter('#jm-uploads')->children()->each(static fn(Crawler $child): string => $child->nodeName()));
        $check = $modal->filter('[data-jm-check="uploads.too_large"] a');
        static::assertSame(['3 files too large', 'jm-modal-check-uploads.too_large'], [$check->text(), $check->attr('id')]);
        static::assertSame('/back-office/monitoring/gallery-tiled?menu=3&period=1h&sort=uploads.problems&dir=desc#jm-uploads', $check->attr('href'));
        static::assertSame('/back-office/monitoring-fragment/gallery-tiled?menu=3&period=1h&sort=uploads.problems&dir=desc', $check->attr('data-jm-modal'));
        $uploads = $modal->filter('section[aria-labelledby="jm-modal-totals-uploads"] [data-jm-figure]');
        static::assertSame(['jm-dlist__figure', 'jm-dlist__figure jm-dlist__figure--zero', 'jm-dlist__figure'], $uploads->each(static fn(Crawler $figure): string => (string) $figure->attr('class')));
        static::assertSame(['3 Warning', 'jm-dlist__value jm-mtotals__value--warn'], [$uploads->eq(2)->filter('dd')->text(), $uploads->eq(2)->filter('dd')->attr('class')]);
        static::assertSame(['0', '0', '0'], $modal->filter('section[aria-labelledby="jm-modal-totals-webhooks"] [data-jm-figure]')->each(static fn(Crawler $figure): string => (string) $figure->attr('data-jm-value')));
        static::assertCount(0, $modal->filter('#jm-webhooks, .jm-tile'));
        static::assertStringNotContainsString('does not show', (string) $client->getResponse()->getContent());

        $sorted = $client->request('GET', '/back-office/monitoring/gallery-tiled?period=1h&sort=uploads.problems&dir=desc');

        static::assertSame('descending', $sorted->filter('#jm-uploads-wrap th[aria-sort]')->attr('aria-sort'));
        static::assertSame('Problems', trim($sorted->filter('#jm-uploads-wrap th[aria-sort] a.jm-sort > span')->first()->text()));
    }

    public function testTheGalleryShowsTheHeadTheChecksAndTheBoxBeingReadOfAComponent(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $heads = $crawler->filter('.jm-screen > div.jm-chead');
        static::assertSame(
            [['mysql.default', 'ok', '1800000000', false], ['redis.cache', 'unknown', null, true], ['postgresql.reporting_read_replica_with_a_name_of_sixty_four_characters_long', 'warn', '1800000000', false]],
            $heads->each(static fn(Crawler $head): array => [$head->attr('data-jm-component'), $head->attr('data-jm-verdict'), $head->attr('data-jm-read-at'), $head->attr('data-jm-reading') !== null]),
        );
        static::assertSame('MySQL · default MySQL 8.4.3 db.internal:3306 read 2 min ago', $heads->eq(0)->text());
        static::assertSame('Redis · redis:6379 Reading…', $heads->eq(1)->text());
        static::assertSame([64, 60], [\strlen($heads->eq(2)->filter('h2.jm-chead__name')->text()), \strlen($heads->eq(2)->filter('.jm-chead__version')->text())]);

        $cards = $crawler->filter('.jm-screen > section.jm-cchecks[aria-label="Checks"] ul > li.jm-ccheck');
        static::assertSame(
            [['mysql.failed', 'bad', 'Critical'], ['php.opcache_memory', 'warn', 'Warning'], ['php.opcache_hit_rate', 'warn', 'Warning'], ['redis.hit_rate', 'info', 'Info']],
            $cards->each(static fn(Crawler $card): array => [$card->attr('data-jm-check'), $card->attr('data-jm-severity'), trim($card->filter('.jm-ccheck__title > .jm-visually-hidden')->text())]),
        );
        static::assertSame(300, \strlen($cards->eq(0)->filter('.jm-ccheck__cause')->text()));
        static::assertSame('read 2 min ago', $cards->eq(0)->filter('.jm-ccheck__age')->text());
        static::assertCount(0, $cards->eq(1)->filter('.jm-ccheck__cause, .jm-ccheck__age'));
        static::assertStringContainsString('(opcache.memory_consumption, opcache.max_accelerated_files)', $cards->eq(2)->filter('.jm-ccheck__text')->text());
        $aged = $crawler->filter('#jm-gallery-aged-wrap > .jm-panel__header');
        static::assertSame(['h2.jm-card__title jm-panel__title', 'span.jm-tag jm-panel__age jm-tag--warn', 'span.jm-visually-hidden'], $aged->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')));
        static::assertSame(['read 12 min ago', 'Could not be read again: Access denied. (next try in 30 s)'], [$aged->filter('.jm-panel__age')->text(), $aged->filter('.jm-panel__age')->attr('title')]);
        static::assertCount(1, $crawler->filter('.jm-panel__age'));

        $row = $crawler->filter('.jm-screen > div.jm-fboxes');
        static::assertSame('', $row->attr('data-jm-reading'));
        static::assertSame([['More figures', 'Reading…']], $row->filter('section.jm-fbox')->each(static fn(Crawler $box): array => [$box->attr('aria-label'), $box->text()]));
        static::assertCount(1, $crawler->filter('h1'));
    }

    public function testTheGalleryShowsEachTallyAsACardAfterTheTotals(): void
    {
        $client = static::createClient(['gallery' => true, 'jmonitor' => $this->recording()]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery-tallied');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame('Gallery tallied', $modal->filter('h2#jm-modal-title')->text());
        static::assertCount(1, $crawler->filter('h1'));
        static::assertSame(['section#jm-transfers.jm-part jm-card'], $modal->filter('.jm-modal__main > section')->each(static fn(Crawler $section): string => 'section#' . $section->attr('id') . '.' . $section->attr('class')));
        static::assertSame(['jm-panel'], $modal->filter('#jm-transfers > .jm-part__body')->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')));
        static::assertSame(
            ['jm-card jm-mtotals', 'jm-card jm-mtotals', 'jm-card jm-mtally', 'jm-card jm-mtally', 'jm-card jm-mtally jm-mtally--warn'],
            $modal->filter('.jm-modal__aside > section')->each(static fn(Crawler $card): string => (string) $card->attr('class')),
        );
        static::assertCount(GalleryTalliedSection::MANY, $modal->filter('.jm-mtally')->eq(1)->filter('[data-jm-figure]'));
        static::assertStringNotContainsString('does not show', (string) $client->getResponse()->getContent());
        static::assertCount(0, $modal->filter('.jm-state, .jm-tile, [data-jm-reading]'));
    }

    public function testTheGalleryShowsTheCardOfTheServerAndThePillsOfTheStack(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $stack = $crawler->filter('.jm-screen > .jm-stack');
        static::assertSame(['jm-card jm-srv', 'jm-card jm-pills'], $stack->children()->each(static fn(Crawler $card): string => (string) $card->attr('class')));
        static::assertSame([['CPU', '7 %'], ['Memory', '91.4 %'], ['Disk', '11.6 %']], $stack->filter('.jm-srv [data-jm-figure]')->each(static fn(Crawler $gauge): array => [$gauge->attr('data-jm-figure'), $gauge->attr('data-jm-value')]));
        static::assertSame(['ok', 'warn', 'info'], $stack->filter('.jm-srv svg.jm-ring')->each(static fn(Crawler $ring): string => substr((string) $ring->attr('class'), \strlen('jm-ring jm-ring--'))));
        $pills = $stack->filter('.jm-pills .jm-pill[data-jm-component]');
        static::assertSame(['ok', 'bad', 'warn', 'unknown', 'unknown', 'ok'], $pills->each(static fn(Crawler $pill): string => (string) $pill->attr('data-jm-verdict')));
        static::assertSame(['a', 'a', 'a', 'a', 'a', 'span'], $pills->each(static fn(Crawler $pill): string => $pill->nodeName()));
        static::assertSame(['/back-office/monitoring/gallery?menu=3&connection=default', '/back-office/monitoring-fragment/gallery?menu=3&connection=default'], [$pills->eq(2)->attr('href'), $pills->eq(2)->attr('data-jm-modal')]);
        static::assertSame('Reading…', $pills->eq(3)->filter('.jm-pill__version')->text());
        static::assertSame(['warn', '2 more connections'], [$stack->filter('.jm-pills .jm-notice')->attr('data-jm-notice'), $stack->filter('.jm-pills .jm-card__more')->text()]);
        static::assertSame(['Nginx', 'Apache'], $stack->filter('.jm-pills .jm-pill--off .jm-pill__name')->each(static fn(Crawler $name): string => $name->text()));
    }

    public function testTheGalleryShowsTheCardsOfTheScreensWithTheirFiguresAndTheirTables(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $cards = $crawler->filter('.jm-screen > .jm-digests > section.jm-card.jm-digest');
        static::assertSame(['Requests', 'Queries', 'Exceptions', 'Users', 'Cache'], $cards->each(static fn(Crawler $card): string => $card->filter('h2')->text()));
        static::assertSame(['bad', 'warn', 'ok', 'bad', 'warn'], $cards->each(static fn(Crawler $card): string => (string) $card->attr('data-jm-verdict')));
        static::assertSame(['a', 'a', '', '', 'a'], $cards->each(static fn(Crawler $card): string => implode(',', $card->filter('.jm-digest__head > a')->each(static fn(Crawler $open): string => $open->nodeName()))), 'the card of a screen that is not available opens nothing');
        static::assertSame(['/back-office/monitoring/gallery?menu=3', 'Requests details'], [$cards->eq(0)->filter('a.jm-digest__open')->attr('href'), $cards->eq(0)->filter('a.jm-digest__open')->attr('aria-label')]);
        static::assertSame([3, 2, 0, 2, 0], $cards->each(static fn(Crawler $card): int => $card->filter('.jm-digest__table tbody tr')->count()), 'only the card of the users keeps its table, for the reader who chooses it');
        static::assertSame([null, null, null, 'avatars', 'gauges'], $cards->each(static fn(Crawler $card): ?string => $card->attr('data-jm-face')));
        static::assertSame([1, 1, 1, 0, 0], $cards->each(static fn(Crawler $card): int => $card->filter('.jm-digest__group')->count()));
        static::assertSame(['Top 5 routes by problems', 'Top 5 by problems', '', 'Top 5 users by problems', 'Top pools by reads'], $cards->each(static fn(Crawler $card): string => implode(',', $card->filter('.jm-digest__top')->each(static fn(Crawler $top): string => $top->text()))));
        static::assertSame(['', '', '', '2 users', '3 pools'], $cards->each(static fn(Crawler $card): string => implode(',', $card->filter('.jm-digest__far')->each(static fn(Crawler $far): string => $far->text()))));
        static::assertSame('No exception', $cards->eq(2)->filter('.jm-digest__none')->text());
        static::assertSame([['Requests', '2,244'], ['Queries', '1,612'], ['Exceptions', '0']], $crawler->filter('.jm-digest--curve [data-jm-figure]')->each(static fn(Crawler $figure): array => [$figure->attr('data-jm-figure'), $figure->attr('data-jm-value')]));
        static::assertSame(['cache.app', 'cache.doctrine.orm.default.result', 'Other pools'], $cards->eq(4)->filter('.jm-face__pool')->each(static fn(Crawler $pool): string => $pool->text()));
        static::assertSame([1, 1, 1, 0, 0], $cards->each(static fn(Crawler $card): int => $card->filter('svg.jm-sparkline')->count()));
        static::assertCount(0, $cards->filter('.jm-digest__table a'));

        $background = $crawler->filter('.jm-screen > .jm-digests > .jm-digest--background');
        static::assertSame(['group', 'Background', 'bad', '3'], [$background->attr('role'), $background->attr('aria-label'), $background->attr('data-jm-verdict'), $background->attr('data-jm-parts')]);
        static::assertSame(
            [['Scheduled tasks', 'next', 1, 1], ['Messages', 'lines', 0, 1], ['Commands', 'lines', 0, 0]],
            $background->filter('section.jm-card.jm-digest__part')->each(static fn(Crawler $part): array => [$part->filter('h2')->text(), $part->attr('data-jm-face'), $part->filter('.jm-face__lead')->count(), $part->filter('.jm-face__items > li')->count()]),
        );
        static::assertSame('Nothing recorded', $background->filter('.jm-digest__none')->text());
        static::assertSame(['jm-digest-background-open', 'jm-digest-background-messages-open', 'jm-digest-background-commands-open'], $background->filter('a.jm-digest__open')->each(static fn(Crawler $open): string => (string) $open->attr('id')));
    }

    public function testTheGalleryShowsTheSelectorOfAConnection(): void
    {
        $client = static::createClient(['gallery' => true]);

        $crawler = $client->request('GET', '/back-office/monitoring/gallery');

        static::assertResponseIsSuccessful();
        $selector = $crawler->filter('.jm-screen > [data-jm-instances]');
        static::assertCount(1, $selector);
        static::assertSame(['Servers', 'Databases'], $selector->filter('nav')->each(static fn(Crawler $row): string => (string) $row->attr('aria-label')));
        static::assertCount(2, $selector->filter('a[aria-current="true"]'));
        static::assertSame('Unavailable', $selector->filter('a .jm-mark--warn')->text());
        static::assertSame('/back-office/monitoring/gallery?menu=3&connection=analytics', $selector->filter('a')->eq(1)->attr('href'));
    }

    public function testTheGalleryMovesOnEveryRequest(): void
    {
        $client = static::createClient(['gallery' => true]);

        $seen = [];
        for ($i = 0; $i < 2; ++$i) {
            $crawler = $client->request('GET', '/back-office/monitoring/gallery');
            static::assertResponseIsSuccessful();
            $seen[] = explode('.', (string) $crawler->filter('.jm-stack [data-jm-node]')->attr('data-jm-node'))[0];
        }

        sort($seen);
        static::assertSame(['web-1', 'web-2'], $seen);
    }

    public function testTheGalleryCountsARequestOnceWhateverItIsAskedFor(): void
    {
        $counter = $this->bufferDir . '/gallery-requests';
        $gallery = new GalleryScreen($counter);

        $gallery->blocks(new ScreenRequest(1800000000));
        $gallery->blocks(new ScreenRequest(1800000000));
        static::assertSame('1', file_get_contents($counter));

        $gallery->reset();
        $gallery->blocks(new ScreenRequest(1800000000));
        static::assertSame('2', file_get_contents($counter));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function storageSettings(): iterable
    {
        yield 'storage and recording on' => [['jmonitor' => ['recording' => ['enabled' => true]]], null];
        yield 'recording off' => [['jmonitor' => ['recording' => ['enabled' => false]]], 'Recording is off'];
        yield 'no Doctrine' => [['doctrine' => false, 'jmonitor' => ['recording' => ['enabled' => true]]], 'No storage configured'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('storageSettings')]
    public function testTheEmptyPathOpensTheOverviewAtAHostWhateverTheStorage(array $options, ?string $state): void
    {
        $options['jmonitor']['recording']['buffer_dir'] = $this->bufferDir;
        $client = static::createClient($options);

        $crawler = $client->request('GET', '/back-office/monitoring/?rest=1');

        static::assertResponseIsSuccessful();
        static::assertSame('Overview', $crawler->filter('h1')->text());
        static::assertCount(0, $crawler->filter('.jm-nav'));
        static::assertSame($state === null ? [] : [$state], $crawler->filter('.jm-state__title')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['Preferences', 'Configuration file'], $crawler->filter('.jm-toolbar #jm-drawer h3')->each(static fn(Crawler $h3): string => $h3->text()));
        static::assertSame($state === null ? 1 : 0, $crawler->filter('.jm-screen--wide > .jm-digests')->count());
        static::assertCount(0, $crawler->filter('[data-jm-setting="Permission"]'), 'another back office checks its own permission');
        $href = (string) $crawler->filter('.jm-segmented__item')->first()->attr('href');
        static::assertStringStartsWith('/back-office/monitoring', $href);
        static::assertStringNotContainsString('overview', $href);

        $again = $client->request('GET', $href);

        static::assertResponseIsSuccessful();
        static::assertSame('Overview', $again->filter('h1')->text());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, int, ?string, array<string, int>}>
     */
    public static function missingParts(): iterable
    {
        yield 'standalone page off' => [['jmonitor' => ['dashboard' => ['enabled' => false]]], '/back-office/monitoring/', 200, null, ['/jmonitor/' => 404]];
        yield 'recording and standalone page off' => [['jmonitor' => ['recording' => ['enabled' => false], 'dashboard' => ['enabled' => false]]], '/back-office/monitoring/requests', 200, 'recording_disabled', ['/jmonitor/' => 404]];
        yield 'no Doctrine' => [['doctrine' => false], '/back-office/monitoring/requests', 200, 'no_connection', []];
        yield 'no TwigBundle' => [['twig' => false], '/back-office/monitoring/', 404, null, ['/hello/world' => 200]];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, int>   $others
     */
    #[DataProvider('missingParts')]
    public function testTheHostWorksWhateverIsMissing(array $options, string $uri, int $status, ?string $state, array $others): void
    {
        $options['jmonitor']['recording']['buffer_dir'] = $this->bufferDir;
        $client = static::createClient($options);

        $crawler = $client->request('GET', $uri);
        static::assertResponseStatusCodeSame($status);
        if ($state !== null) {
            static::assertSame($state, $crawler->filter('#jm-modal[open] [data-jm-modal-content]')->attr('data-jm-state'));
        }

        foreach ($others as $other => $otherStatus) {
            $client->request('GET', $other);
            static::assertResponseStatusCodeSame($otherStatus, $other);
        }
    }

    public function testAPathOfSeveralSegmentsReachesTheServiceAndIsNotFound(): void
    {
        $client = static::createClient();

        $client->request('GET', '/back-office/monitoring/probe/detail');

        static::assertResponseStatusCodeSame(404);
        $match = static::getContainer()->get('router')->match('/back-office/monitoring/probe/detail');
        static::assertSame('back_office_monitoring', $match['_route']);
        static::assertSame('probe/detail', $match['path']);
    }

    private function assertNoBackOfficeRequestIsRecorded(KernelBrowser $client): Crawler
    {
        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/back-office/monitoring/requests', 'tr[data-jm-route="GET app_hello"]');

        static::assertCount(1, $crawler->filter('tr[data-jm-route="GET app_hello"]'));
        static::assertCount(0, $crawler->filter('tr[data-jm-route*="back_office_"]'));

        return $crawler;
    }

    /**
     * @param array{environment?: string, debug?: bool, jmonitor?: array<string, mixed>, doctrine?: bool, security?: bool, twig?: bool, messenger?: bool, scheduler?: bool, csrf?: bool, gallery?: bool, probeFirst?: bool} $options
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
            withEmbedHost: true,
            withCsrf: $options['csrf'] ?? false,
            withGallery: $options['gallery'] ?? false,
            probeFirst: $options['probeFirst'] ?? false,
        );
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
}
