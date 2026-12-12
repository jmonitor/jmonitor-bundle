<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\DatabasePayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\RedisPayloads;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class CardBuilderTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    public function testTheServerCardNamesItsSystem(): void
    {
        $card = $this->card(Snapshots::of(Component::System, ['system' => Snapshots::system()]), 'stack/system');

        self::assertSame('system', $card->id);
        self::assertSame('Server', $card->name);
        self::assertSame('Debian GNU/Linux 12 (bookworm)', $card->version);
        self::assertEquals(new Mark('ok', 'Healthy'), $card->mark);
        self::assertSame('stack/system', $card->path);
        self::assertSame(Snapshots::NOW, $card->readAt);
        self::assertFalse($card->reading);
        self::assertNull($card->reason);
        self::assertNull($this->card(Snapshots::of(Component::System, ['system' => ['os' => []]]))->version);
    }

    public function testThePhpCardTellsItsVersionAndItsVerdict(): void
    {
        $php = ['version' => '8.2.29'] + Snapshots::php();
        $card = $this->card(Snapshots::of(Component::Php, ['php' => $php, 'eol.php' => Snapshots::cycles()]), 'stack/php');

        self::assertSame('php', $card->id);
        self::assertSame('PHP', $card->name);
        self::assertSame('8.2.29', $card->version);
        self::assertEquals(new Mark('warn', 'Warning'), $card->mark);
    }

    public function testTheSymfonyCardTellsItsVersion(): void
    {
        $card = $this->card(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending]), 'stack/symfony');

        self::assertSame('symfony', $card->id);
        self::assertSame('Symfony', $card->name);
        self::assertSame('7.4.2', $card->version);
        self::assertEquals(new Mark('ok', 'Healthy'), $card->mark);
        self::assertFalse($card->reading, 'a collector other than the main one keeps nothing waiting');
    }

    /**
     * @return iterable<string, array{ResultState, bool}>
     */
    public static function mainStates(): iterable
    {
        yield 'pending' => [ResultState::Pending, true];
        yield 'busy' => [ResultState::Busy, true];
        yield 'fresh' => [ResultState::Fresh, false];
        yield 'stale' => [ResultState::Stale, false];
        yield 'failed' => [ResultState::Failed, false];
    }

    #[DataProvider('mainStates')]
    public function testACardIsReadingUntilItsMainCollectorWasRead(ResultState $state, bool $reading): void
    {
        $card = $this->card(Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['php' => $state]));

        self::assertSame($reading, $card->reading);
        self::assertSame($state === ResultState::Fresh ? Snapshots::NOW : ($state === ResultState::Stale ? Snapshots::NOW - Snapshots::STALE_AGE : null), $card->readAt);
    }

    public function testWhatWillNotBeReadForNowIsNotWaitedFor(): void
    {
        foreach ([ResultState::Pending, ResultState::Busy] as $state) {
            $card = $this->cardOf(Component::Php, new InstanceState(null, null, null, Snapshots::of(Component::Php, [], ['php' => $state])), reading: false);

            self::assertFalse($card->reading, $state->value);
        }
    }

    public function testAFailedMainCollectorGivesItsReason(): void
    {
        $card = $this->card(Snapshots::of(Component::Php, [], ['php' => ResultState::Failed]));

        self::assertSame(Snapshots::FAILURE, $card->reason);
        self::assertEquals(new Mark('unknown', 'Unknown'), $card->mark);
        self::assertFalse($card->reading);
        self::assertNull($card->version);

        $unavailable = new InstanceState(null, null, 'The FPM status page did not answer.', new ComponentSnapshot(Component::Php, [], 'The FPM status page did not answer.'));
        self::assertSame('The FPM status page did not answer.', $this->cardOf(Component::Php, $unavailable)->reason);

        $failedSnapshot = new InstanceState(null, null, null, new ComponentSnapshot(Component::Php, [], 'No collector could start.'));
        self::assertSame('No collector could start.', $this->cardOf(Component::Php, $failedSnapshot)->reason);

        $stale = Snapshots::of(Component::Php, ['php' => Snapshots::php()], ['php' => ResultState::Stale]);
        self::assertNull($this->card($stale)->reason);
    }

    public function testAnInstanceThatCarriesAReasonHasNoMentionForItsOlderMainValue(): void
    {
        $older = new ComponentSnapshot(Component::Mysql, [
            'mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Connection refused', Snapshots::NOW - 180, expiresAt: Snapshots::NOW + 60),
        ]);
        $instance = new InstanceState('main', 'shop', 'Unknown Doctrine connection "main".', $older);

        self::assertSame('Unknown Doctrine connection "main".', $this->cardOf(Component::Mysql, $instance)->reason);
        self::assertSame([], (new CardBuilder(new MockClock('@' . Snapshots::NOW)))->mentions(Component::Mysql, $instance));
        self::assertSame(['read 3' . self::NBSP . 'min ago', 'next try in 1' . self::NBSP . 'min'], (new CardBuilder(new MockClock('@' . Snapshots::NOW)))->mentions(Component::Mysql, new InstanceState('main', 'shop', null, $older)));
    }

    public function testTheAddressOfAServerIsToldApartFromTheAgeAndOnlyWhenItIsNotTheNameOfTheInstance(): void
    {
        $older = new ComponentSnapshot(Component::Mysql, [
            'mysql' => new CollectorResult('mysql', DatabasePayloads::mysqlStatus(), ResultState::Stale, 'Connection refused', Snapshots::NOW - 180, expiresAt: Snapshots::NOW + 60),
        ]);
        $builder = new CardBuilder(new MockClock('@' . Snapshots::NOW));
        $remote = new InstanceState('main', 'shop', null, $older, server: new Server('db.internal:3306', 'db.internal:3306'));

        self::assertSame('db.internal:3306', CardBuilder::address($remote));
        self::assertSame(['read 3' . self::NBSP . 'min ago', 'next try in 1' . self::NBSP . 'min'], $builder->mentions(Component::Mysql, $remote), 'the address is not a mention');
        self::assertNull(CardBuilder::address(new InstanceState('db.internal:3306', 'db.internal:3306', null, $older, server: new Server('db.internal:3306', 'db.internal:3306'))));
        self::assertNull(CardBuilder::address(new InstanceState('main', 'shop', null, $older)));
    }

    public function testTheFrankenPhpCardTellsTheVersionReadApart(): void
    {
        $card = $this->card(Snapshots::of(Component::FrankenPhp, [
            'frankenphp' => WebServerPayloads::frankenphpClassic(),
            'frankenphp.version' => ['version' => '1.13.0'],
        ]), 'stack/frankenphp');

        self::assertSame('frankenphp', $card->id);
        self::assertSame('FrankenPHP', $card->name);
        self::assertSame('1.13.0', $card->version);
        self::assertEquals(new Mark('ok', 'Healthy'), $card->mark);
        self::assertSame('stack/frankenphp', $card->path);
        self::assertNull($card->reason);

        $queued = ['queue_depth' => 3] + WebServerPayloads::frankenphpClassic();
        $card = $this->card(Snapshots::of(Component::FrankenPhp, ['frankenphp' => $queued], ['frankenphp.version' => ResultState::Pending]));

        self::assertNull($card->version);
        self::assertEquals(new Mark('warn', 'Warning'), $card->mark);
    }

    public function testTheApacheAndNginxCardsTellTheirVersion(): void
    {
        $apache = $this->card(Snapshots::of(Component::Apache, ['apache' => WebServerPayloads::apache(), 'eol.apache-http-server' => WebServerPayloads::cycles()]), 'stack/apache');

        self::assertSame(['apache', 'Apache', '2.4.62'], [$apache->id, $apache->name, $apache->version]);
        self::assertEquals(new Mark('ok', 'Healthy'), $apache->mark);

        $nginx = $this->card(Snapshots::of(Component::Nginx, [
            'nginx' => WebServerPayloads::nginxStatus(),
            'nginx.config' => WebServerPayloads::nginxConfig(),
            'eol.nginx' => WebServerPayloads::cycles(),
        ]), 'stack/nginx');

        self::assertSame(['nginx', 'Nginx', '1.26.2'], [$nginx->id, $nginx->name, $nginx->version]);
        self::assertEquals(new Mark('bad', 'Critical'), $nginx->mark);
        self::assertNull($this->card(Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus()], ['nginx.config' => ResultState::Failed]))->version);
    }

    public function testAWebServerWithoutStatusPageStillTellsItsVersion(): void
    {
        $apache = $this->card(Snapshots::of(Component::Apache, [
            'apache.software' => ['version' => '1.26.2'],
            'eol.apache-http-server' => WebServerPayloads::cycles(),
        ], ['apache' => ResultState::Failed]), 'stack/apache');

        self::assertSame(['1.26.2', Snapshots::FAILURE], [$apache->version, $apache->reason]);

        $nginx = $this->card(Snapshots::of(Component::Nginx, [
            'nginx.config' => WebServerPayloads::nginxConfig(),
            'eol.nginx' => WebServerPayloads::cycles(),
        ], ['nginx' => ResultState::Failed]), 'stack/nginx');

        self::assertSame(['1.26.2', Snapshots::FAILURE], [$nginx->version, $nginx->reason]);
    }

    /**
     * @return iterable<string, array{Component, array<string, array<string, mixed>>, ?string}>
     */
    public static function webServers(): iterable
    {
        yield 'FrankenPHP' => [Component::FrankenPhp, ['frankenphp.version' => ['version' => '1.13.0']], '1.13.0'];
        yield 'Apache' => [Component::Apache, [], null];
        yield 'Nginx' => [Component::Nginx, ['nginx.config' => WebServerPayloads::nginxConfig()], '1.26.2'];
    }

    /**
     * @param array<string, array<string, mixed>> $others
     */
    #[DataProvider('webServers')]
    public function testACardOfAnUnreadableStatusPageGivesItsReasonAndKeepsTheVersionReadApart(Component $component, array $others, ?string $version): void
    {
        $card = $this->card(Snapshots::of($component, $others, [$component->value => ResultState::Failed]), 'stack/' . $component->value);

        self::assertSame(Snapshots::FAILURE, $card->reason);
        self::assertEquals(new Mark('unknown', 'Unknown'), $card->mark);
        self::assertSame($version, $card->version);
        self::assertFalse($card->reading);
        self::assertSame('stack/' . $component->value, $card->path);
    }

    /**
     * @param array<string, array<string, mixed>> $others
     */
    #[DataProvider('webServers')]
    public function testAWebServerCardSaysReadingUntilItsStatusPageWasRead(Component $component, array $others, ?string $version): void
    {
        $card = $this->card(Snapshots::of($component, $others, [$component->value => ResultState::Pending]));

        self::assertTrue($card->reading);
        self::assertSame($version, $card->version);
    }

    public function testAnInstanceWithAnIdIsNamedAfterIt(): void
    {
        $card = $this->cardOf(Component::Php, new InstanceState('www', null, null, Snapshots::of(Component::Php, ['php' => Snapshots::php()])));

        self::assertSame('php.www', $card->id);
        self::assertSame('PHP · www', $card->name);
    }

    public function testTheMysqlCardNamesItsProduct(): void
    {
        $variables = ['version' => '11.4.10-MariaDB-ubu2404', 'version_comment' => 'mariadb.org binary distribution'] + DatabasePayloads::mysqlVariables();
        $snapshot = Snapshots::of(Component::Mysql, [
            'mysql' => DatabasePayloads::mysqlStatus(),
            'mysql.variables' => $variables,
            'eol.mariadb' => ['cycles' => ['11.4' => ['eol' => '2029-05-29', 'support' => '2026-01-01']]],
        ]);

        $card = $this->cardOf(Component::Mysql, new InstanceState('main', 'shop', null, $snapshot, new Server('db1:3306', 'db1:3306'), 1), 'stack/mysql');

        self::assertSame('mysql.main', $card->id);
        self::assertSame('MySQL · main', $card->name);
        self::assertSame('MariaDB 11.4.10', $card->version);
        self::assertSame(['connection' => 'main'], $card->query);

        $alone = $this->cardOf(Component::Mysql, new InstanceState('main', 'shop', null, Snapshots::of(Component::Mysql, ['mysql' => DatabasePayloads::mysqlStatus()]), new Server('db1:3306', 'db1:3306')));

        self::assertNull($alone->version);
    }

    public function testAnUnreachableMysqlCardGivesTheReasonAndIsCritical(): void
    {
        $snapshot = new ComponentSnapshot(Component::Mysql, [
            'mysql' => new CollectorResult('mysql', [], ResultState::Failed, 'SQLSTATE[HY000] [2002] Connection refused', expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            'mysql.variables' => new CollectorResult('mysql.variables', DatabasePayloads::mysqlVariables(), ResultState::Stale, 'SQLSTATE[HY000] [2002] Connection refused', Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);

        $card = $this->cardOf(Component::Mysql, new InstanceState('main', 'shop', null, $snapshot, new Server('db1:3306', 'db1:3306')), 'stack/mysql');

        self::assertSame('SQLSTATE[HY000] [2002] Connection refused', $card->reason);
        self::assertEquals(new Mark('bad', 'Critical'), $card->mark);
        self::assertFalse($card->reading);
        self::assertSame('MySQL 8.4.0', $card->version);
        self::assertNull($card->readAt);
    }

    public function testADatabaseOrRedisCardWaitsForItsFirstReading(): void
    {
        $mysql = $this->cardOf(Component::Mysql, new InstanceState('main', 'shop', null, Snapshots::of(Component::Mysql, [], ['mysql' => ResultState::Pending, 'mysql.variables' => ResultState::Pending]), new Server('db1:3306', 'db1:3306')), 'stack/mysql');

        self::assertTrue($mysql->reading);
        self::assertNull($mysql->reason);
        self::assertEquals(new Mark('unknown', 'Unknown'), $mysql->mark);

        $postgresql = $this->cardOf(Component::Postgresql, new InstanceState('main', 'shop', null, Snapshots::of(Component::Postgresql, [], ['postgresql' => ResultState::Pending, 'postgresql.settings' => ResultState::Pending]), new Server('db1:5432', 'db1:5432')));
        $redis = $this->cardOf(Component::Redis, new InstanceState('main', null, null, Snapshots::of(Component::Redis, [], ['redis' => ResultState::Pending]), new Server('cache:6379', 'cache:6379')));

        self::assertSame([true, true], [$postgresql->reading, $redis->reading]);
    }

    public function testThePostgresqlCardTellsItsVersion(): void
    {
        $snapshot = Snapshots::of(Component::Postgresql, [
            'postgresql' => DatabasePayloads::postgresqlActivity(),
            'postgresql.settings' => ['server_version' => '14.15 (Debian 14.15-1.pgdg120+1)'] + DatabasePayloads::postgresqlSettings(),
            'eol.postgresql' => ['cycles' => ['14' => ['eol' => '2026-11-12', 'support' => '2025-11-12']]],
        ]);

        $card = $this->cardOf(Component::Postgresql, new InstanceState('main', 'shop', null, $snapshot, new Server('db1:5432', 'db1:5432')), 'stack/postgresql');

        self::assertSame('postgresql.main', $card->id);
        self::assertSame('PostgreSQL · main', $card->name);
        self::assertSame('PostgreSQL 14.15', $card->version);
        self::assertSame(['connection' => 'main'], $card->query);
        self::assertNull($this->cardOf(Component::Postgresql, new InstanceState('main', 'shop', null, Snapshots::of(Component::Postgresql, ['postgresql' => DatabasePayloads::postgresqlActivity()]), new Server('db1:5432', 'db1:5432')))->version);
    }

    public function testAnUnreachablePostgresqlKeepsItsVersionAndSaysWhy(): void
    {
        $reason = 'Nothing answers on db1:5432.';
        $snapshot = new ComponentSnapshot(Component::Postgresql, [
            'postgresql' => new CollectorResult('postgresql', [], ResultState::Failed, $reason, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            'postgresql.settings' => new CollectorResult('postgresql.settings', ['server_version' => '13.18'] + DatabasePayloads::postgresqlSettings(), ResultState::Stale, $reason, Snapshots::NOW - 600, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
            'eol.postgresql' => new CollectorResult('eol.postgresql', ['cycles' => ['13' => ['eol' => '2025-11-13', 'support' => '2025-11-13']]], ResultState::Fresh, collectedAt: Snapshots::NOW, expiresAt: Snapshots::NOW + 86_400),
        ]);

        $card = $this->cardOf(Component::Postgresql, new InstanceState('main', 'shop', null, $snapshot, new Server('db1:5432', 'db1:5432')), 'stack/postgresql');

        self::assertSame($reason, $card->reason);
        self::assertEquals(new Mark('bad', 'Critical'), $card->mark);
        self::assertFalse($card->reading);
        self::assertSame('PostgreSQL 13.18', $card->version);
        self::assertNull($card->readAt);

        $never = new ComponentSnapshot(Component::Postgresql, ['postgresql' => $snapshot->results['postgresql']]);
        $card = $this->cardOf(Component::Postgresql, new InstanceState('main', 'shop', null, $never, new Server('db1:5432', 'db1:5432')));

        self::assertSame($reason, $card->reason);
        self::assertNull($card->version);
    }

    public function testTheRedisCardTellsItsVersion(): void
    {
        $snapshot = Snapshots::of(Component::Redis, ['redis' => RedisPayloads::kept(), 'eol.redis' => RedisPayloads::redisCycles()]);

        $card = $this->cardOf(Component::Redis, new InstanceState('main', null, null, $snapshot, new Server('cache:6379', 'cache:6379')), 'stack/redis');

        self::assertSame('redis.main', $card->id);
        self::assertSame('Redis · main', $card->name);
        self::assertSame('Redis 7.2.4', $card->version);
        self::assertSame(['connection' => 'main'], $card->query);
    }

    public function testAFoundRedisIsNamedAfterItsAddress(): void
    {
        $card = $this->cardOf(Component::Redis, new InstanceState('cache:6379', null, null, Snapshots::of(Component::Redis, ['redis' => RedisPayloads::kept()]), new Server('cache:6379', 'cache:6379')), 'stack/redis');

        self::assertSame('Redis · cache:6379', $card->name, 'a server found takes its address as its id');
        self::assertSame(['connection' => 'cache:6379'], $card->query);
    }

    public function testAValkeyCardTellsItsOwnVersion(): void
    {
        $kept = RedisPayloads::kept();
        $kept['server']['name'] = 'valkey';
        $kept['server']['valkey_version'] = '7.2.5';
        $snapshot = Snapshots::of(Component::Redis, ['redis' => $kept, 'eol.redis' => RedisPayloads::redisCycles(), 'eol.valkey' => RedisPayloads::valkeyCycles()]);

        $card = $this->cardOf(Component::Redis, new InstanceState('main', null, null, $snapshot, new Server('cache:6379', 'cache:6379')));

        self::assertSame('Valkey 7.2.5', $card->version);
    }

    public function testAnUnreachableRedisSaysWhy(): void
    {
        $reason = 'The connection is refused, cannot be opened, or gets no answer in time.';
        $snapshot = new ComponentSnapshot(Component::Redis, [
            'redis' => new CollectorResult('redis', [], ResultState::Failed, $reason, expiresAt: Snapshots::NOW + 300, failure: FailureKind::Unreachable),
        ]);

        $card = $this->cardOf(Component::Redis, new InstanceState('main', null, null, $snapshot, new Server('cache:6379', 'cache:6379')), 'stack/redis');

        self::assertSame($reason, $card->reason);
        self::assertEquals(new Mark('bad', 'Critical'), $card->mark);
        self::assertNull($card->version);
    }

    private function card(ComponentSnapshot $snapshot, ?string $path = null): ComponentCard
    {
        return $this->cardOf($snapshot->component, new InstanceState(null, null, null, $snapshot), $path);
    }

    private function cardOf(Component $component, InstanceState $instance, ?string $path = null, bool $reading = true): ComponentCard
    {
        $clock = new MockClock('@' . Snapshots::NOW);
        $health = (new StackChecks([], false, $clock))->health(Snapshots::state([$component->value => [$instance]]));

        return (new CardBuilder($clock))->card($component, $instance, $health, $path, $reading);
    }
}
