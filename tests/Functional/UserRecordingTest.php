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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class UserRecordingTest extends WebTestCase
{
    use PollsThePage;

    private const ADMIN = ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test'];
    private const USER = ['PHP_AUTH_USER' => 'user', 'PHP_AUTH_PW' => 'test'];

    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-user-recording-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheSignedInUserIsStillKnownWhenTheResponseIsSent(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);
        $client->disableReboot();
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $storage = static::getContainer()->get('security.untracked_token_storage');
        static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        static::assertInstanceOf(TokenStorageInterface::class, $storage);
        $seen = [];
        $dispatcher->addListener(KernelEvents::RESPONSE, static function (ResponseEvent $event) use ($storage, &$seen): void {
            if ($event->isMainRequest()) {
                $seen[] = $storage->getToken()?->getUserIdentifier();
            }
        }, 4096);

        $client->request('GET', '/hello/world', server: self::ADMIN);
        static::assertResponseIsSuccessful();
        $client->request('GET', '/hello/world?_switch_user=user', server: self::ADMIN);
        static::assertResponseIsSuccessful();
        $client->request('GET', '/boom', server: self::USER);
        static::assertResponseStatusCodeSame(500);
        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();

        static::assertSame(['admin', 'user', 'user', null], $seen);
    }

    public function testTheRequestsOfEachSignedInUserAreListed(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world', server: self::ADMIN);
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/boom', server: self::USER);
        static::assertResponseStatusCodeSame(500);
        self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="admin"][data-jm-requests="3"]');
        $crawler = self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="user"][data-jm-requests="1"]');

        static::assertResponseIsSuccessful();
        static::assertSame('Users', $crawler->filter('#jm-modal[open] #jm-modal-title')->text());
        $rows = self::userRows($crawler);
        static::assertSame(['user', 'admin'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-user')));
        static::assertSame(['1', '3'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-requests')));
        static::assertSame(['1 × 5xx', ''], $rows->each(static fn(Crawler $row): string => trim($row->filter('td.jm-col-problems')->text())));
        static::assertSame('1', $crawler->filter('#jm-modal .jm-mtotals [data-jm-figure="Server errors"]')->attr('data-jm-value'));
    }

    public function testAUserWhoMetAServerErrorIsTaggedAndRaisesItsCheck(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        for ($i = 0; $i < 3; ++$i) {
            $client->request('GET', '/hello/world', server: self::ADMIN);
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/boom', server: self::USER);
        static::assertResponseStatusCodeSame(500);
        self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="admin"][data-jm-requests="3"]');
        $crawler = self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="user"][data-jm-requests="1"]');

        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame(['jm-modal__aside', 'jm-modal__main'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        static::assertSame(['Users'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertCount(0, $modal->filter('h1, .jm-tile, .jm-panel__footnote, svg.jm-sparkline'));
        static::assertCount(1, $modal->filter('.jm-modal__head .jm-card__dot--bad'));
        static::assertCount(1, $client->request('GET', '/jmonitor/_fragment?cards=1')->filter('.jm-digest--users[data-jm-verdict="bad"]'), 'the card tells the same');

        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Users 2', 'Requests 4', 'Server errors 1 Critical', 'Slow requests 0'], $figures->each(static fn(Crawler $figure): string => $figure->text()));
        static::assertSame('Requests of signed-in users. 80 % of all the requests.', $figures->eq(1)->attr('title'));
        $checks = $modal->filter('.jm-mchecks [data-jm-check]');
        static::assertSame([['requests.server_errors', 'bad', 'Critical 1 server error requests.server_errors']], $checks->each(static fn(Crawler $check): array => [(string) $check->attr('data-jm-check'), (string) $check->attr('data-jm-severity'), $check->text()]));
        static::assertSame('/jmonitor/users?period=1h&sort=problems&dir=desc#jm-users-wrap', $checks->filter('a')->attr('href'));

        $table = $crawler->filter('#jm-users-wrap');
        static::assertSame('Users', $table->filter('.jm-card__head > h3')->text());
        static::assertSame(['User', 'Activity', 'Requests ↕', 'Avg ↕', 'Problems ↓'], $table->filter('thead th')->each(static fn(Crawler $th): string => trim($th->text())));
        static::assertSame('The mean response time of their requests.', $table->filter('thead th')->eq(3)->attr('title'));
        static::assertSame(['1', '3'], $table->filter('tbody tr')->each(static fn(Crawler $row): string => $row->filter('td.jm-num')->first()->text()));
        static::assertCount(3, $table->filter('thead th.jm-col-track time[data-jm-at]'));
        static::assertSame(['Active', 'Slow request', 'Server error'], $table->filter('.jm-track-keys__key')->each(static fn(Crawler $key): string => $key->text()));
        static::assertSame('Active in 1 of 60 intervals', $table->filter('tr[data-jm-user="user"] svg.jm-track')->attr('aria-label'));
        static::assertMatchesRegularExpression('/^Active in [12] of 60 intervals$/', (string) $table->filter('tr[data-jm-user="admin"] svg.jm-track')->attr('aria-label'), 'its three requests may fall on both sides of a minute');
        static::assertCount(1, $table->filter('tr[data-jm-user="user"] rect.jm-track__band'));
        static::assertStringStartsWith('1 server error · ', $table->filter('tr[data-jm-user="user"] rect.jm-track__mark--bad title')->text());
        static::assertCount(0, $table->filter('tr[data-jm-user="admin"] rect.jm-track__mark'));

        $presence = $modal->filter('#jm-detail-users-presence');
        static::assertSame('Signed-in users', $presence->filter('h3')->text());
        static::assertSame('2', $presence->filter('[data-jm-figure="Users"]')->attr('data-jm-value'));
        static::assertContains($presence->filter('[data-jm-figure="Peak"]')->attr('data-jm-value'), ['1', '2'], 'both users only count together when their requests fall in the same minute');
        static::assertCount(1, $presence->filter('.jm-curve[data-jm-curve-points]'));
        $tag = $table->filter('tr[data-jm-user="user"] .jm-tag--bad');
        static::assertSame(['1 × 5xx'], $tag->each(static fn(Crawler $tag): string => $tag->text()));
        static::assertSame(['a', '/jmonitor/exceptions?period=1h'], [$tag->nodeName(), $tag->attr('href')]);
        static::assertMatchesRegularExpression('/^jm-users-[0-9a-f]{16}-tag-exceptions$/', (string) $tag->attr('id'));
        static::assertCount(0, $table->filter('tr[data-jm-user="admin"] .jm-tag'));

        $sorted = $client->request('GET', $checks->filter('a')->attr('href') ?? '');
        static::assertSame(['user', 'admin'], self::userRows($sorted)->each(static fn(Crawler $row): ?string => $row->attr('data-jm-user')));

        foreach (['errors', 'total'] as $removed) {
            $old = $client->request('GET', '/jmonitor/users', ['sort' => $removed, 'dir' => 'asc']);

            static::assertResponseIsSuccessful($removed);
            static::assertSame(['Problems'], $old->filter('th.is-sorted .jm-sort span:first-child')->each(static fn(Crawler $span): string => $span->text()), $removed);
            static::assertSame(['user', 'admin'], self::userRows($old)->each(static fn(Crawler $row): ?string => $row->attr('data-jm-user')), $removed);
        }
    }

    public function testEachRaisedCheckLeadsToTheTableSortedByWhatItCounts(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['slow_threshold' => 15] + $this->recording()['recording']]]);

        for ($i = 0; $i < 2; ++$i) {
            $client->request('GET', '/slow', server: self::ADMIN);
            static::assertResponseIsSuccessful();
        }
        $client->request('GET', '/boom', server: self::USER);
        static::assertResponseStatusCodeSame(500);
        self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="admin"][data-jm-requests="2"]');
        $crawler = self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="user"][data-jm-requests="1"]');

        $links = $crawler->filter('#jm-modal[open] .jm-mchecks a.jm-mchecks__headline');
        static::assertSame(
            [
                ['jm-modal-check-requests.server_errors', '/jmonitor/users?period=1h&sort=problems&dir=desc#jm-users-wrap', '/jmonitor/_fragment/users?period=1h&sort=problems&dir=desc'],
                ['jm-modal-check-requests.slow', '/jmonitor/users?period=1h&sort=slow&dir=desc#jm-users-wrap', '/jmonitor/_fragment/users?period=1h&sort=slow&dir=desc'],
            ],
            $links->each(static fn(Crawler $link): array => [(string) $link->attr('id'), (string) $link->attr('href'), (string) $link->attr('data-jm-modal')]),
        );
        static::assertSame('1 server error', $links->eq(0)->text());
        static::assertMatchesRegularExpression('/^\d slow requests$/', $links->eq(1)->text());

        $byErrors = $client->request('GET', '/jmonitor/users?period=1h&sort=problems&dir=desc');
        static::assertSame('user', self::userRows($byErrors)->first()->attr('data-jm-user'));
        static::assertSame(['Problems'], $byErrors->filter('th.is-sorted .jm-sort span:first-child')->each(static fn(Crawler $span): string => $span->text()));

        $bySlowness = $client->request('GET', '/jmonitor/users?period=1h&sort=slow&dir=desc');
        static::assertResponseIsSuccessful();
        static::assertSame('admin', self::userRows($bySlowness)->first()->attr('data-jm-user'));
        $headers = $bySlowness->filter('#jm-users-wrap thead th');
        static::assertCount(0, $headers->filter('.is-sorted, [aria-sort]'));
        static::assertSame(['↕', '↕', '↕'], $headers->filter('.jm-sort__icon')->each(static fn(Crawler $icon): string => $icon->text()));
        static::assertSame(
            ['/jmonitor/users?period=1h&sort=requests&dir=desc', '/jmonitor/users?period=1h&sort=avg&dir=desc', '/jmonitor/users?period=1h&sort=problems&dir=desc'],
            $headers->filter('a.jm-sort')->each(static fn(Crawler $link): string => (string) $link->attr('href')),
        );
    }

    public function testWithoutSignedInUserTheScreenShowsItsTilesAtZeroAlone(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();
        $crawler = $client->request('GET', '/jmonitor/users');

        static::assertResponseIsSuccessful();
        $modal = $crawler->filter('#jm-modal[open]');
        static::assertSame('ready', $modal->filter('[data-jm-modal-content]')->attr('data-jm-state'));
        static::assertSame(['Users'], $modal->filter('h2')->each(static fn(Crawler $title): string => $title->text()));
        static::assertSame(['jm-modal__aside'], $modal->filter('.jm-modal__body')->children()->each(static fn(Crawler $block): string => (string) $block->attr('class')));
        $figures = $modal->filter('.jm-mtotals [data-jm-figure]');
        static::assertSame(['Users 0', 'Requests 0', 'Server errors 0', 'Slow requests 0'], $figures->each(static fn(Crawler $figure): string => $figure->text()));
        static::assertSame('Requests of signed-in users.', $figures->eq(1)->attr('title'));
        static::assertCount(0, $modal->filter('table, .jm-panel, .jm-state, .jm-mchecks, .jm-tag'));
        static::assertStringNotContainsString('No signed-in activity yet', (string) $client->getResponse()->getContent());
    }

    public function testAnImpersonatedRequestCountsForTheImpersonatedUser(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);

        $client->request('GET', '/hello/world?_switch_user=user', server: self::ADMIN);
        static::assertResponseIsSuccessful();
        $crawler = self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="user"][data-jm-requests="1"]');

        static::assertSame(['user'], self::userRows($crawler)->each(static fn(Crawler $row): ?string => $row->attr('data-jm-user')));
    }

    public function testAnAuthenticationThatNobodyAskedForIsNotTriggered(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording()]);
        $client->disableReboot();

        $client->request('GET', '/lazy/me', server: self::ADMIN);
        static::assertResponseIsSuccessful();
        $client->request('GET', '/lazy/hello/world');
        static::assertResponseIsSuccessful();
        $storage = static::getContainer()->get('security.untracked_token_storage');
        static::assertInstanceOf(TokenStorage::class, $storage);
        static::assertNotNull((new \ReflectionProperty(TokenStorage::class, 'initializer'))->getValue($storage), 'The authentication of the lazy firewall ran.');
        $client->request('GET', '/lazy/me');
        static::assertResponseIsSuccessful();
        $client->request('GET', '/hello/world', server: self::USER);
        static::assertResponseIsSuccessful();
        self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="admin"][data-jm-requests="2"]');
        $crawler = self::requestUntil($client, '/jmonitor/users', 'tr[data-jm-user="user"][data-jm-requests="1"]');

        $rows = self::userRows($crawler);
        static::assertSame(['admin', 'user'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-user')));
        static::assertSame(['2', '1'], $rows->each(static fn(Crawler $row): ?string => $row->attr('data-jm-requests')));
    }

    public function testAHostileIdentifierIsShownEscaped(): void
    {
        $client = static::createClient(['jmonitor' => ['recording' => ['enabled' => false] + $this->recording()['recording']]]);
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        static::assertInstanceOf(Connection::class, $connection);
        $now = time();
        (new DbalStorage($connection, 604800))->store(
            [new Aggregate(Period::OneHour, Period::OneHour->bucketFor($now), Metric::USER_DURATION, '<script>alert(1)</script>', 1, 20.0, 20.0)],
            $now,
        );

        $crawler = $client->request('GET', '/jmonitor/users');
        $html = (string) $client->getResponse()->getContent();

        static::assertResponseIsSuccessful();
        static::assertSame('<<script>alert(1)</script>', $crawler->filter('tr[data-jm-user] th')->text(), 'its initial, then its name');
        static::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        static::assertStringNotContainsString('<script>alert(1)', $html);
    }

    public function testWithoutTheSecurityBundleThereIsNoUsersScreen(): void
    {
        $client = static::createClient(['jmonitor' => $this->recording(), 'security' => false]);

        $client->request('GET', '/hello/world');
        static::assertResponseIsSuccessful();

        $crawler = $client->request('GET', '/jmonitor/');
        static::assertResponseIsSuccessful();
        static::assertNotContains('Users', $crawler->filter('.jm-digest h2')->each(static fn(Crawler $item): string => $item->text()));

        $client->request('GET', '/jmonitor/users');
        static::assertResponseStatusCodeSame(404);
    }

    /**
     * @param array{jmonitor?: array<string, mixed>, security?: bool} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel('test', true, $options['jmonitor'] ?? [], withSecurity: $options['security'] ?? true);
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

    private static function userRows(Crawler $crawler): Crawler
    {
        return $crawler->filter('#jm-users-wrap tbody tr');
    }
}
