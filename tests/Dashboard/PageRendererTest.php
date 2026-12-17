<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Buffer\FileBuffer;
use Jmonitor\JmonitorBundle\Dashboard\ActionGuard;
use Jmonitor\JmonitorBundle\Dashboard\Assets;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\PageRenderer;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewSettings;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\ScreenBuilder;
use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRegistry;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Confirmation;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Jmonitor\JmonitorBundle\Flush\FlushLock;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PhpDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\SymfonyDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\StackScreen;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\StorageInterface;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PageRendererTest extends TestCase
{
    private const SERVER_ERRORS = Metric::REQUEST_STATUS_PREFIX . '5xx';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            (new Filesystem())->remove($this->dir);
        }
    }

    public function testThePageCarriesTitleAssetsAndHeaders(): void
    {
        $content = $this->renderer()->page(Request::create('/'), 'stub', new FakeHostUrls());

        static::assertSame('JMonitor — Stub', $content->title);
        static::assertCount(1, $content->stylesheets);
        static::assertMatchesRegularExpression('#^/bundles/jmonitor/jmonitor\.css\?v=[0-9a-f]{8}$#', $content->stylesheets[0]);
        static::assertCount(1, $content->scripts);
        static::assertMatchesRegularExpression('#^/bundles/jmonitor/jmonitor\.js\?v=[0-9a-f]{8}$#', $content->scripts[0]);
        static::assertSame(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'], $content->headers);
    }

    public function testEveryLinkComesFromTheHost(): void
    {
        $request = Request::create('/', parameters: ['period' => '6h', 'sort' => 'name', 'dir' => 'asc']);

        $html = $this->renderer()->page($request, 'stub', new FakeHostUrls())->html;
        $crawler = new Crawler($html);

        static::assertSame('/host/page/stub?menu=3&period=6h&sort=name&dir=desc', $crawler->filter('th.is-sorted a.jm-sort')->attr('href'));
        static::assertSame('/host/page/stub?menu=3&period=24h&sort=name&dir=asc', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertStringContainsString('data-jm-fragment-url="/host/fragment/stub?menu=3"', $html);
        static::assertStringNotContainsString('/jmonitor', $html);
    }

    public function testAHostileHostUrlIsEscaped(): void
    {
        $renderer = $this->renderer();
        $urls = new FakeHostUrls('"><script>');

        foreach ([
            $renderer->page(Request::create('/'), 'stub', $urls)->html,
            (string) $renderer->fragment(Request::create('/'), 'stub', $urls)->getContent(),
        ] as $html) {
            static::assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
            static::assertStringNotContainsString('"><script>', $html);
        }
    }

    public function testTheStandaloneFrameAddsTheBrandAndTheLandmarks(): void
    {
        $standalone = $this->renderer()->page(Request::create('/'), 'stub', new FakeHostUrls(), true)->html;
        $embedded = $this->renderer()->page(Request::create('/'), 'stub', new FakeHostUrls())->html;

        foreach (['<header', '<main id="jm-main"', 'jm-brand'] as $part) {
            static::assertStringContainsString($part, $standalone);
            static::assertStringNotContainsString($part, $embedded);
        }
        static::assertStringContainsString('<div class="jm-toolbar"', $standalone);
        static::assertStringContainsString('<div class="jm-toolbar"', $embedded);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownPaths(): iterable
    {
        yield 'unknown screen' => ['nope'];
        yield 'upper case' => ['Stub'];
        yield 'two segments' => ['stub/x'];
        yield 'parent segment' => ['../stub'];
        yield 'trailing slash' => ['stub/'];
        yield 'unavailable screen' => ['hidden'];
    }

    #[DataProvider('unknownPaths')]
    public function testAnUnknownPathIsNotFound(string $path): void
    {
        $renderer = $this->renderer([new StubScreen(), new StubScreen('hidden', false)]);

        foreach ([
            static fn() => $renderer->page(Request::create('/'), $path, new FakeHostUrls()),
            static fn() => $renderer->fragment(Request::create('/'), $path, new FakeHostUrls()),
        ] as $call) {
            try {
                $call();
                static::fail(sprintf('"%s" was found.', $path));
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheEmptyPathIsTheDefaultScreen(): void
    {
        $content = $this->renderer([new StubScreen(), new StubScreen('other')])->page(Request::create('/'), '', new FakeHostUrls());

        static::assertSame('JMonitor — Stub', $content->title);
        static::assertSame('Stub', (new Crawler($content->html))->filter('#jm-main h1')->text());
    }

    public function testTheEmptyPathIsTheDefaultScreenWhateverTheStorage(): void
    {
        foreach ([
            'no connection' => $this->renderer([new StubScreen(), new StubBlockScreen()], reader: null),
            'recording off' => $this->renderer([new StubScreen(), new StubBlockScreen()], recording: false),
        ] as $case => $renderer) {
            static::assertSame('JMonitor — Stub', $renderer->page(Request::create('/'), '', new FakeHostUrls())->title, $case);
        }
    }

    public function testTheEmptyPathOpensTheOverviewAndKeepsItsLinksOnIt(): void
    {
        $renderer = $this->renderer([self::overview(sources: [new RequestsScreen(new ApplicationChecks([]), 1000)]), self::tableScreen('requests'), new StubBlockScreen('stack')]);
        $request = Request::create('/', parameters: ['period' => '6h']);
        $hrefs = static fn(Crawler $links): array => $links->each(static fn(Crawler $link): string => (string) $link->attr('href'));

        $content = $renderer->page($request, '', new FakeHostUrls(), true);
        $crawler = new Crawler($content->html);

        static::assertSame('JMonitor — Overview', $content->title);
        static::assertSame('/host/page/?menu=3&period=24h', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        static::assertSame('/host/fragment/?menu=3', $crawler->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame(['/host/page/requests?menu=3&period=6h'], $hrefs($crawler->filter('a.jm-digest__open')));
        static::assertSame('/host/page/?menu=3', $crawler->filter('a.jm-brand')->attr('href'));

        $fragment = new Crawler((string) $renderer->fragment($request, '', new FakeHostUrls())->getContent());

        static::assertSame(['Overview', 'jm-visually-hidden'], [$fragment->filter('.jm-screen > h1')->text(), $fragment->filter('.jm-screen > h1')->attr('class')]);
        static::assertCount(0, $fragment->filter('.jm-heading'), 'the page opens on its cards');
        static::assertSame(['Requests'], $fragment->filter('.jm-card h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertCount(1, $fragment->filter('template[data-jm-slot-content="drawer"] .jm-drawer__list'), 'a refresh brings the content of the drawer');
        static::assertSame(['Preferences', 'Configuration file'], $crawler->filter('#jm-drawer h3')->each(static fn(Crawler $h3): string => $h3->text()));
    }

    public function testAFailedReadOfTheOverviewIsToldOnceAndNotReadAgain(): void
    {
        $reader = new ThrowingTotals(new \RuntimeException('Gone'));
        $renderer = $this->renderer([self::overview(self::checks()), self::tableScreen('requests'), new StubScreen('background', view: static fn(): ScreenView => self::tableView())], reader: $reader, checks: self::checks());

        foreach ([
            'page' => $renderer->page(Request::create('/', parameters: ['rest' => '1']), '', new FakeHostUrls())->html,
            'fragment' => (string) $renderer->fragment(Request::create('/'), '', new FakeHostUrls())->getContent(),
        ] as $kind => $html) {
            static::assertCount(1, (new Crawler($html))->filter('.jm-state'), $kind);
        }

        static::assertSame(2, $reader->calls, 'one read per display');
    }

    public function testOnlyAStorageScreenFlushesTheBuffer(): void
    {
        [$flusher, $storage] = $this->bufferedFlusher();
        $renderer = $this->renderer([new StubScreen(), new StubBlockScreen()], $flusher);

        $renderer->page(Request::create('/'), 'probe', new FakeHostUrls());
        $renderer->fragment(Request::create('/'), 'probe', new FakeHostUrls());
        static::assertSame(0, $storage->stores);

        $renderer->page(Request::create('/'), 'stub', new FakeHostUrls());
        static::assertSame(1, $storage->stores);
    }

    public function testThePageOfTheOverviewAwaitsItsCardsWhichTheirOwnRequestFlushesAndReads(): void
    {
        [$flusher, $storage] = $this->bufferedFlusher();
        $reader = new FixedReader();
        $stack = new FixedGlance();
        $renderer = $this->renderer([self::overview(sources: [new RequestsScreen(new ApplicationChecks([]), 1000)], stack: $stack), self::tableScreen('requests'), new StubBlockScreen('stack')], $flusher, $reader);

        $page = new Crawler($renderer->page(Request::create('/'), '', new FakeHostUrls())->html);

        static::assertSame([0, [], [false]], [$storage->stores, $reader->queries, $stack->refreshes], 'the page neither flushes nor reads its cards, and reads the stack without its slow reads');
        static::assertSame(['Requests'], $page->filter('.jm-digests[data-jm-awaited] > .jm-digest--awaited h2')->each(static fn(Crawler $h2): string => $h2->text()));
        static::assertSame(['Requests'], $page->filter('.jm-digest--curve.jm-digest--awaited .jm-digest__label')->each(static fn(Crawler $label): string => $label->text()));
        static::assertCount(0, $page->filter('[data-jm-figure], .jm-raised__toggle'));
        static::assertCount(1, $page->filter('.jm-screen[data-jm-reading]'));
        static::assertStringContainsString('rest=1', (string) $page->filter('a[data-jm-rest]')->attr('href'));

        $cards = new Crawler((string) $renderer->fragment(Request::create('/', parameters: ['cards' => '1']), '', new FakeHostUrls())->getContent());

        static::assertSame([1, [false, false]], [$storage->stores, $stack->refreshes], 'the cards are read after a flush, without the slow reads of the stack');
        static::assertNotSame([], $reader->queries);
        static::assertCount(1, $cards->filter('.jm-digest--requests [data-jm-figure="Requests"]'));
        static::assertCount(0, $cards->filter('[data-jm-awaited], [data-jm-reading], a[data-jm-rest]'));

        $renderer->fragment(Request::create('/'), '', new FakeHostUrls());
        $whole = new Crawler($renderer->page(Request::create('/', parameters: ['rest' => '1']), '', new FakeHostUrls())->html);

        static::assertSame([false, false, true, true], $stack->refreshes, 'a refresh and the whole page start them');
        static::assertCount(1, $whole->filter('.jm-digest--requests [data-jm-figure="Requests"]'));
        static::assertCount(0, $whole->filter('[data-jm-awaited]'));
    }

    public function testTheCardsTakeTheSortsTheirFragmentAsksFor(): void
    {
        $row = static fn(string $key, int $requests, float $milliseconds): ReportRow => new ReportRow(md5($key), $key, $key, [Metric::REQUEST_DURATION => new MetricValue($requests, $requests * $milliseconds, $milliseconds)]);
        $reader = new FixedReader(static fn(ReportQuery $query): Report => $query->family === Family::Request ? new Report([$row('GET app_busy', 9, 1.0), $row('GET app_slow', 2, 90.0)], null, 2) : new Report());
        $renderer = $this->renderer([self::overview(sources: [new RequestsScreen(new ApplicationChecks([]), 1000)]), self::tableScreen('requests')], reader: $reader);
        $card = static function (mixed $sorts, bool $fragment = true) use ($renderer): array {
            $request = Request::create('/', parameters: ['rest' => '1', 'sorts' => $sorts]);
            $html = $fragment ? (string) $renderer->fragment($request, '', new FakeHostUrls())->getContent() : $renderer->page($request, '', new FakeHostUrls())->html;
            $card = (new Crawler($html))->filter('.jm-digest--requests');

            return [$card->filter('[aria-sort]')->text(), $card->filter('tbody .jm-digest__name')->first()->text(), $card->filter('a.jm-digest__open')->attr('href')];
        };

        static::assertSame(['Requests↓', 'app_busy', '/host/page/requests?menu=3&period=1h&sort=requests&dir=desc'], $card(['requests' => 'requests.desc', 'unknown' => 'avg.asc']));
        static::assertSame(['Requests↑', 'app_slow', '/host/page/requests?menu=3&period=1h&sort=requests&dir=asc'], $card(['requests' => 'requests.asc']));

        foreach (['requests.desc', ['requests' => 'requests'], ['requests' => 'requests.up'], ['requests' => ['requests.desc']], ['requests' => "requests.desc\n"], ['requests' => 'nothing.desc']] as $hostile) {
            static::assertSame(['Avg↓', '/host/page/requests?menu=3&period=1h'], array_values(array_intersect_key($card($hostile), [0 => true, 2 => true])));
        }

        static::assertSame('Avg↓', $card(['requests' => 'requests.desc'], false)[0], 'the address of the page holds no sort of a card');
    }

    public function testABlockScreenHasNoPeriodSelector(): void
    {
        $screen = new StubBlockScreen('stub', blocks: [self::hits()]);

        $html = $this->renderer([$screen])->page(Request::create('/', parameters: ['period' => '6h']), 'stub', new FakeHostUrls())->html;

        static::assertStringNotContainsString('jm-period', $html);
        static::assertStringContainsString('<h1 class="jm-heading__title">Stub</h1>', $html);
        static::assertStringNotContainsString('jm-heading__text', $html, 'a screen that shows its tiles needs no sentence');
    }

    public function testTheFragmentIsTheScreenAloneWithTheHeaders(): void
    {
        $response = $this->renderer()->fragment(Request::create('/'), 'stub', new FakeHostUrls());
        $html = (string) $response->getContent();

        static::assertSame(200, $response->getStatusCode());
        static::assertStringStartsWith('<div class="jm-screen"', trim($html));
        static::assertStringContainsString('<table', $html);
        static::assertStringNotContainsString('jm-header', $html);
        static::assertStringContainsString('<h1 class="jm-heading__title">Stub</h1>', $html);
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function testAnActionRunsThenRedirectsToThePageOfTheHost(): void
    {
        $screen = new StubActionScreen();

        $response = $this->renderer([$screen])->action($this->post(['action' => 'ping']), 'stub', new FakeHostUrls());

        static::assertSame(303, $response->getStatusCode());
        static::assertSame('/host/page/stub?menu=3', $response->headers->get('Location'));
        static::assertSame(['ping'], $screen->ran);
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
    }

    public function testARefusedActionRunsNothing(): void
    {
        $screen = new StubActionScreen();

        try {
            $this->renderer([$screen])->action($this->post(['action' => 'ping'], 'cross-site'), 'stub', new FakeHostUrls());
            static::fail('The action was not refused.');
        } catch (AccessDeniedHttpException $e) {
            static::assertSame(403, $e->getStatusCode());
        }

        static::assertSame([], $screen->ran);
    }

    public function testAnActionMustBePosted(): void
    {
        $screen = new StubActionScreen();
        $request = Request::create('/', 'GET', ['action' => 'ping'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        try {
            $this->renderer([$screen])->action($request, 'stub', new FakeHostUrls());
            static::fail('A GET request ran the action.');
        } catch (MethodNotAllowedHttpException $e) {
            static::assertSame(405, $e->getStatusCode());
            static::assertSame('POST', $e->getHeaders()['Allow'] ?? null);
        }

        static::assertSame([], $screen->ran);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function unknownActions(): iterable
    {
        yield 'missing field' => ['stub', []];
        yield 'undeclared name' => ['stub', ['action' => 'pong']];
        yield 'array field' => ['stub', ['action' => ['ping']]];
        yield 'screen without action' => ['plain', ['action' => 'ping']];
        yield 'unknown path' => ['nope', ['action' => 'ping']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('unknownActions')]
    public function testAnUnknownActionIsNotFound(string $path, array $fields): void
    {
        $screen = new StubActionScreen();

        try {
            $this->renderer([$screen, new StubBlockScreen('plain')])->action($this->post($fields), $path, new FakeHostUrls());
            static::fail('The action was found.');
        } catch (NotFoundHttpException) {
            $this->addToAssertionCount(1);
        }

        static::assertSame([], $screen->ran);
    }

    public function testAnActionThatThrowsStillRedirectsAndIsLogged(): void
    {
        $screen = new StubActionScreen(failure: new \RuntimeException('Ping failed'));
        $logger = $this->logger();

        $response = $this->renderer([$screen], logger: $logger)->action($this->post(['action' => 'ping']), 'stub', new FakeHostUrls());

        static::assertSame(303, $response->getStatusCode());
        static::assertSame('/host/page/stub?menu=3', $response->headers->get('Location'));
        static::assertSame(['error JMonitor could not run the "ping" action of the "stub" screen: Ping failed'], $logger->messages);
    }

    public function testAnActionWhoseConfirmationCannotBeWordedIsLeftOutAndLogged(): void
    {
        $screen = new StubConfirmedScreen(['ping' => null, 'purge' => new Confirmation('Purge?', 'Everything is lost.', 'Purge'), 'drop' => new \RuntimeException('No size')]);
        $logger = $this->logger();

        $modal = new Crawler((string) $this->renderer([new StubBlockScreen(), $screen], logger: $logger)->fragment(Request::create('/'), 'confirmed', new FakeHostUrls())->getContent());

        static::assertSame(['jm-modal-action-ping', 'jm-modal-action-purge'], $modal->filter('.jm-modal__head > form button, .jm-modal__head > button')->each(static fn(Crawler $button): string => (string) $button->attr('id')));
        static::assertSame('Everything is lost.', $modal->filter('#jm-modal-confirm-purge .jm-confirm__text')->text());
        static::assertSame(['error JMonitor could not word the confirmation of the "drop" action of the "confirmed" screen: No size'], $logger->messages);
    }

    public function testTheToolbarShowsOneFormPerAction(): void
    {
        $screen = new StubActionScreen(actions: ['ping' => '<b>Ping</b>', 'purge-all' => 'Purge']);

        $html = $this->renderer([$screen])->page(Request::create('/'), 'stub', new FakeHostUrls())->html;
        $forms = (new Crawler($html))->filter('.jm-toolbar form');

        static::assertCount(2, $forms);
        static::assertSame('/host/action/stub?menu=3', $forms->attr('action'));
        static::assertSame('post', $forms->attr('method'));
        static::assertSame('ping', $forms->filter('input[type="hidden"][name="action"]')->attr('value'));
        static::assertSame('purge-all', $forms->eq(1)->filter('input[type="hidden"][name="action"]')->attr('value'));
        static::assertSame('<b>Ping</b>', $forms->filter('button[type="submit"].jm-button')->text());
        static::assertStringContainsString('&lt;b&gt;Ping&lt;/b&gt;', $html);
        static::assertCount(0, $forms->filter('input[name="token"]'));

        $stack = new RequestStack();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack->push($request);
        $tokens = new CsrfTokenManager(storage: new SessionTokenStorage($stack));

        $forms = (new Crawler($this->renderer([$screen], guard: new ActionGuard($tokens))->page($request, 'stub', new FakeHostUrls())->html))->filter('.jm-toolbar form');

        static::assertCount(2, $forms->filter('input[type="hidden"][name="token"]'));
        static::assertTrue($tokens->isTokenValid(new CsrfToken('jmonitor', (string) $forms->filter('input[name="token"]')->attr('value'))));
    }

    public function testAHostileActionUrlAndActionNameAreEscaped(): void
    {
        $screen = new StubActionScreen(actions: ['x"><script>' => 'Ping']);

        $html = $this->renderer([$screen])->page(Request::create('/'), 'stub', new FakeHostUrls('"><script>'))->html;
        $form = (new Crawler($html))->filter('.jm-toolbar form');

        static::assertSame('"><script>/action/stub?menu=3', $form->attr('action'));
        static::assertSame('x"><script>', $form->filter('input[name="action"]')->attr('value'));
        static::assertStringContainsString('action="&quot;&gt;&lt;script&gt;/action/stub?menu=3"', $html);
        static::assertStringContainsString('value="x&quot;&gt;&lt;script&gt;"', $html);
        static::assertStringNotContainsString('"><script>', $html);
    }

    public function testAScreenWithoutActionAsksForNoToken(): void
    {
        $tokens = new class implements CsrfTokenManagerInterface {
            public int $calls = 0;

            public function getToken(string $tokenId): CsrfToken
            {
                ++$this->calls;

                return new CsrfToken($tokenId, 'spy');
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                ++$this->calls;

                return new CsrfToken($tokenId, 'spy');
            }

            public function removeToken(string $tokenId): ?string
            {
                ++$this->calls;

                return null;
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                ++$this->calls;

                return false;
            }
        };
        $renderer = $this->renderer([$this->screenWithATable(), new StubBlockScreen(), new StubActionScreen('idle', [])], guard: new ActionGuard($tokens));

        foreach (['stub', 'probe', 'idle'] as $path) {
            $request = Request::create('/');
            $request->setSession(new Session(new MockArraySessionStorage()));

            $html = $renderer->page($request, $path, new FakeHostUrls())->html;
            $renderer->fragment($request, $path, new FakeHostUrls());

            static::assertStringNotContainsString('<form', $html);
            static::assertFalse($request->getSession()->isStarted());
        }

        static::assertSame(0, $tokens->calls);
    }

    public function testASubScreenIsReachedThroughItsParent(): void
    {
        $child = new StubParentScreen('child', blocks: [self::hits()], actions: ['ping' => 'Ping']);
        $renderer = $this->renderer([new StubParentScreen('stub', ['child' => $child]), new StubBlockScreen('other')]);

        $content = $renderer->page(Request::create('/'), 'stub/child', new FakeHostUrls());
        $crawler = new Crawler($content->html);

        static::assertSame('JMonitor — Child', $content->title);
        static::assertSame('Child', $crawler->filter('h1')->text());
        static::assertCount(0, $crawler->filter('.jm-heading__text'));
        static::assertSame('12', $crawler->filter('#jm-hits-wrap tbody')->text());
        static::assertSame('/host/fragment/stub/child?menu=3', $crawler->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/host/action/stub/child?menu=3', $crawler->filter('.jm-toolbar form')->attr('action'));

        $fragment = (string) $renderer->fragment(Request::create('/'), 'stub/child', new FakeHostUrls())->getContent();

        static::assertSame('12', (new Crawler($fragment))->filter('#jm-hits-wrap tbody')->text());
    }

    public function testTheSortLinksOfASubScreenStayOnItsPath(): void
    {
        $child = new StubScreen('child', view: static fn(): ScreenView => new ScreenView([
            new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name'), new Column('count', 'Count', sort: 'count')], [
                new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('1')]),
            ]),
        ]));
        $renderer = $this->renderer([new StubParentScreen('stub', ['child' => $child])]);
        $request = Request::create('/', parameters: ['period' => '6h', 'sort' => 'name', 'dir' => 'asc']);

        foreach ([
            $renderer->page($request, 'stub/child', new FakeHostUrls())->html,
            (string) $renderer->fragment($request, 'stub/child', new FakeHostUrls())->getContent(),
        ] as $html) {
            $sorts = (new Crawler($html))->filter('a.jm-sort');

            static::assertSame('/host/page/stub/child?menu=3&period=6h&sort=name&dir=desc', $sorts->eq(0)->attr('href'));
            static::assertSame('/host/page/stub/child?menu=3&period=6h&sort=count&dir=desc', $sorts->eq(1)->attr('href'));
        }
    }

    public function testAnUnknownSubScreenAThirdSegmentAndAChildOfAPlainScreenAreNotFound(): void
    {
        $child = new StubParentScreen('child', actions: ['ping' => 'Ping']);
        $parent = new StubParentScreen('stub', ['child' => $child]);
        $logger = $this->logger();
        $renderer = $this->renderer([
            $parent,
            new StubBlockScreen('plain'),
            new StubParentScreen('hidden', ['child' => $child], available: false),
            new StubParentScreen('broken', new \RuntimeException('Lookup failed')),
        ], logger: $logger);

        foreach (['stub/nope', 'stub/child/x', 'stub/child/', 'stub/Child', 'stub/../child', 'stub//child', 'plain/child', 'hidden/child', 'broken/child'] as $path) {
            foreach ([
                static fn() => $renderer->page(Request::create('/'), $path, new FakeHostUrls()),
                static fn() => $renderer->fragment(Request::create('/'), $path, new FakeHostUrls()),
                fn() => $renderer->action($this->post(['action' => 'ping']), $path, new FakeHostUrls()),
            ] as $call) {
                try {
                    $call();
                    static::fail(sprintf('"%s" was found.', $path));
                } catch (NotFoundHttpException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        static::assertSame(['nope', 'nope', 'nope'], $parent->asked);
        static::assertSame([], $child->ran);
        static::assertSame(array_fill(0, 3, 'error JMonitor could not open the "broken/child" screen: Lookup failed'), $logger->messages);
    }

    public function testAnActionOfASubScreenRunsOnItAndRedirectsToIt(): void
    {
        $child = new StubParentScreen('child', actions: ['ping' => 'Ping']);
        $parent = new StubParentScreen('stub', ['child' => $child], actions: ['ping' => 'Ping']);

        $response = $this->renderer([$parent])->action($this->post(['action' => 'ping']), 'stub/child', new FakeHostUrls());

        static::assertSame(303, $response->getStatusCode());
        static::assertSame('/host/page/stub/child?menu=3', $response->headers->get('Location'));
        static::assertSame(['ping'], $child->ran);
        static::assertSame([], $parent->ran);
    }

    public function testAnUnknownActionOfASubScreenIsNotFound(): void
    {
        $child = new StubParentScreen('child', actions: ['ping' => 'Ping']);
        $broken = new StubParentScreen('broken', actions: new \RuntimeException('Actions failed'));
        $renderer = $this->renderer([new StubParentScreen('stub', ['child' => $child, 'broken' => $broken, 'plain' => new StubBlockScreen('plain')], actions: ['pong' => 'Pong'])]);

        foreach ([['stub/child', 'pong'], ['stub/broken', 'ping'], ['stub/plain', 'ping'], ['stub/nope', 'ping']] as [$path, $action]) {
            try {
                $renderer->action($this->post(['action' => $action]), $path, new FakeHostUrls());
                static::fail(sprintf('The "%s" action of "%s" was found.', $action, $path));
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }

        static::assertSame([], $child->ran);
        static::assertSame([], $broken->ran);
    }

    public function testAFragmentAndAPageAskedForTheRestAreFollowUps(): void
    {
        $screen = new StubBlockScreen('probe');
        $renderer = $this->renderer([$screen]);

        $renderer->page(Request::create('/'), 'probe', new FakeHostUrls());
        $renderer->fragment(Request::create('/'), 'probe', new FakeHostUrls());
        $html = $renderer->page(Request::create('/', parameters: ['rest' => '1']), 'probe', new FakeHostUrls())->html;
        $renderer->page(Request::create('/', parameters: ['rest' => '0']), 'probe', new FakeHostUrls());
        $renderer->page(Request::create('/', parameters: ['rest' => ['1']]), 'probe', new FakeHostUrls());

        static::assertSame([false, true, true, false, false], array_map(static fn(ScreenRequest $request): bool => $request->fragment, $screen->requests));
        static::assertStringNotContainsString('rest=', $html);
    }

    public function testTheConnectionAskedForReachesTheScreen(): void
    {
        $screen = new StubBlockScreen('probe');
        $renderer = $this->renderer([$screen]);

        $renderer->page(Request::create('/', parameters: ['connection' => 'reports']), 'probe', new FakeHostUrls());
        $renderer->fragment(Request::create('/', parameters: ['connection' => 'a.b/é']), 'probe', new FakeHostUrls());
        $renderer->page(Request::create('/'), 'probe', new FakeHostUrls());
        $renderer->page(Request::create('/', parameters: ['connection' => '']), 'probe', new FakeHostUrls());

        static::assertSame(['reports', 'a.b/é', null, null], array_map(static fn(ScreenRequest $request): ?string => $request->instance, $screen->requests));
    }

    public function testAFragmentAndTheRestKeepTheConnection(): void
    {
        $renderer = $this->renderer([new StubBlockScreen('probe', blocks: [self::hits()->withReading()])]);
        $request = Request::create('/', parameters: ['connection' => 'reports']);

        $crawler = new Crawler($renderer->page($request, 'probe', new FakeHostUrls())->html);

        static::assertSame('/host/fragment/probe?menu=3&connection=reports', $crawler->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/host/page/probe?menu=3&connection=reports&rest=1', $crawler->filter('a[data-jm-rest]')->attr('href'));

        $fragment = new Crawler((string) $renderer->fragment($request, 'probe', new FakeHostUrls())->getContent());

        static::assertSame('/host/page/probe?menu=3&connection=reports&rest=1', $fragment->filter('a[data-jm-rest]')->attr('href'));

        $without = new Crawler($renderer->page(Request::create('/'), 'probe', new FakeHostUrls())->html);

        static::assertSame('/host/fragment/probe?menu=3', $without->filter('[data-jm-fragment-url]')->attr('data-jm-fragment-url'));
        static::assertSame('/host/page/probe?menu=3&rest=1', $without->filter('a[data-jm-rest]')->attr('href'));
    }

    public function testAnActionComesBackToTheSameConnection(): void
    {
        $screen = new StubActionScreen();
        $renderer = $this->renderer([$screen]);

        $form = (new Crawler($renderer->page(Request::create('/', parameters: ['connection' => 'reports']), 'stub', new FakeHostUrls())->html))->filter('.jm-toolbar form');

        static::assertSame('reports', $form->filter('input[type="hidden"][name="connection"]')->attr('value'));
        static::assertCount(0, (new Crawler($renderer->page(Request::create('/'), 'stub', new FakeHostUrls())->html))->filter('input[name="connection"]'));

        foreach ([
            ['reports', '/host/page/stub?menu=3&connection=reports'],
            ['a/b é', '/host/page/stub?menu=3&connection=a%2Fb%20%C3%A9'],
            ['', '/host/page/stub?menu=3'],
            [['x'], '/host/page/stub?menu=3'],
        ] as [$connection, $location]) {
            $response = $renderer->action($this->post(['action' => 'ping', 'connection' => $connection]), 'stub', new FakeHostUrls());

            static::assertSame($location, $response->headers->get('Location'));
        }

        static::assertSame(['ping', 'ping', 'ping', 'ping'], $screen->ran);
    }

    public function testAnArrayInPlaceOfTheConnectionIsIgnored(): void
    {
        $screen = new StubBlockScreen('probe', blocks: [self::hits()->withReading()]);
        $renderer = $this->renderer([$screen]);
        $request = Request::create('/', parameters: ['connection' => ['x']]);

        $html = $renderer->page($request, 'probe', new FakeHostUrls())->html;
        $renderer->fragment($request, 'probe', new FakeHostUrls());

        static::assertSame([null, null], array_map(static fn(ScreenRequest $request): ?string => $request->instance, $screen->requests));
        static::assertStringNotContainsString('connection', $html);
    }

    public function testAScreenWhoseActionsThrowStillRenders(): void
    {
        $logger = $this->logger();
        $screen = new StubParentScreen('stub', blocks: [self::hits()], actions: new \RuntimeException('Actions failed'));

        $html = $this->renderer([$screen], logger: $logger)->page(Request::create('/'), 'stub', new FakeHostUrls())->html;

        static::assertSame('12', (new Crawler($html))->filter('#jm-hits-wrap tbody')->text());
        static::assertStringNotContainsString('<form', $html);
        static::assertSame(['error JMonitor could not list the actions of the "stub" screen: Actions failed'], $logger->messages);
    }

    public function testATokenManagerThatThrowsStillRenders(): void
    {
        $tokens = new class implements CsrfTokenManagerInterface {
            public function getToken(string $tokenId): CsrfToken
            {
                throw new \RuntimeException('Session failed');
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                throw new \RuntimeException('Session failed');
            }

            public function removeToken(string $tokenId): ?string
            {
                throw new \RuntimeException('Session failed');
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                throw new \RuntimeException('Session failed');
            }
        };
        $logger = $this->logger();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $screen = new StubActionScreen();
        $renderer = $this->renderer([$screen], guard: new ActionGuard($tokens), logger: $logger);

        $html = $renderer->page($request, 'stub', new FakeHostUrls())->html;

        static::assertStringContainsString('<h1 class="jm-heading__title">Stub</h1>', $html);
        static::assertStringNotContainsString('<form', $html);

        $post = $this->post(['action' => 'ping', 'token' => 'x']);
        $post->setSession(new Session(new MockArraySessionStorage()));

        try {
            $renderer->action($post, 'stub', new FakeHostUrls());
            static::fail('The action was not refused.');
        } catch (AccessDeniedHttpException) {
            $this->addToAssertionCount(1);
        }

        static::assertSame([], $screen->ran);
        static::assertSame([
            'error JMonitor could not protect the actions of the "stub" screen: Session failed',
            'error JMonitor could not check the token of an action of the "stub" screen: Session failed',
        ], $logger->messages);
    }

    public function testAReadingBlockMarksTheScreenAndOffersToLoadTheRest(): void
    {
        $reading = new StubBlockScreen('probe', blocks: [self::hits(), self::hits()->withReading()]);
        $partial = new StubParentScreen('child', blocks: [self::hits()->withReading()]);
        $renderer = $this->renderer([$reading, new StubParentScreen('stub', ['child' => $partial]), new StubBlockScreen('plain', blocks: [self::hits()])]);

        foreach (['probe' => '/host/page/probe?menu=3&rest=1', 'stub/child' => '/host/page/stub/child?menu=3&rest=1'] as $path => $rest) {
            foreach ([
                $renderer->page(Request::create('/'), $path, new FakeHostUrls())->html,
                (string) $renderer->fragment(Request::create('/'), $path, new FakeHostUrls())->getContent(),
            ] as $html) {
                $crawler = new Crawler($html);

                static::assertCount(1, $crawler->filter('.jm-screen[data-jm-reading]'));
                static::assertSame($rest, $crawler->filter('.jm-screen > p.jm-rest > a[data-jm-rest]')->attr('href'));
                static::assertSame('Load the rest', $crawler->filter('a[data-jm-rest]')->text());
            }
        }

        foreach ([
            $renderer->page(Request::create('/'), 'plain', new FakeHostUrls())->html,
            (string) $renderer->fragment(Request::create('/'), 'plain', new FakeHostUrls())->getContent(),
        ] as $html) {
            static::assertStringNotContainsString('data-jm-reading', $html);
            static::assertStringNotContainsString('data-jm-rest', $html);
            static::assertStringNotContainsString('Load the rest', $html);
        }
    }

    public function testAComponentWithAnOutdatedValueOffersToLoadTheRestInItsModal(): void
    {
        $flex = ['up_to_date' => true, 'outdated_recipes' => []];
        $outdated = Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => $flex], ['symfony.flex' => ResultState::Stale]));
        $fresh = Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => $flex]));

        $dialog = (new Crawler($this->renderer([self::overview(), self::stackScreen($outdated)])->page(Request::create('/'), 'stack/symfony', new FakeHostUrls())->html))->filter('dialog#jm-modal[open]');

        static::assertCount(1, $dialog->filter('.jm-modal__frame[data-jm-reading]'));
        static::assertSame('/host/page/stack/symfony?menu=3&rest=1', $dialog->filter('p.jm-rest > a[data-jm-rest]')->attr('href'));
        static::assertStringNotContainsString('Reading…', $dialog->text());

        $html = $this->renderer([self::overview(), self::stackScreen($fresh)])->page(Request::create('/'), 'stack/symfony', new FakeHostUrls())->html;

        static::assertStringNotContainsString('data-jm-reading', $html);
        static::assertStringNotContainsString('Load the rest', $html);
    }

    public function testTheAddressOfAComponentRendersThePageWithItsModalOpen(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => ['up_to_date' => true, 'outdated_recipes' => []]]));
        $renderer = $this->renderer([self::overview(), self::tableScreen('requests'), self::stackScreen($state)]);
        $request = Request::create('/', parameters: ['period' => '6h']);

        $content = $renderer->page($request, 'stack/symfony', new FakeHostUrls(), true);
        $crawler = new Crawler($content->html);
        $dialog = $crawler->filter('dialog#jm-modal[data-jm-dialog][open]');
        $frame = $dialog->filter('[data-jm-modal-content]');

        static::assertSame('JMonitor — Symfony', $content->title);
        static::assertSame('', $content->actions, 'the actions of a component are in its modal');
        static::assertSame(
            ['symfony', 'jm-component-symfony', '/host/fragment/stack/symfony?menu=3&period=6h', 'JMonitor — Symfony'],
            [$frame->attr('data-jm-modal-content'), $frame->attr('data-jm-opener'), $frame->attr('data-jm-fragment-url'), $frame->attr('data-jm-title')],
        );
        static::assertStringContainsString('jm-modal__frame--wide', (string) $frame->attr('class'));
        static::assertSame(['symfony', 'ok', (string) Snapshots::NOW], [
            $dialog->filter('.jm-modal__head')->attr('data-jm-component'),
            $dialog->filter('.jm-modal__head')->attr('data-jm-verdict'),
            $dialog->filter('.jm-modal__head')->attr('data-jm-read-at'),
        ]);
        static::assertSame('Symfony', $dialog->filter('h2#jm-modal-title')->text());
        static::assertSame(['read just now'], $dialog->filter('.jm-modal__head .jm-modal__note')->each(static fn(Crawler $note): string => $note->text()));
        static::assertCount(0, $dialog->filter('.jm-modal__period'), 'a component has no period');
        static::assertSame('/host/page/?menu=3&period=6h', $dialog->filter('a#jm-modal-close[data-jm-modal-close]')->attr('href'), 'closing keeps the period of the page');

        $form = $dialog->filter('.jm-modal__head form.jm-modal__action');

        static::assertSame(['/host/action/stack/symfony?menu=3', 'post'], [$form->attr('action'), $form->attr('method')]);
        static::assertSame(['refresh', '6h'], [$form->filter('input[name="action"]')->attr('value'), $form->filter('input[name="period"]')->attr('value')]);
        static::assertSame('Read again now', $form->filter('button[type="submit"].jm-button')->text());
        static::assertCount(0, $crawler->filter('.jm-toolbar form'));
        static::assertGreaterThan(0, $dialog->filter('.jm-modal__main .jm-dcard')->count());
        static::assertCount(1, $dialog->filter('.jm-modal__aside .jm-dcard'), 'the Flex recipes sit beside the rest');
        static::assertCount(0, $dialog->filter('h1, h2:not(#jm-modal-title)'), 'the page keeps the titles of the first two levels');

        static::assertSame('/host/fragment/?menu=3', $crawler->filter('#jm-main')->attr('data-jm-fragment-url'), 'the page behind is the one of the empty path');
        static::assertSame('Overview', $crawler->filter('#jm-main h1')->text());
        static::assertSame('6h', $crawler->filter('.jm-segmented__item[aria-current]')->text());

        $unknown = new Crawler($renderer->page(Request::create('/', parameters: ['period' => '90d']), 'stack/symfony', new FakeHostUrls())->html);

        static::assertSame('/host/fragment/stack/symfony?menu=3', $unknown->filter('[data-jm-modal-content]')->attr('data-jm-fragment-url'), 'a period that is not offered is not kept');
    }

    public function testTheFragmentOfAComponentIsItsModalAloneWithItsActions(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]));
        $stack = new RequestStack();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack->push($request);
        $tokens = new CsrfTokenManager(storage: new SessionTokenStorage($stack));

        $html = trim((string) $this->renderer([self::overview(), self::stackScreen($state)], guard: new ActionGuard($tokens))->fragment($request, 'stack/symfony', new FakeHostUrls())->getContent());
        $crawler = new Crawler($html);

        static::assertStringStartsWith('<div class="jm-modal__frame', $html);
        static::assertCount(0, $crawler->filter('.jm-screen, .jm-header, dialog, h1'));
        static::assertSame('Read again now', $crawler->filter('form.jm-modal__action button')->text());
        static::assertTrue($tokens->isTokenValid(new CsrfToken('jmonitor', (string) $crawler->filter('form.jm-modal__action input[name="token"]')->attr('value'))));
        static::assertCount(0, $crawler->filter('form.jm-modal__action input[name="period"]'), 'no period asked, none kept');
    }

    public function testTheAddressOfTheStackIsThePageAlone(): void
    {
        $state = Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]));
        $renderer = $this->renderer([self::overview(), self::stackScreen($state)]);

        $content = $renderer->page(Request::create('/'), 'stack', new FakeHostUrls());
        $crawler = new Crawler($content->html);

        static::assertSame('JMonitor — Overview', $content->title);
        static::assertCount(0, $crawler->filter('dialog[open]'));
        static::assertSame('/host/fragment/?menu=3', $crawler->filter('#jm-main')->attr('data-jm-fragment-url'));
        static::assertStringStartsNotWith('<div class="jm-modal__frame', trim((string) $renderer->fragment(Request::create('/'), 'stack', new FakeHostUrls())->getContent()));
    }

    public function testAnActionOfAComponentComesBackToItsModalWithThePeriodAndTheConnection(): void
    {
        $reader = new FakeStackReader(Snapshots::stack(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()])));
        $renderer = $this->renderer([self::overview(), self::stackScreen($reader)]);

        foreach ([
            [['period' => '6h', 'connection' => 'main'], '/host/page/stack/symfony?menu=3&period=6h&connection=main'],
            [['period' => '90d'], '/host/page/stack/symfony?menu=3'],
            [['period' => ['6h']], '/host/page/stack/symfony?menu=3'],
        ] as [$fields, $location]) {
            $response = $renderer->action($this->post(['action' => 'refresh'] + $fields), 'stack/symfony', new FakeHostUrls());

            static::assertSame([303, $location], [$response->getStatusCode(), $response->headers->get('Location')]);
        }

        static::assertSame(['refresh symfony', 'refresh symfony', 'refresh symfony'], $reader->calls);
    }

    public function testTheHeaderHoldsTheBrandTheVersionTheCountersAndTheToolbarAlone(): void
    {
        $renderer = $this->renderer([self::overview(), new StubScreen('requests'), new StubScreen('queries'), new StubBlockScreen('stack')]);

        foreach (['', 'queries', 'stack'] as $path) {
            $header = (new Crawler($renderer->page(Request::create('/'), $path, new FakeHostUrls(), true)->html))->filter('header.jm-header');
            $fragment = (string) $renderer->fragment(Request::create('/'), $path, new FakeHostUrls())->getContent();

            static::assertSame(['jm-header__inner'], $header->children()->each(static fn(Crawler $child): string => (string) $child->attr('class')), $path);
            static::assertSame(['a.jm-brand', ...($path === 'stack' ? [] : ['span.jm-version']), 'div.jm-raised', 'div.jm-toolbar'], $header->filter('.jm-header__inner')->children()->each(static fn(Crawler $child): string => $child->nodeName() . '.' . $child->attr('class')), $path);
            static::assertStringNotContainsString('jm-header', $fragment, $path);
        }
    }

    public function testOnlyThePageOfTheOverviewOffersTheTvModeEvenBehindAModal(): void
    {
        $renderer = $this->renderer([self::overview(), new StubScreen('requests')]);

        foreach (['', 'requests'] as $path) {
            $content = $renderer->page(Request::create('/'), $path, new FakeHostUrls(), hostHeader: true);
            static::assertCount(1, (new Crawler($content->actions))->filter('#jm-tv-toggle[hidden]'), $path);
            static::assertCount(1, (new Crawler($content->html))->filter('[data-jm-tv-head]'), $path);
            static::assertStringNotContainsString('jm-tv', (string) $renderer->fragment(Request::create('/'), $path, new FakeHostUrls())->getContent(), $path);
        }

        $other = $this->renderer([new StubBlockScreen('probe')])->page(Request::create('/'), 'probe', new FakeHostUrls(), true);
        static::assertStringNotContainsString('jm-tv', $other->html);
    }

    public function testUnderAHostHeaderThePageHasNoHeaderOfItsOwn(): void
    {
        $html = $this->renderer([new StubScreen('requests'), new StubBlockScreen('stack')])->page(Request::create('/'), 'requests', new FakeHostUrls(), hostHeader: true)->html;

        static::assertCount(0, (new Crawler($html))->filter('.jm-header'));
    }

    public function testAHostThatShowsTheActionsInItsOwnHeaderGetsThemApartAndNamesTheScreenForAScreenReaderOnly(): void
    {
        $renderer = $this->renderer([new StubParentScreen('stub', blocks: [self::hits()], actions: ['ping' => 'Ping']), new StubBlockScreen('other')]);

        $content = $renderer->page(Request::create('/'), 'stub', new FakeHostUrls(), hostHeader: true);
        $page = new Crawler($content->html);
        $actions = new Crawler($content->actions);

        static::assertCount(0, $page->filter('.jm-toolbar, [data-jm-live-toggle], form'));
        static::assertSame('<div class="jm-raised" data-jm-slot="alerts"></div>', trim($content->alerts));
        static::assertSame(['jm-toolbar'], $actions->filter('body > *')->each(static fn(Crawler $element): string => (string) $element->attr('class')));
        static::assertSame('/host/action/stub?menu=3', $actions->filter('.jm-toolbar form')->attr('action'));
        static::assertSame('Read right now, no period', $actions->filter('.jm-toolbar__note')->text());
        static::assertCount(1, $actions->filter('[data-jm-live-toggle][hidden]'));
        static::assertCount(0, $page->filter('h1'));
        static::assertSame(['Stub'], $page->filter('.jm-screen > h2.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()));

        $fragment = new Crawler((string) $renderer->fragment(Request::create('/'), 'stub', new FakeHostUrls(), true)->getContent());
        static::assertCount(0, $fragment->filter('h1'));
        static::assertSame(['Stub'], $fragment->filter('.jm-screen > h2.jm-visually-hidden')->each(static fn(Crawler $title): string => $title->text()), 'a refresh keeps the title of the host');

        $own = $renderer->page(Request::create('/'), 'stub', new FakeHostUrls());
        static::assertSame(['', ''], [$own->actions, $own->alerts], 'another host keeps the actions and the counters in the header of the page');
        static::assertCount(1, (new Crawler($own->html))->filter('.jm-header > .jm-header__inner > .jm-toolbar form'));
        static::assertSame(['Stub'], (new Crawler($own->html))->filter('.jm-screen > .jm-heading > h1')->each(static fn(Crawler $title): string => $title->text()));
    }

    public function testTheAddressOfADetailRendersThePageWithItsModalOpen(): void
    {
        $renderer = $this->renderer([self::overview(sources: [new RequestsScreen(new ApplicationChecks([]), 1000)]), self::tableScreen('requests'), new StubBlockScreen('stack')]);
        $request = Request::create('/', parameters: ['period' => '6h', 'sort' => 'name', 'dir' => 'asc']);

        $content = $renderer->page($request, 'requests', new FakeHostUrls(), true);
        $crawler = new Crawler($content->html);
        $dialog = $crawler->filter('dialog#jm-modal[data-jm-dialog][open]');

        static::assertSame('JMonitor — Requests', $content->title);
        static::assertCount(1, $dialog);
        static::assertSame(['jm-modal-title', '/host/page/?menu=3&period=6h', 'JMonitor — Overview'], [$dialog->attr('aria-labelledby'), $dialog->attr('data-jm-page-url'), $dialog->attr('data-jm-page-title')]);
        static::assertSame(['requests', '/host/fragment/requests?menu=3&period=6h&sort=name&dir=asc', 'JMonitor — Requests'], [
            $dialog->filter('[data-jm-modal-content]')->attr('data-jm-modal-content'),
            $dialog->filter('[data-jm-modal-content]')->attr('data-jm-fragment-url'),
            $dialog->filter('[data-jm-modal-content]')->attr('data-jm-title'),
        ]);
        static::assertSame(['Requests', 'last 6 hours'], [$dialog->filter('h2#jm-modal-title')->text(), $dialog->filter('.jm-modal__period')->text()]);
        static::assertSame('/host/page/?menu=3&period=6h', $dialog->filter('a#jm-modal-close[data-jm-modal-close]')->attr('href'));
        static::assertSame('Close', $dialog->filter('a#jm-modal-close')->attr('aria-label'));
        static::assertCount(1, $dialog->filter('table'));
        static::assertCount(0, $dialog->filter('h1'), 'the page keeps the only title of the first level');
        static::assertSame('/host/page/?menu=3&period=6h', $crawler->filter('dialog#jm-modal + a.jm-modal__veil')->attr('href'), 'without script, a click beside the modal leads back to the page');

        static::assertSame('/host/fragment/?menu=3', $crawler->filter('#jm-main')->attr('data-jm-fragment-url'), 'the page behind is the one of the empty path');
        static::assertSame('Overview', $crawler->filter('#jm-main h1')->text());
        static::assertSame('/host/page/?menu=3&period=24h', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'), 'the period is chosen on the page');
        static::assertCount(1, $crawler->filter('#jm-main a.jm-digest__open'));
    }

    public function testTheFragmentOfADetailIsItsModalAlone(): void
    {
        $renderer = $this->renderer([self::overview(), self::tableScreen('requests'), self::composed(self::sectionWithATable('messages'))]);

        foreach (['requests' => 'Requests', 'background' => 'Background'] as $path => $title) {
            $response = $renderer->fragment(Request::create('/', parameters: ['period' => '24h']), $path, new FakeHostUrls());
            $html = trim((string) $response->getContent());
            $crawler = new Crawler($html);

            static::assertStringStartsWith('<div class="jm-modal__frame', $html, $path);
            static::assertSame($title, $crawler->filter('h2#jm-modal-title')->text(), $path);
            static::assertCount(1, $crawler->filter('table'), $path);
            static::assertCount(0, $crawler->filter('.jm-screen, .jm-header, dialog, h1'), $path);
            static::assertSame('/host/fragment/' . $path . '?menu=3&period=24h', $crawler->filter('[data-jm-modal-content]')->attr('data-jm-fragment-url'), $path);
            static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $path);
        }
    }

    public function testThePageHoldsAClosedModalThatItsCardsFill(): void
    {
        $renderer = $this->renderer([self::overview(sources: [new RequestsScreen(new ApplicationChecks([]), 1000)]), self::tableScreen('requests'), new StubBlockScreen('stack')]);
        $request = Request::create('/', parameters: ['period' => '6h']);

        $page = new Crawler($renderer->page($request, '', new FakeHostUrls())->html);
        $dialog = $page->filter('dialog#jm-modal[data-jm-dialog]');

        static::assertCount(1, $dialog);
        static::assertNull($dialog->attr('open'));
        static::assertSame('', trim($dialog->html()));
        static::assertSame('/host/page/?menu=3&period=6h', $dialog->attr('data-jm-page-url'));
        static::assertSame(['/host/fragment/requests?menu=3&period=6h'], $page->filter('a.jm-digest__open')->each(static fn(Crawler $link): ?string => $link->attr('data-jm-modal')));

        $fragment = new Crawler((string) $renderer->fragment($request, '', new FakeHostUrls())->getContent());

        static::assertSame(['/host/fragment/requests?menu=3&period=6h'], $fragment->filter('a.jm-digest__open')->each(static fn(Crawler $link): ?string => $link->attr('data-jm-modal')), 'a refresh keeps the cards opening the modal');
        static::assertStringNotContainsString('<dialog', $renderer->page($request, 'stack', new FakeHostUrls())->html, 'a screen of the stack is a page of its own');
    }

    public function testASortLinkOfAModalStaysInIt(): void
    {
        $renderer = $this->renderer([self::overview(), self::tableScreen('requests')]);
        $request = Request::create('/', parameters: ['period' => '6h', 'sort' => 'name', 'dir' => 'asc']);

        foreach ([
            'page' => $renderer->page($request, 'requests', new FakeHostUrls())->html,
            'fragment' => (string) $renderer->fragment($request, 'requests', new FakeHostUrls())->getContent(),
        ] as $kind => $html) {
            $sort = (new Crawler($html))->filter('th a.jm-sort')->eq(1);

            static::assertSame(['jm-stubs-sort-count', '/host/page/requests?menu=3&period=6h&sort=count&dir=desc', '/host/fragment/requests?menu=3&period=6h&sort=count&dir=desc'], [$sort->attr('id'), $sort->attr('href'), $sort->attr('data-jm-modal')], $kind);
        }
    }

    public function testADetailOpensOverTheDefaultScreenWhateverItIs(): void
    {
        $renderer = $this->renderer([new StubBlockScreen('home', blocks: [self::hits()]), self::tableScreen('requests')]);

        $content = $renderer->page(Request::create('/'), 'requests', new FakeHostUrls());
        $crawler = new Crawler($content->html);

        static::assertSame('JMonitor — Requests', $content->title);
        static::assertSame('Home', $crawler->filter('#jm-main h1')->text());
        static::assertSame('/host/page/?menu=3&period=1h', $crawler->filter('dialog#jm-modal[open] a[data-jm-modal-close]')->attr('href'));
    }

    public function testAModalAndItsPageShareOneFlush(): void
    {
        [$flusher, $storage] = $this->flusher();
        $renderer = $this->renderer([self::overview(), self::tableScreen('requests')], $flusher);

        $renderer->page(Request::create('/'), 'requests', new FakeHostUrls());

        static::assertSame(1, $storage->stores);
    }

    public function testAStackScreenReadsNoStorage(): void
    {
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(2, 0.0, 0.0), Metric::MESSAGE_FAILED => new MetricValue(1, 0.0, 0.0)]);
        $renderer = $this->renderer([self::tableScreen('requests'), self::tableScreen('queries'), new StubScreen('background', view: static fn(): ScreenView => self::tableView()), new StubBlockScreen('stack')], reader: $reader, checks: self::checks());

        $html = $renderer->page(Request::create('/', parameters: ['period' => '6h']), 'stack', new FakeHostUrls())->html;
        $fragment = (string) $renderer->fragment(Request::create('/', parameters: ['period' => '6h']), 'stack', new FakeHostUrls())->getContent();

        static::assertSame([], $reader->totalRequests);
        static::assertStringNotContainsString('<dialog', $html . $fragment);
    }

    public function testTheTotalsAreReadOncePerDisplayEvenUnderAModal(): void
    {
        $checks = self::checks();
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
        $requests = new StubScreen('requests', view: static fn(ReaderInterface $reader): ScreenView => new ScreenView(
            self::tableView()->tables,
            raised: $checks->raised($reader, Period::OneHour, 1800000000),
        ));
        $renderer = $this->renderer([self::overview($checks), $requests, self::composed(self::sectionWithATable('messages'))], reader: $reader, checks: $checks);

        foreach (['', 'requests', 'background'] as $path) {
            $reader->totalRequests = [];
            $renderer->page(Request::create('/', parameters: ['rest' => '1']), $path, new FakeHostUrls());

            static::assertCount(1, $reader->totalRequests, $path . ': the page and its modal share one read');

            $reader->totalRequests = [];
            $renderer->fragment(Request::create('/'), $path, new FakeHostUrls());

            static::assertCount(1, $reader->totalRequests, $path);
        }
    }

    public function testAFailedFlushIsToldOnThePageAndInItsModalAndNothingIsRead(): void
    {
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
        $flusher = $this->failingFlusher();
        $renderer = $this->renderer([self::overview(self::checks()), self::tableScreen('requests'), self::composed(self::sectionWithATable('messages'))], $flusher, $reader, checks: self::checks());

        foreach (['requests', 'background'] as $path) {
            $crawler = new Crawler($renderer->page(Request::create('/'), $path, new FakeHostUrls())->html);
            $fragment = new Crawler((string) $renderer->fragment(Request::create('/'), $path, new FakeHostUrls())->getContent());

            static::assertCount(1, $crawler->filter('#jm-main .jm-state'), $path);
            static::assertCount(1, $crawler->filter('#jm-modal .jm-state'), $path);
            static::assertCount(0, $crawler->filter('#jm-modal table'), $path);
            static::assertCount(1, $fragment->filter('.jm-state'), $path);
            static::assertCount(0, $fragment->filter('table'), $path);
        }

        static::assertNotNull($flusher->lastFailure());
        static::assertSame([], $reader->totalRequests);
        static::assertSame([], $reader->queries);
    }

    public function testNoTotalsAreReadOnAScreenWithoutPeriod(): void
    {
        $reader = new FixedReader(totals: [self::SERVER_ERRORS => new MetricValue(1, 0.0, 0.0)]);
        $renderer = $this->renderer([
            new StubBlockScreen('home'),
            self::tableScreen('requests'),
            self::composed(self::sectionWithATable('commands')),
            new StubBlockScreen('stack'),
        ], reader: $reader, checks: self::checks());

        foreach (['', 'stack', 'requests'] as $path) {
            $renderer->page(Request::create('/'), $path, new FakeHostUrls());
            $renderer->fragment(Request::create('/'), $path, new FakeHostUrls());
        }

        static::assertSame([], $reader->totalRequests);

        $renderer->page(Request::create('/'), 'background', new FakeHostUrls());
        $renderer->fragment(Request::create('/'), 'background', new FakeHostUrls());

        static::assertCount(2, $reader->totalRequests, 'A composed screen reads its checks for its sections, once per display.');
    }

    public function testTheBrandLeadsToTheHomeOfThePage(): void
    {
        $renderer = $this->renderer();

        $brand = (new Crawler($renderer->page(Request::create('/'), 'stub', new FakeHostUrls(), true)->html))->filter('a.jm-brand');

        static::assertSame('/host/page/?menu=3', $brand->attr('href'));
        static::assertSame('JMonitor', $brand->text());
        static::assertStringNotContainsString('jm-brand', $renderer->page(Request::create('/'), 'stub', new FakeHostUrls())->html);
    }

    public function testAScreenWithoutPeriodSaysItIsReadRightNow(): void
    {
        $renderer = $this->renderer([$this->screenWithATable(), new StubBlockScreen('probe')]);

        $toolbar = (new Crawler($renderer->page(Request::create('/', parameters: ['period' => '6h']), 'probe', new FakeHostUrls())->html))->filter('.jm-toolbar');

        static::assertStringContainsString('Read right now, no period', $toolbar->text());
        static::assertCount(0, $toolbar->filter('.jm-segmented'));
        static::assertStringNotContainsString('Read right now', $renderer->page(Request::create('/'), 'stub', new FakeHostUrls())->html);
    }

    public function testTheHeadingNamesTheScreen(): void
    {
        $renderer = $this->renderer();

        foreach ([
            'page' => $renderer->page(Request::create('/'), 'stub', new FakeHostUrls())->html,
            'fragment' => (string) $renderer->fragment(Request::create('/'), 'stub', new FakeHostUrls())->getContent(),
        ] as $kind => $html) {
            $crawler = new Crawler($html);

            static::assertCount(1, $crawler->filter('h1'), $kind);
            static::assertSame('Stub', $crawler->filter('.jm-screen > .jm-heading > h1.jm-heading__title')->text(), $kind);
        }
    }

    public function testAComposedScreenFlushesBeforeItReads(): void
    {
        [$flusher, $storage] = $this->flusher();
        $seen = [];
        $section = new StubSection('commands', static function () use ($storage, &$seen): ScreenView {
            $seen[] = $storage->stores;

            return new ScreenView();
        });
        $renderer = $this->renderer([self::composed($section), new StubBlockScreen()], $flusher);

        $renderer->page(Request::create('/'), 'probe', new FakeHostUrls());
        static::assertSame(0, $storage->stores);

        $renderer->page(Request::create('/'), 'background', new FakeHostUrls());
        static::assertSame(1, $storage->stores);
        static::assertSame([1], $seen);
    }

    public function testASortLinkOfASectionNamesItAndEndsWithItsAnchor(): void
    {
        $renderer = $this->renderer([self::composed(self::sectionWithATable('tasks'), self::sectionWithATable('commands'))]);
        $links = static fn(Crawler $crawler, string $section): array => $crawler->filter('section#jm-' . $section . ' a.jm-sort')->each(static fn(Crawler $link): string => (string) $link->attr('href'));
        $sorted = static fn(Crawler $crawler, string $section): array => [$crawler->filter('section#jm-' . $section . ' th[aria-sort]')->text(), $crawler->filter('section#jm-' . $section . ' th[aria-sort]')->attr('aria-sort')];

        foreach ([
            'page' => $renderer->page(Request::create('/', parameters: ['period' => '6h']), 'background', new FakeHostUrls())->html,
            'fragment' => (string) $renderer->fragment(Request::create('/', parameters: ['period' => '6h']), 'background', new FakeHostUrls())->getContent(),
        ] as $kind => $html) {
            $crawler = new Crawler($html);

            static::assertSame(['/host/page/background?menu=3&period=6h&sort=tasks.name&dir=asc#jm-tasks', '/host/page/background?menu=3&period=6h&sort=tasks.runs&dir=asc#jm-tasks'], $links($crawler, 'tasks'), $kind);
            static::assertSame(['/host/page/background?menu=3&period=6h&sort=commands.name&dir=asc#jm-commands', '/host/page/background?menu=3&period=6h&sort=commands.runs&dir=asc#jm-commands'], $links($crawler, 'commands'), $kind);
            static::assertSame(['Runs ↓', 'descending'], $sorted($crawler, 'commands'), $kind);
        }

        foreach ([
            'page' => $renderer->page(Request::create('/', parameters: ['period' => '6h', 'sort' => 'commands.name', 'dir' => 'asc']), 'background', new FakeHostUrls())->html,
            'fragment' => (string) $renderer->fragment(Request::create('/', parameters: ['period' => '6h', 'sort' => 'commands.name', 'dir' => 'asc']), 'background', new FakeHostUrls())->getContent(),
        ] as $kind => $html) {
            $crawler = new Crawler($html);

            static::assertSame(['/host/page/background?menu=3&period=6h&sort=commands.name&dir=desc#jm-commands', '/host/page/background?menu=3&period=6h&sort=commands.runs&dir=desc#jm-commands'], $links($crawler, 'commands'), $kind);
            static::assertSame(['Name ↑', 'ascending'], $sorted($crawler, 'commands'), $kind);
            static::assertSame(['/host/page/background?menu=3&period=6h&sort=tasks.name&dir=asc#jm-tasks', '/host/page/background?menu=3&period=6h&sort=tasks.runs&dir=asc#jm-tasks'], $links($crawler, 'tasks'), $kind);
            static::assertSame(['Runs ↓', 'descending'], $sorted($crawler, 'tasks'), $kind);
        }
    }

    public function testThePeriodLinksKeepTheChosenSortOfASection(): void
    {
        $renderer = $this->renderer([self::composed(self::sectionWithATable('tasks'), self::sectionWithATable('commands'))]);
        $day = static fn(array $parameters): string => (string) (new Crawler($renderer->page(Request::create('/', parameters: $parameters), 'background', new FakeHostUrls())->html))->filter('.jm-segmented__item')->eq(2)->attr('href');

        static::assertSame('/host/page/background?menu=3&period=24h&sort=commands.name&dir=asc', $day(['period' => '6h', 'sort' => 'commands.name', 'dir' => 'asc']));
        static::assertSame('/host/page/background?menu=3&period=24h&sort=commands.runs&dir=desc', $day(['sort' => 'commands.runs']));
        static::assertSame('/host/page/background?menu=3&period=24h', $day(['period' => '6h']));
        static::assertSame('/host/page/background?menu=3&period=24h', $day(['period' => '6h', 'sort' => 'x.y', 'dir' => 'asc']));
    }

    public function testLoadTheRestKeepsThePeriodAndTheSort(): void
    {
        $queues = new StubSourceSection(new StubSection('messages'), [Block::tally(new Tally('Queues', status: 'Counting…'))->withReading()]);
        $renderer = $this->renderer([self::composed($queues, self::sectionWithATable('commands'))]);

        foreach ([
            '/host/page/background?menu=3&period=6h&sort=commands.name&dir=asc&rest=1' => ['period' => '6h', 'sort' => 'commands.name', 'dir' => 'asc'],
            '/host/page/background?menu=3&period=6h&rest=1' => ['period' => '6h'],
        ] as $rest => $parameters) {
            foreach ([
                'page' => $renderer->page(Request::create('/', parameters: $parameters), 'background', new FakeHostUrls())->html,
                'fragment' => (string) $renderer->fragment(Request::create('/', parameters: $parameters), 'background', new FakeHostUrls())->getContent(),
            ] as $kind => $html) {
                $crawler = new Crawler($html);

                static::assertCount(1, $crawler->filter('.jm-screen[data-jm-reading]'), $kind);
                static::assertSame($rest, $crawler->filter('.jm-screen > p.jm-rest > a[data-jm-rest]')->attr('href'), $kind);
            }
        }
    }

    public function testAComposedScreenWithoutAvailableSectionIsNotFound(): void
    {
        $renderer = $this->renderer([new StubScreen(), self::composed(new StubSection('tasks', available: false))]);

        foreach ([
            static fn() => $renderer->page(Request::create('/'), 'background', new FakeHostUrls()),
            static fn() => $renderer->fragment(Request::create('/'), 'background', new FakeHostUrls()),
            fn() => $renderer->action($this->post(['action' => 'ping']), 'background', new FakeHostUrls()),
        ] as $call) {
            try {
                $call();
                static::fail('The composed screen was found.');
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAHostileSortOfAComposedScreenSortsEachSectionByDefault(): void
    {
        $renderer = $this->renderer([self::composed(self::sectionWithATable('commands'))]);

        foreach ([['sort' => ['commands.name']], ['sort' => 'commands.', 'dir' => ['asc']], ['sort' => 'commands.name.x'], ['sort' => 'commands.handled', 'dir' => 'asc']] as $parameters) {
            $crawler = new Crawler($renderer->page(Request::create('/', parameters: $parameters), 'background', new FakeHostUrls())->html);

            static::assertSame('Runs ↓', $crawler->filter('section#jm-commands th[aria-sort]')->text());
            static::assertSame('/host/page/background?menu=3&period=24h', $crawler->filter('.jm-segmented__item')->eq(2)->attr('href'));
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(array $fields, string $site = 'same-origin'): Request
    {
        return Request::create('https://app.example/host/action/stub', 'POST', $fields, server: ['HTTP_SEC_FETCH_SITE' => $site]);
    }

    /** @return AbstractLogger&object{messages: list<string>} */
    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = $level . ' ' . $message;
            }
        };
    }

    /**
     * @param list<ScreenInterface>|null $screens
     */
    public function testAPeriodLongerThanTheRetentionIsNotOffered(): void
    {
        $html = $this->renderer(retention: 86400)->page(Request::create('/', parameters: ['period' => '7d']), 'stub', new FakeHostUrls())->html;
        $crawler = new Crawler($html);

        static::assertSame(['1h', '6h', '24h'], $crawler->filter('.jm-segmented__item')->each(static fn(Crawler $item): string => $item->text()));
        static::assertSame('1h', $crawler->filter('.jm-segmented__item[aria-current]')->text());
    }

    private function renderer(?array $screens = null, ?Flusher $flusher = null, ?ReaderInterface $reader = new FixedReader(), ?ActionGuard $guard = null, ?LoggerInterface $logger = null, ?ApplicationChecks $checks = null, bool $recording = true, ?BufferDirectory $bufferDirectory = null, int $retention = 604800): PageRenderer
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());

        return new PageRenderer(
            new ScreenRegistry($screens ?? [$this->screenWithATable()]),
            new ScreenBuilder($reader, $recording, new MockClock('@1800000000'), $bufferDirectory, $logger, $checks ?? new ApplicationChecks([]), $retention),
            $flusher,
            $twig,
            new Assets(),
            $guard ?? new ActionGuard(),
            $logger,
        );
    }

    private static function stackScreen(StackState|FakeStackReader $state): StackScreen
    {
        $clock = new MockClock('@' . Snapshots::NOW);
        $reader = $state instanceof FakeStackReader ? $state : new FakeStackReader($state);

        return new StackScreen(new ServiceLocator([
            StackReaderInterface::class => static fn(): StackReaderInterface => $reader,
            StackChecks::class => static fn(): StackChecks => new StackChecks([], false, $clock),
        ]), new CardBuilder($clock), $clock, new ServiceLocator([
            'system' => static fn(): ServerDetail => new ServerDetail(new StackChecks([], false, $clock)),
            'php' => static fn(): PhpDetail => new PhpDetail(new StackChecks([], false, $clock)),
            'symfony' => static fn(): SymfonyDetail => new SymfonyDetail(new StackChecks([], false, $clock)),
        ]));
    }

    private static function composed(SectionInterface ...$sections): ComposedScreen
    {
        return new ComposedScreen('background', 'Background', 'Work done in the background', $sections);
    }

    /** @param non-empty-string $id */
    private static function sectionWithATable(string $id): StubSection
    {
        return new StubSection($id, static fn(): ScreenView => new ScreenView([
            new Table($id, ucfirst($id), [new Column('name', 'Name', false, 'name'), new Column('runs', 'Runs', sort: 'runs')], [
                new Row('k1', ['name' => new Cell('a'), 'runs' => new Cell('1')]),
            ]),
        ]), sorts: ['runs' => 'desc', 'name' => 'asc']);
    }

    /**
     * @return array{Flusher, StorageInterface&object{stores: int}} a flusher with one entry to store
     */
    private function flusher(): array
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-renderer-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $clock = new MockClock('@1000');
        $directory = new BufferDirectory($this->dir, 'app');
        $buffer = new FileBuffer($directory, 10, $clock);
        $buffer->append(new Entry(Entry::TYPE_REQUEST, 'GET app_home', 1000.0, 20.0, ['status' => 200]));
        $clock->sleep(11);
        $storage = new class implements StorageInterface {
            public int $stores = 0;

            public function prepare(): bool
            {
                return false;
            }

            public function store(array $aggregates, int $now, array $labels = []): void
            {
                ++$this->stores;
            }

            public function purge(int $now): void {}
        };

        return [new Flusher($buffer, new Aggregator(500), $storage, new FlushLock($directory, 10, $clock), $clock), $storage];
    }

    private static function checks(): ApplicationChecks
    {
        return new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck(), new SlowQueriesCheck(), new RepeatedQueriesCheck()]);
    }

    /** @param list<DigestSourceInterface> $sources */
    private static function overview(?ApplicationChecks $checks = null, array $sources = [], ?FixedGlance $stack = null): OverviewScreen
    {
        return new OverviewScreen(
            $checks ?? new ApplicationChecks([]),
            $sources,
            new PackageVersions(new Releases(new ArrayAdapter(), new FakeReleaseSource()), installed: []),
            new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, null, null, []),
            $stack,
        );
    }

    /** @return array{Flusher, object{stores: int}} a flusher whose buffer holds one entry, and the storage it counts its writes in */
    private function bufferedFlusher(): array
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-renderer-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $clock = new MockClock('@1000');
        $directory = new BufferDirectory($this->dir, 'app');
        $buffer = new FileBuffer($directory, 10, $clock);
        $buffer->append(new Entry(Entry::TYPE_REQUEST, 'GET app_home', 1000.0, 20.0, ['status' => 200]));
        $clock->sleep(11);
        $storage = new class implements StorageInterface {
            public int $stores = 0;

            public function prepare(): bool
            {
                return false;
            }

            public function store(array $aggregates, int $now, array $labels = []): void
            {
                ++$this->stores;
            }

            public function purge(int $now): void {}
        };

        return [new Flusher($buffer, new Aggregator(500), $storage, new FlushLock($directory, 10, $clock), $clock), $storage];
    }

    private static function hits(): Block
    {
        return Block::table(new Table('hits', 'Hits', [new Column('hits', 'Hits', false)], [new Row('h1', ['hits' => new Cell('12')])]));
    }

    private static function tableScreen(string $id): StubScreen
    {
        return new StubScreen($id, view: static fn(): ScreenView => self::tableView());
    }

    private static function tableView(): ScreenView
    {
        return new ScreenView([
            new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name'), new Column('count', 'Count', sort: 'count')], [
                new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('1')]),
            ]),
        ]);
    }

    private function failingFlusher(): Flusher
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-renderer-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $clock = new MockClock('@1000');
        $directory = new BufferDirectory($this->dir, 'app');
        $buffer = new FileBuffer($directory, 10, $clock);
        $buffer->append(new Entry(Entry::TYPE_REQUEST, 'GET app_home', 1000.0, 20.0, ['status' => 200]));
        $clock->sleep(11);
        $storage = new class implements StorageInterface {
            public function prepare(): bool
            {
                return false;
            }

            public function store(array $aggregates, int $now, array $labels = []): void
            {
                throw new \RuntimeException('Gone');
            }

            public function purge(int $now): void {}
        };

        return new Flusher($buffer, new Aggregator(500), $storage, new FlushLock($directory, 10, $clock), $clock);
    }

    private function screenWithATable(): StubScreen
    {
        return new StubScreen(view: static fn(): ScreenView => new ScreenView([
            new Table('stubs', 'Stubs', [new Column('name', 'Name', false, 'name'), new Column('count', 'Count', sort: 'count')], [
                new Row('k1', ['name' => new Cell('a'), 'count' => new Cell('1')]),
            ]),
        ]));
    }
}
