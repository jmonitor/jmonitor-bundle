<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Collector\RedisInfoCollector;
use Jmonitor\JmonitorBundle\Stack\Collector\RedisLink;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\RedisDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\Delta;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeRedis;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\RedisPayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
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

    private const ROWS = ['cards: version, persistence, information, config', 'cards: memory', 'cards: connections', 'cards: commands', 'Keys'];

    public function testAServerShowsItsVersionPersistenceMemoryConnectionsCommandsAndKeys(): void
    {
        $data = self::data(['memory' => ['max_memory' => self::LIMIT]]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));

        $sections = self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertSame([
            DetailCard::VERSION => ['Version', ['Security fixes only {warn}'], ['Version' => '7.2.4', 'Active support' => 'ended 28 Feb 2026', 'Security fixes' => 'until 28 Feb 2027']],
            'persistence' => ['Persistence', [], [
                'Last save' => '5' . self::NBSP . 'min ago',
                'Status' => 'ok {ok}',
                'Unsaved changes' => '42',
                'State' => 'off {neutral}',
            ]],
            'information' => ['Redis information', [], [
                'Address' => 'cache:6379',
                'Mode' => 'standalone',
                'Role' => 'master',
                'Connected replicas' => '0',
                'Uptime' => self::nb('4 d 4 h'),
                'Started' => Sections::moment(Snapshots::NOW - 360_000, Snapshots::NOW),
            ]],
            'config' => ['Config', [], [
                'maxmemory' => self::nb('2 GB'),
                'maxmemory-policy' => 'allkeys-lru',
                'maxclients' => '10,000',
            ]],
            'memory' => ['Memory', [], [
                'Memory usage' => self::nb('69.8 %') . ' (info, ' . self::nb('1.4 GB / 2 GB') . ')',
                'Memory' => 'Used ' . self::nb('1.4 GB') . ' | Limit ' . self::nb('2 GB') . ' (info) ¦ Peak ' . self::nb('1.5 GB'),
                'RSS' => self::nb('1.4 GB'),
                'Evicted keys' => '3 [Info]',
                'At the limit' => 'keys are evicted',
            ]],
            'connections' => ['Connections', [], [
                'Connection usage' => self::nb('0.1 %') . ' (info, ' . self::nb('12 / 10,000') . ')',
                'Blocked clients' => '2',
                'Refused connections' => '0 {ok}',
                'Received' => '5,000',
                'Failed logins' => '0',
            ]],
            'commands' => ['Commands', [], [
                'Commands per second' => self::nb('1,000 cmd/s'),
                'Hit rate' => self::nb('95.2 %') . ' (ok, Efficient)',
                'Hits' => '1,000',
                'Misses' => '50',
                'Expired keys' => '300',
                'Error replies' => '3',
            ]],
        ], self::cards($sections));
        self::assertSame(['db0 | 1,500 | 1,200 | ' . self::nb('1 h'), 'db1 | 10 | 0 | —'], self::keys($sections));

        $hints = self::cardHints($sections);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['commands / Commands per second']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['commands / Hit rate']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['commands / Hits']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['commands / Misses']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['memory / Evicted keys']);
        self::assertSame('over the last ' . self::nb('60 s'), $hints['connections / Refused connections']);
        self::assertSame('since the server started', $hints['commands / Error replies']);
        self::assertSame('since the server started', $hints['commands / Expired keys']);
        self::assertSame('connections accepted since the server started', $hints['connections / Received']);
        self::assertSame('of maxclients', $hints['connections / Connection usage']);
        self::assertSame('the most memory used since the server started', $hints['memory / Memory / Peak']);
        self::assertSame('maxmemory', $hints['memory / Memory / Limit']);
        self::assertSame('any key may be evicted at the limit', $hints['config / maxmemory-policy']);
        self::assertContains('redis.security_only', array_map(static fn(Finding $finding): string => $finding->id, self::findings($snapshot)));
    }

    public function testTheBarOfTheMemoryEndsOnItsLimitAndMarksThePeak(): void
    {
        $data = self::data(['memory' => ['used' => 1_073_741_824, 'used_peak' => 1_610_612_736, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction']]);
        $bar = self::bar(self::detail()->sections(self::server(self::snapshot($data)), self::findings(self::snapshot($data)), Snapshots::NOW));

        self::assertSame('ok', $bar->tone, 'the tone of the gauge beside it');
        self::assertSame([['used', 'Used', 1_073_741_824, false], ['free', 'Limit', 1_073_741_824, true]], array_map(static fn(SharePart $part): array => [$part->kind, $part->label, $part->count, $part->bare], $bar->parts));
        self::assertSame(self::nb('2 GB'), $bar->parts[1]->value, 'the limit, not what is left under it');
        self::assertSame(297.0, $bar->tickAt(), 'three quarters of the bar, less its own width');

        $over = self::data(['memory' => ['used' => self::LIMIT + 1_000, 'used_peak' => self::LIMIT + 2_000, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction']]);
        $bar = self::bar(self::detail()->sections(self::server(self::snapshot($over)), self::findings(self::snapshot($over)), Snapshots::NOW));

        self::assertSame(['bad', 0, 397.0], [$bar->tone, $bar->parts[1]->count, $bar->tickAt()], 'a memory past its limit fills the bar, its peak on its end');

        $unknown = self::data(['memory' => ['used_peak' => null, 'max_memory' => self::LIMIT]]);

        self::assertNull(self::bar(self::detail()->sections(self::server(self::snapshot($unknown)), [], Snapshots::NOW))->tick);
    }

    public function testADatabaseWhoseExpiriesAreNotKnownOnlyTellsItsKeys(): void
    {
        $sections = self::detail()->sections(self::server(self::snapshot(self::data(['databases' => ['db0' => ['expires' => null], 'db1' => ['expires' => 'some', 'keys' => 1, 'avg_ttl' => null]]]))), [], Snapshots::NOW);

        self::assertSame(['db0 | 1,500 | — | ' . self::nb('1 h'), 'db1 | 1 | — | —'], self::keys($sections));
    }

    public function testWithoutASecondReadingTheWindowsWait(): void
    {
        $sections = self::detail()->sections(self::server(self::snapshot(self::data())), [], Snapshots::NOW);
        $cards = self::cards($sections);
        $hints = self::cardHints($sections);

        self::assertSame(
            ['—', self::nb('90.4 %') . ' (info)', '9,950', '1,050', '—', '—'],
            [$cards['commands'][2]['Commands per second'], $cards['commands'][2]['Hit rate'], $cards['commands'][2]['Hits'], $cards['commands'][2]['Misses'], $cards['memory'][2]['Evicted keys'], $cards['connections'][2]['Refused connections']],
        );
        self::assertSame('at the next refresh', $hints['commands / Commands per second']);
        self::assertSame('since the server started', $hints['commands / Hit rate']);
        self::assertSame('since the server started', $hints['commands / Hits']);
        self::assertSame('at the next refresh', $hints['memory / Evicted keys']);
        self::assertSame('at the next refresh', $hints['connections / Refused connections']);
    }

    public function testARateWithoutSecondSampleIsOnlyPromisedWhileTheServerAnswers(): void
    {
        $dead = new ComponentSnapshot(Component::Redis, [
            'redis' => new CollectorResult('redis', self::data(), ResultState::Stale, 'The connection is refused, cannot be opened, or gets no answer in time.', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);

        $hints = self::cardHints(self::detail()->sections(self::server($dead), [], Snapshots::NOW));

        self::assertNull($hints['commands / Commands per second']);
        self::assertNull($hints['memory / Evicted keys']);
        self::assertNull($hints['connections / Refused connections']);
        self::assertSame('since the server started', $hints['commands / Hit rate']);
    }

    public function testItsCountsAreWrittenLikeThoseOfATable(): void
    {
        $data = self::data([
            'clients' => ['connected' => 12_000, 'max' => 20_000],
            'persistence' => ['rdb_changes_since_last_save' => 107_530],
            'stats' => ['evicted_keys' => 1_797, 'rejected_connections' => 2_500],
        ]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));

        $cards = self::cards(self::detail()->sections(self::server($snapshot), [], Snapshots::NOW));

        self::assertSame(
            [self::nb('60 %') . ' (info, ' . self::nb('12,000 / 20,000') . ')', '1,793', '2,500', '20,000'],
            [$cards['connections'][2]['Connection usage'], $cards['memory'][2]['Evicted keys'], $cards['connections'][2]['Refused connections'], $cards['config'][2]['maxclients']],
        );
        self::assertSame('107,530', $cards['persistence'][2]['Unsaved changes']);
    }

    public function testAServerThatDoesNotTellItsLimitOfClientsCountsThem(): void
    {
        $cards = self::cards(self::detail()->sections(self::server(self::snapshot(self::data(['clients' => ['max' => null, 'blocked' => null]]))), [], Snapshots::NOW));

        self::assertSame('12', $cards['connections'][2]['Connected clients']);
        self::assertArrayNotHasKey('Connection usage', $cards['connections'][2]);
        self::assertSame(['—', '—'], [$cards['connections'][2]['Blocked clients'], $cards['config'][2]['maxclients']]);
    }

    public function testWithoutALimitTheMemoryIsItsSizeWithoutAGaugeNorABar(): void
    {
        $cards = self::cards(self::detail()->sections(self::server(self::snapshot(self::data())), [], Snapshots::NOW));

        self::assertSame(['Used memory' => self::nb('1.4 GB'), 'Peak' => self::nb('1.5 GB'), 'RSS' => self::nb('1.4 GB'), 'Evicted keys' => '—'], $cards['memory'][2]);
        self::assertSame('no limit {warn}', $cards['config'][2]['maxmemory']);
    }

    public function testThePolicySaysWhatHappensAtTheLimit(): void
    {
        $sections = static fn(string $policy, array $databases = []): array => self::detail()->sections(
            self::server(self::snapshot(self::data(['memory' => ['max_memory' => self::LIMIT, 'max_memory_policy' => $policy], 'databases' => $databases]))),
            [],
            Snapshots::NOW,
        );
        $hint = static fn(string $policy): ?string => self::cardHints($sections($policy))['config / maxmemory-policy'];
        $atTheLimit = static fn(string $policy, array $databases = []): array => [self::cards($sections($policy, $databases))['memory'][2]['At the limit'] ?? null, self::cardHints($sections($policy, $databases))['memory / At the limit'] ?? null];

        self::assertSame('writes are refused at the limit', $hint('noeviction'));
        self::assertSame('any key may be evicted at the limit', $hint('allkeys-lru'));
        self::assertSame('any key may be evicted at the limit', $hint('allkeys-random'));
        self::assertSame('only keys with an expiry are evicted at the limit; without any, writes are refused', $hint('volatile-lru'));
        self::assertSame('only keys with an expiry are evicted at the limit; without any, writes are refused', $hint('volatile-ttl'));
        self::assertNull($hint('unknown-policy'));
        self::assertNull(self::cardHints(self::detail()->sections(self::server(self::snapshot(self::data())), [], Snapshots::NOW))['config / maxmemory-policy'], 'a policy only acts at a limit');

        self::assertSame(['writes are refused', 'maxmemory-policy noeviction'], $atTheLimit('noeviction'));
        self::assertSame(['keys are evicted', 'maxmemory-policy allkeys-lru: any key may be evicted'], $atTheLimit('allkeys-lru'));
        self::assertSame(['keys are evicted', 'maxmemory-policy volatile-ttl: only keys with an expiry are evicted'], $atTheLimit('volatile-ttl'));
        self::assertSame(['writes are refused', 'maxmemory-policy volatile-ttl, and no key has an expiry'], $atTheLimit('volatile-ttl', ['db0' => ['expires' => '0']]));
        self::assertSame([null, null], $atTheLimit('unknown-policy'));
    }

    public function testAFewLookupsShowTheRateSinceTheServerStarted(): void
    {
        $data = self::data(['stats' => ['keyspace_hits' => 9_950, 'keyspace_misses' => 1_053]]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::data(), $data));

        $sections = self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW);

        $commands = self::cards($sections)['commands'][2];

        self::assertSame([self::nb('90.4 %') . ' (info)', '9,950', '1,053'], [$commands['Hit rate'], $commands['Hits'], $commands['Misses']], 'not the 0 % of three lookups missed, nor judged');
        self::assertSame('since the server started', self::cardHints($sections)['commands / Hit rate']);
    }

    public function testTheModeAndTheVersionOfValkey8AreShown(): void
    {
        $kept = (new RedisInfoCollector(new RedisLink(static fn(): FakeRedis => new FakeRedis(RedisPayloads::valkey8()))))->collect();

        $cards = self::cards(self::detail()->sections(self::server(self::snapshot($kept)), [], Snapshots::NOW));

        self::assertSame('standalone', $cards['information'][2]['Mode']);
        self::assertSame('8.1.1', $cards[DetailCard::VERSION][2]['Version'], 'not the Redis version it tells for compatibility');
        self::assertSame('Valkey information', $cards['information'][0]);
        self::assertSame(['Received', 'Failed logins'], \array_slice(array_keys($cards['connections'][2]), -2));
        self::assertSame(['10,000', '2'], [$cards['config'][2]['maxclients'], $cards['connections'][2]['Blocked clients']], 'what the collector adds to the library');
    }

    public function testAFigureCarriesTheMarkOfItsCheck(): void
    {
        $data = self::data([
            'memory' => ['used' => 2_126_008_812, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction'],
            'persistence' => ['rdb_last_bgsave_status' => 'err', 'aof_enabled' => 1, 'aof_last_bgrewrite_status' => 'err', 'aof_current_size' => 52_000],
            'stats' => ['keyspace_hits' => 9_140, 'keyspace_misses' => 1_810, 'rejected_connections' => 2],
        ]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));

        $cards = self::cards(self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(self::nb('99 %') . ' (bad, Full, ' . self::nb('2 GB / 2 GB') . ')', $cards['memory'][2]['Memory usage']);
        self::assertSame('Used ' . self::nb('2 GB') . ' | Limit ' . self::nb('2 GB') . ' (bad) ¦ Peak ' . self::nb('1.5 GB'), $cards['memory'][2]['Memory'], 'the bar takes the tone of the gauge');
        self::assertSame([self::nb('19 %') . ' (info)', '190', '810'], [$cards['commands'][2]['Hit rate'], $cards['commands'][2]['Hits'], $cards['commands'][2]['Misses']], 'its Info check is not a warning');
        self::assertSame('2 [Warning]', $cards['connections'][2]['Refused connections']);
        self::assertSame('err [Critical]', $cards['persistence'][2]['Status']);
        self::assertSame(['on {ok}', 'err [Critical]', self::nb('51 KB')], [$cards['persistence'][2]['State'], $cards['persistence'][2]['Last rewrite'], $cards['persistence'][2]['File size']]);
    }

    public function testUnderAnEvictionPolicyAFullMemoryIsNotJudged(): void
    {
        $snapshot = self::snapshot(self::data(['memory' => ['used' => 2_126_008_812, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'allkeys-lru']]));

        $cards = self::cards(self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(self::nb('99 %') . ' (info, ' . self::nb('2 GB / 2 GB') . ')', $cards['memory'][2]['Memory usage'], 'a full cache that evicts is in its usual state');
    }

    public function testUnderAVolatilePolicyAFullMemoryIsJudgedWhenNoKeyCanExpire(): void
    {
        $memory = ['used' => 2_126_008_812, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'volatile-lru'];
        $expiring = self::snapshot(self::data(['memory' => $memory]));
        $noExpiry = self::snapshot(self::data(['memory' => $memory, 'databases' => ['db0' => ['expires' => '0']]]));
        $halfFull = self::snapshot(self::data(['memory' => ['used' => 1_073_741_824] + $memory, 'databases' => ['db0' => ['expires' => '0']]]));

        $memoryOf = static fn(ComponentSnapshot $snapshot): string => self::cards(self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW))['memory'][2]['Memory usage'];

        self::assertSame(self::nb('99 %') . ' (bad, Full, ' . self::nb('2 GB / 2 GB') . ')', $memoryOf($noExpiry));
        self::assertSame(self::nb('50 %') . ' (ok, Healthy, ' . self::nb('1 GB / 2 GB') . ')', $memoryOf($halfFull));
        self::assertSame(self::nb('99 %') . ' (info, ' . self::nb('2 GB / 2 GB') . ')', $memoryOf($expiring), 'the keys with an expiry are evicted');
    }

    public function testGaugesLeftOutOfTheChecksAreNotSaidToBeFine(): void
    {
        $data = self::data(['memory' => ['used' => 1_073_741_824, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction']]);
        $snapshot = self::snapshot($data, Snapshots::delta(self::PREVIOUS, $data));
        $detail = new RedisDetail(new StackChecks(['redis.memory', 'redis.hit_rate', 'redis.rejected_connections'], false, new MockClock('@' . Snapshots::NOW)));

        $cards = self::cards($detail->sections(self::server($snapshot), [], Snapshots::NOW));

        self::assertSame(self::nb('50 %') . ' (info, ' . self::nb('1 GB / 2 GB') . ')', $cards['memory'][2]['Memory usage']);
        self::assertStringEndsWith('(info) ¦ Peak ' . self::nb('1.5 GB'), $cards['memory'][2]['Memory']);
        self::assertSame(self::nb('95.2 %') . ' (info)', $cards['commands'][2]['Hit rate']);
        self::assertSame('0', $cards['connections'][2]['Refused connections']);
    }

    public function testTheFigureOfTheMemoryIsTheOneOfItsSentence(): void
    {
        $data = self::data(['memory' => ['used' => 2_000_000_000, 'max_memory' => self::LIMIT, 'max_memory_policy' => 'noeviction']]);
        $snapshot = self::snapshot($data);
        $findings = self::findings($snapshot);
        $sentences = array_column(array_map(static fn(Finding $finding): array => [$finding->id, $finding->sentence], $findings), 1, 0);

        $memory = self::detailCards(self::detail()->sections(self::server($snapshot), $findings, Snapshots::NOW))[4]->zones[0]->parts[0];

        self::assertInstanceOf(Gauge::class, $memory);
        self::assertStringContainsString(' ' . $memory->value . ' ', $sentences['redis.memory']);
        self::assertStringContainsString('(' . str_replace(self::NBSP . '/' . self::NBSP, ' of ', (string) $memory->detail) . ')', $sentences['redis.memory']);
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

        $persistence = self::cards(self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW))['persistence'][2];

        self::assertSame(['in progress', 'in progress'], [$persistence['Status'], $persistence['Last rewrite']]);
    }

    public function testAnEmptyServerHasNoKeys(): void
    {
        $sections = self::detail()->sections(self::server(self::snapshot(self::data(['databases' => null]))), [], Snapshots::NOW);

        self::assertSame(\array_slice(self::ROWS, 0, -1), self::titles($sections));
    }

    public function testTheCardsWaitForTheirCollector(): void
    {
        $snapshot = Snapshots::of(Component::Redis, [], ['redis' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures']], self::describe(self::detail()->sections(self::server($snapshot), [], Snapshots::NOW)));
        self::assertSame([], self::detail()->sections(self::server($snapshot), [], Snapshots::NOW, false));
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

        self::assertSame([], self::detail()->sections(self::server($dead), [], Snapshots::NOW), 'its check tells why');

        $sections = self::detail()->sections(self::server($read), [], Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertSame([], self::ages($sections));
        self::assertSame(
            [['redis.failed', 'Critical', 'Redis cannot be reached', $reason]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], array_values(array_filter(self::findings($read), static fn(Finding $finding): bool => $finding->id === 'redis.failed'))),
        );
        self::assertSame([], self::detail()->sections(new InstanceState('main', null, 'The DSN of this connection cannot be read.', null), [], Snapshots::NOW));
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

        $html = self::render(self::detail()->sections(self::server($snapshot), self::findings($snapshot), Snapshots::NOW));

        foreach (['<script>', '<b>mode', '<u>policy', '<em>err', '<i>role', '<s>8'] as $raw) {
            self::assertStringNotContainsString($raw, $html);
        }
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;mode&lt;/b&gt;', $html);
        self::assertStringContainsString('&lt;u&gt;policy&lt;/u&gt;', $html);
        self::assertStringContainsString('&lt;em&gt;err&lt;/em&gt;', $html);
        self::assertStringContainsString('&lt;i&gt;role&lt;/i&gt;', $html);
        self::assertStringContainsString('<code class="jm-code">&lt;script&gt;alert(1)&lt;/script&gt;</code>', $html, 'the name of a database, in the table of the keys');
    }

    /**
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     *
     * @return list<string> the rows of the table of the keys, their cells side by side
     */
    private static function keys(array $sections): array
    {
        return self::describe(array_values(array_filter($sections, static fn(FigureBox|Notice|Table|DetailRow $section): bool => $section instanceof Table)))[0][2];
    }

    /**
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     */
    private static function bar(array $sections): ShareBar
    {
        $bar = self::detailCards($sections)[4]->zones[1]->parts[0];

        self::assertInstanceOf(ShareBar::class, $bar);

        return $bar;
    }

    /**
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     */
    private static function render(array $sections): string
    {
        $blocks = array_map(static fn(FigureBox|Notice|Table|DetailRow $section): Block => match (true) {
            $section instanceof DetailRow => Block::detailRow($section),
            $section instanceof Table => Block::table($section),
            $section instanceof Notice => Block::notice($section),
            default => Block::figureBoxes([$section]),
        }, $sections);

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 4) . '/templates', 'Jmonitor');
        $twig = new Environment($loader, ['autoescape' => false, 'strict_variables' => true]);
        $twig->addExtension(new JmonitorExtension());

        return implode('', array_map(
            static fn(Block $block): string => $twig->render('@Jmonitor/dashboard/block/' . $block->type . '.html.twig', ['block' => $block, 'in_modal' => false]),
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

    private static function detail(): RedisDetail
    {
        return new RedisDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }

    private static function server(ComponentSnapshot $snapshot): InstanceState
    {
        return new InstanceState('cache', null, null, $snapshot, new Server('cache:6379', 'cache:6379'));
    }
}
