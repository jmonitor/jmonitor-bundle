<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Collector\RedisInfoCollector;
use Jmonitor\JmonitorBundle\Stack\Collector\RedisLink;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\RedisDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\Delta;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeRedis;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\RedisPayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class RedisDetailTest extends TestCase
{
    use DescribesSections;

    private const LIMIT = 2_147_483_648;

    private const PREVIOUS = ['stats' => [
        'total_commands_processed' => 840_000,
        'keyspace_hits' => 8_950,
        'keyspace_misses' => 1_000,
        'evicted_keys' => 4,
        'rejected_connections' => 0,
    ]];

    public function testAServerShowsItsSixBoxesInOrder(): void
    {
        $data = self::data(['memory' => ['max_memory' => self::LIMIT]]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));

        $blocks = (new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Usage', ['Memory' => self::nb('69.8 %'), 'Clients' => '12']],
            ['box', 'Traffic', [
                'Commands' => self::nb('1,000 cmd/s'),
                'Hit rate' => self::nb('95.2 %'),
                'Evicted keys' => '3 [Info]',
                'Refused connections' => '0',
            ]],
            ['box', 'Memory', [
                'Used' => self::nb('1.4 GB'),
                'Peak' => self::nb('1.5 GB'),
                'Limit' => self::nb('2 GB'),
                'Policy' => 'allkeys-lru',
            ]],
            ['box', 'Persistence', [
                'Last RDB snapshot' => 'ok',
                'Last saved' => '5' . self::NBSP . 'min ago',
                'Changes not saved' => '42',
                'AOF' => 'off',
            ]],
            ['box', 'Keyspace', ['db0' => '1,500', 'db1' => '10']],
            ['box', 'Server', [
                'Mode' => 'standalone',
                'Role' => 'master',
                'Uptime' => self::nb('4 d 4 h'),
            ]],
        ], self::describe($blocks));

        $hints = self::hints($blocks);
        self::assertSame(self::nb('1.4 GB') . ' of ' . self::nb('2 GB'), $hints['Usage / Memory']);
        self::assertSame('connected', $hints['Usage / Clients']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['Traffic / Commands']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['Traffic / Hit rate']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['Traffic / Evicted keys']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['Traffic / Refused connections']);
        self::assertSame('since the server started', $hints['Memory / Peak']);
        self::assertSame('any key may be evicted at the limit', $hints['Memory / Policy']);

        self::assertSame(['1,200 with an expiry', '0 with an expiry'], [$hints['Keyspace / db0'], $hints['Keyspace / db1']]);
        self::assertSame(['Keyspace / db0', 'Keyspace / db1'], self::settings($blocks), 'the name of a database is written like the one of a setting');
        self::assertSame(['Usage / Memory'], array_keys(self::shares($blocks)));
        self::assertEqualsWithDelta(69.8, self::shares($blocks)['Usage / Memory'], 0.1);
        self::assertContains('redis.security_only', array_map(static fn(Finding $finding): string => $finding->id, self::findings($snapshot)), 'the version and its support are left to the head of the page and to its check');
        self::assertCount(0, array_filter($blocks, static fn(FigureBox|Notice|Table $section): bool => !$section instanceof FigureBox), 'no table: the keyspace is a box');
    }

    public function testADatabaseWhoseExpiriesAreNotKnownSaysNothingOnHover(): void
    {
        $blocks = (new RedisDetail())->sections(self::server(self::snapshot(self::data(['databases' => ['db0' => ['expires' => null], 'db1' => ['expires' => 'some']]]))), [], Snapshots::NOW);

        self::assertSame(['db0' => '1,500', 'db1' => '10'], self::describe($blocks)[4][2]);
        self::assertSame([null, null], [self::hints($blocks)['Keyspace / db0'], self::hints($blocks)['Keyspace / db1']]);
    }

    public function testWithoutASecondReadingTheWindowsWait(): void
    {
        $blocks = (new RedisDetail())->sections(self::server(self::snapshot(self::data())), [], Snapshots::NOW);
        $traffic = self::describe($blocks)[1][2];
        $hints = self::hints($blocks);

        self::assertSame(['Commands' => '—', 'Hit rate' => self::nb('90.4 %'), 'Evicted keys' => '—', 'Refused connections' => '—'], $traffic);
        self::assertSame('at the next refresh', $hints['Traffic / Commands']);
        self::assertSame('since the server started', $hints['Traffic / Hit rate']);
        self::assertSame('at the next refresh', $hints['Traffic / Evicted keys']);
        self::assertSame('at the next refresh', $hints['Traffic / Refused connections']);
    }

    public function testARateWithoutSecondSampleIsOnlyPromisedWhileTheServerAnswers(): void
    {
        $dead = new ComponentSnapshot(Component::Redis, [
            'redis' => new CollectorResult('redis', self::data(), ResultState::Stale, 'The connection is refused, cannot be opened, or gets no answer in time.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);

        $hints = self::hints((new RedisDetail())->sections(self::server($dead), [], Snapshots::NOW));

        self::assertNull($hints['Traffic / Commands']);
        self::assertNull($hints['Traffic / Evicted keys']);
        self::assertNull($hints['Traffic / Refused connections']);
        self::assertSame('since the server started', $hints['Traffic / Hit rate']);
    }

    public function testItsCountsAreWrittenLikeThoseOfATable(): void
    {
        $data = self::data([
            'clients' => ['connected' => 12_000],
            'persistence' => ['rdb_changes_since_last_save' => 107_530],
            'stats' => ['evicted_keys' => 1_797, 'rejected_connections' => 2_500],
        ]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));

        $blocks = (new RedisDetail())->sections(self::server($snapshot), [], Snapshots::NOW);

        self::assertSame('12,000', self::describe($blocks)[0][2]['Clients']);
        self::assertSame('1,793', self::describe($blocks)[1][2]['Evicted keys']);
        self::assertSame('2,500', self::describe($blocks)[1][2]['Refused connections']);
        self::assertSame('107,530', self::describe($blocks)[3][2]['Changes not saved']);
    }

    public function testWithoutALimitTheMemoryIsItsSizeWithoutABar(): void
    {
        $blocks = (new RedisDetail())->sections(self::server(self::snapshot(self::data())), [], Snapshots::NOW);

        self::assertSame([], self::shares($blocks), 'nothing to draw');
        self::assertSame(self::nb('1.4 GB'), self::describe($blocks)[0][2]['Memory']);
        self::assertSame('no limit', self::hints($blocks)['Usage / Memory']);
        self::assertSame(['Peak', 'Limit', 'Policy'], array_keys(self::describe($blocks)[2][2]), 'the size is not said twice');
        self::assertSame('no limit', self::describe($blocks)[2][2]['Limit']);
        self::assertNull(self::hints($blocks)['Memory / Policy'], 'a policy only acts at a limit');
    }

    public function testThePolicySaysWhatHappensAtTheLimit(): void
    {
        $hint = static fn(string $policy): ?string => self::hints((new RedisDetail())->sections(
            self::server(self::snapshot(self::data(['memory' => ['max_memory' => self::LIMIT, 'max_memory_policy' => $policy]]))),
            [],
            Snapshots::NOW,
        ))['Memory / Policy'];

        self::assertSame('writes are refused at the limit', $hint('noeviction'));
        self::assertSame('any key may be evicted at the limit', $hint('allkeys-lru'));
        self::assertSame('any key may be evicted at the limit', $hint('allkeys-random'));
        self::assertSame('only keys with an expiry are evicted at the limit; without any, writes are refused', $hint('volatile-lru'));
        self::assertSame('only keys with an expiry are evicted at the limit; without any, writes are refused', $hint('volatile-ttl'));
        self::assertNull($hint('unknown-policy'));
    }

    public function testAFewLookupsShowTheRateSinceTheServerStarted(): void
    {
        $data = self::data(['stats' => ['keyspace_hits' => 9_950, 'keyspace_misses' => 1_053]]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::data(), $data));

        $blocks = (new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::nb('90.4 %'), self::describe($blocks)[1][2]['Hit rate'], 'not the 0 % of three lookups missed');
        self::assertSame('since the server started', self::hints($blocks)['Traffic / Hit rate']);
    }

    public function testTheModeOfValkey8IsShown(): void
    {
        $kept = (new RedisInfoCollector(new RedisLink(static fn(): FakeRedis => new FakeRedis(RedisPayloads::valkey8()))))->collect();

        $described = self::describe((new RedisDetail())->sections(self::server(self::snapshot($kept)), [], Snapshots::NOW));

        self::assertSame('standalone', $described[5][2]['Mode']);
        self::assertSame(['Mode', 'Role', 'Uptime'], array_keys($described[5][2]), 'the version is in the head of the page');
    }

    public function testAFigureCarriesTheMarkOfItsCheck(): void
    {
        $data = self::data([
            'memory' => ['used' => 2_126_008_812, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction'],
            'persistence' => ['rdb_last_bgsave_status' => 'err', 'aof_enabled' => 1, 'aof_last_bgrewrite_status' => 'err'],
            'stats' => ['keyspace_hits' => 9_140, 'keyspace_misses' => 1_810, 'rejected_connections' => 2],
        ]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));

        $blocks = (new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW);
        $described = self::describe($blocks);

        self::assertSame(['bad', 'warn', null, 'bad', null, null], array_map(static fn(FigureBox $box): ?string => $box->tone(), $blocks), 'the Info mark of the hit rate frames nothing: the warning after it does');
        self::assertSame(self::nb('99 %') . ' [Critical]', $described[0][2]['Memory']);
        self::assertSame(self::nb('19 %') . ' [Info]', $described[1][2]['Hit rate']);
        self::assertSame('2 [Warning]', $described[1][2]['Refused connections']);
        self::assertSame('noeviction', $described[2][2]['Policy']);
        self::assertSame('err [Critical]', $described[3][2]['Last RDB snapshot']);
        self::assertSame('on', $described[3][2]['AOF']);
        self::assertSame('err [Critical]', $described[3][2]['Last AOF rewrite']);
    }

    public function testUnderAnEvictionPolicyAFullMemoryCarriesNoMark(): void
    {
        $snapshot = self::snapshot(self::data(['memory' => ['used' => 2_126_008_812, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'allkeys-lru']]));

        $blocks = (new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::nb('99 %'), self::describe($blocks)[0][2]['Memory'], 'a full cache that evicts is in its usual state');
    }

    public function testUnderAVolatilePolicyAFullMemoryIsMarkedWhenNoKeyCanExpire(): void
    {
        $memory = ['used' => 2_126_008_812, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'volatile-lru'];
        $expiring = self::snapshot(self::data(['memory' => $memory]));
        $noExpiry = self::snapshot(self::data(['memory' => $memory, 'databases' => ['db0' => ['expires' => '0']]]));

        $memoryOf = static fn(ComponentSnapshot $snapshot): string => self::describe((new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW))[0][2]['Memory'];

        self::assertSame(self::nb('99 %') . ' [Critical]', $memoryOf($noExpiry));
        self::assertSame(self::nb('99 %'), $memoryOf($expiring), 'the keys with an expiry are evicted');
    }

    public function testTheFigureOfTheMemoryIsTheOneOfItsSentence(): void
    {
        $data = self::data(['memory' => ['used' => 2_000_000_000, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction']]);
        $snapshot = self::snapshot($data);
        $findings = self::findings($snapshot);
        $sentences = array_column(array_map(static fn(Finding $finding): array => [$finding->id, $finding->sentence], $findings), 1, 0);

        $blocks = (new RedisDetail())->sections(self::server($snapshot), $findings, Snapshots::NOW);
        $memory = $blocks[0];

        self::assertInstanceOf(FigureBox::class, $memory);
        self::assertStringContainsString(' ' . $memory->figures[0]->value . ' ', $sentences['redis.memory']);
        self::assertStringContainsString('(' . $memory->figures[0]->hint . ')', $sentences['redis.memory']);
    }

    public function testASnapshotOrARewriteInProgressIsTold(): void
    {
        $snapshot = self::snapshot(self::data(['persistence' => [
            'rdb_bgsave_in_progress' => 1,
            'rdb_last_bgsave_status' => 'err',
            'aof_enabled' => 1,
            'aof_rewrite_in_progress' => 1,
            'aof_last_bgrewrite_status' => 'err',
        ]]));

        $described = self::describe((new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame('in progress', $described[3][2]['Last RDB snapshot']);
        self::assertSame('in progress', $described[3][2]['Last AOF rewrite']);
    }

    public function testAnEmptyServerHasNoKeyspaceBox(): void
    {
        $blocks = (new RedisDetail())->sections(self::server(self::snapshot(self::data(['databases' => null]))), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'Memory', 'Persistence', 'Server'], self::titles($blocks));
    }

    public function testTheBoxesWaitForTheirCollector(): void
    {
        $snapshot = Snapshots::of(Component::Redis, [], ['redis' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures']], self::describe((new RedisDetail())->sections(self::server($snapshot), [], Snapshots::NOW)));
        self::assertSame([], (new RedisDetail())->sections(self::server($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnUnreachableServerIsLeftToItsCheckAndToTheHeadOfThePage(): void
    {
        $reason = 'The connection is refused, cannot be opened, or gets no answer in time.';
        $dead = new ComponentSnapshot(Component::Redis, [
            'redis' => new CollectorResult('redis', [], ResultState::Failed, $reason, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);
        $read = new ComponentSnapshot(Component::Redis, [
            'redis' => new CollectorResult('redis', self::data(), ResultState::Stale, $reason, Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);

        self::assertSame([], (new RedisDetail())->sections(self::server($dead), [], Snapshots::NOW), 'its check tells why');

        $blocks = (new RedisDetail())->sections(self::server($read), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Traffic', 'Memory', 'Persistence', 'Keyspace', 'Server'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
        self::assertSame(
            [['redis.failed', 'Critical', 'Redis cannot be reached', $reason]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], array_values(array_filter(self::findings($read), static fn(Finding $finding): bool => $finding->id === 'redis.failed'))),
        );
        self::assertSame([], (new RedisDetail())->sections(new InstanceState('main', null, 'The DSN of this connection cannot be read.', null), [], Snapshots::NOW));
    }

    public function testEverythingAServerSaysIsEscaped(): void
    {
        $snapshot = self::snapshot(self::data([
            'server' => ['mode' => '<b>mode</b>', 'name' => 'valkey', 'valkey_version' => '<s>8</s>'],
            'memory' => ['max_memory' => self::LIMIT, 'max_memory_policy' => '<u>policy</u>'],
            'persistence' => ['rdb_last_bgsave_status' => '<em>err</em>'],
            'replication' => ['role' => '<i>role</i>'],
            'databases' => ['<script>alert(1)</script>' => ['keys' => '1', 'expires' => '0']],
        ]));

        $html = self::render((new RedisDetail())->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW));

        foreach (['<script>', '<b>mode', '<u>policy', '<em>err', '<i>role', '<s>8'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;mode&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;u&gt;policy&lt;/u&gt;', $html);
        self::assertStringContainsString('&lt;em&gt;err&lt;/em&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;role&lt;/i&gt;', $html);
        self::assertStringContainsString('data-jm-figure="&lt;script&gt;alert(1)&lt;/script&gt;"', $html);
    }

    /**
     * @param list<FigureBox|Notice|Table> $sections
     */
    private static function render(array $sections): string
    {
        $blocks = [Block::figureBoxes(array_values(array_filter($sections, static fn(FigureBox|Notice|Table $section): bool => $section instanceof FigureBox)))];

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 4) . '/templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());

        return implode('', array_map(
            static fn(Block $block): string => $twig->render('@Jmonitor/dashboard/block/' . $block->type . '.html.twig', ['block' => $block]),
            $blocks,
        ));
    }

    /**
     * A Redis 7.2 that saved its data five minutes ago, the values given replaced.
     *
     * @param array<string, mixed> $replaced replacing what the stack keeps of the server, recursively; null drops a key
     *
     * @return array<string, mixed>
     */
    private static function data(array $replaced = []): array
    {
        $kept = RedisPayloads::kept();
        $kept['persistence']['rdb_last_save_time'] = Snapshots::NOW - 300;

        return array_filter(array_replace_recursive($kept, $replaced), static fn(mixed $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function snapshot(array $data, ?Delta $delta = null): ComponentSnapshot
    {
        return Snapshots::of(
            Component::Redis,
            ['redis' => $data, 'eol.redis' => RedisPayloads::redisCycles(), 'eol.valkey' => RedisPayloads::valkeyCycles()],
            deltas: $delta === null ? [] : ['redis' => $delta],
        );
    }

    private static function server(ComponentSnapshot $snapshot): InstanceState
    {
        return new InstanceState('cache', null, null, $snapshot, new Server('cache:6379', 'cache:6379'));
    }
}
