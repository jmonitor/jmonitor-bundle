<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Reading\NginxReading;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\NginxDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class NginxDetailTest extends TestCase
{
    use DescribesSections;

    private const ROWS = ['cards: version, max-connections', 'cards: connections', 'cards: config'];
    private const UNWRITTEN = 'not set: the default of Nginx';
    private const UNWRITTEN_IN_HTTP = 'not set in the http block: the default of Nginx';
    private const NO_SETTINGS = ['notice', 'info', 'The Nginx settings could not be read', 'The "nginx" command gave no configuration: it is not installed where PHP runs, or "nginx -T" needs more rights than PHP has.'];

    public function testNginxShowsItsVersionSettingsAndConnections(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, [
            'nginx' => WebServerPayloads::nginxStatus(),
            'nginx.config' => WebServerPayloads::nginxConfig(),
            'eol.nginx' => WebServerPayloads::cycles(),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertSame([
            DetailCard::VERSION => ['Version', ['End of life {bad}'], ['Version' => '1.26.2', 'Active support' => 'ended 23 Apr 2025', 'Security fixes' => 'ended 23 Apr 2025']],
            'max-connections' => ['Max connections', [], ['Max connections' => '3,072 (auto (4 CPUs) × 768)']],
            'connections' => ['Connections', [], [
                'Active connections' => self::nb('0.3 %') . ' (ok, Available capacity, ' . self::nb('12 / 3,072') . ')',
                'Reading' => '1',
                'Writing' => '3',
                'Waiting' => '8',
                'Requests per second' => '—',
                'Requests per connection' => '2.2',
                'Recently refused' => '—',
                'Refused connections' => '0 {ok}',
                'Accepted' => '18,450',
                'Handled' => '18,450',
                'Requests' => '41,200',
            ]],
            'config' => ['Config', [], [
                'File' => '/etc/nginx/nginx.conf',
                'user' => 'www-data',
                'worker_processes' => 'auto (4 CPUs)',
                'worker_connections' => '768',
                'access_log' => '/var/log/nginx/access.log',
                'error_log' => '/var/log/nginx/error.log',
                'Log level' => 'warn',
                'sendfile' => 'on {ok}',
                'tcp_nopush' => 'on {neutral}',
                'tcp_nodelay' => 'on {ok}',
                'keepalive_timeout' => self::nb('65 s'),
                'gzip' => 'on {ok}',
                'server_tokens' => 'off {ok}',
                'ssl_protocols' => 'TLSv1.2 TLSv1.3',
                'ssl_prefer_server_ciphers' => 'off {neutral}',
            ]],
        ], self::cards($sections));

        $hints = self::cardHints($sections);
        self::assertSame([self::UNWRITTEN_IN_HTTP, null], [$hints['config / tcp_nodelay'], $hints['config / tcp_nopush']], 'only tcp_nodelay is not written');
        self::assertSame('idle keep-alive connections', $hints['connections / Waiting']);
        self::assertSame('worker_processes × worker_connections', $hints['max-connections / Max connections']);
        self::assertSame('at the next refresh', $hints['connections / Requests per second']);
        self::assertSame('since Nginx started', $hints['connections / Requests per connection']);
        self::assertContains('nginx.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, self::findings($snapshot)), 'the end of life is left to its check');
    }

    public function testADirectiveTheConfigurationDoesNotWriteShowsTheDefaultOfNginxAndIsJudgedAsOneWritten(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxStockConfig()]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertSame([
            'File' => '/etc/nginx/nginx.conf',
            'user' => 'nginx',
            'worker_processes' => 'auto (4 CPUs)',
            'worker_connections' => '1,024',
            'access_log' => '/var/log/nginx/access.log',
            'error_log' => '/var/log/nginx/error.log',
            'Log level' => 'notice',
            'sendfile' => 'on {ok}',
            'tcp_nopush' => 'off {neutral}',
            'tcp_nodelay' => 'on {ok}',
            'keepalive_timeout' => self::nb('65 s'),
            'gzip' => 'off {warn}',
            'server_tokens' => 'on {warn}',
            'ssl_protocols' => 'TLSv1 TLSv1.1 TLSv1.2 TLSv1.3',
            'ssl_prefer_server_ciphers' => 'off {neutral}',
        ], self::cards($sections)['config'][2]);
        self::assertSame(
            ['config / tcp_nopush', 'config / tcp_nodelay', 'config / gzip', 'config / server_tokens', 'config / ssl_protocols', 'config / ssl_prefer_server_ciphers'],
            array_keys(array_filter(self::cardHints($sections), static fn(?string $hint): bool => $hint === self::UNWRITTEN_IN_HTTP)),
            'a server block may still set them: the hint only says where they are not',
        );
        self::assertNotContains(self::UNWRITTEN, self::cardHints($sections), 'worker_processes and worker_connections are written');
        self::assertSame(self::nb('12 / 4,096'), NginxDetail::connections(NginxReading::of($snapshot, new \DateTimeImmutable('@' . Snapshots::NOW))));
    }

    public function testWithoutWorkerDirectivesTheLimitIsTheOneOfTheDefaults(): void
    {
        $config = WebServerPayloads::nginxConfigWithoutSettings();
        $config['config']['config_path'] = '/etc/nginx/nginx.conf';
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => $config]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['Max connections' => '512 (1 × 512)'], self::cards($sections)['max-connections'][2]);
        self::assertSame(self::nb('2.3 %') . ' (ok, Available capacity, ' . self::nb('12 / 512') . ')', self::cards($sections)['connections'][2]['Active connections']);
        self::assertSame([self::UNWRITTEN, self::UNWRITTEN], [self::cardHints($sections)['config / worker_processes'], self::cardHints($sections)['config / worker_connections']], 'no server block can set them');
        self::assertSame(self::UNWRITTEN_IN_HTTP, self::cardHints($sections)['config / gzip']);
        self::assertSame(['—', '—', '—', '—'], array_map(static fn(string $label): string => self::cards($sections)['config'][2][$label], ['user', 'access_log', 'error_log', 'Log level']));
    }

    public function testRefusalsCarryTheTagOfTheirCheck(): void
    {
        $status = WebServerPayloads::nginxStatus(18_460, 18_455, 41_260);
        $delta = Snapshots::delta(WebServerPayloads::nginxStatus(), $status);
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => $status, 'nginx.config' => WebServerPayloads::nginxConfig()], deltas: ['nginx' => $delta]);
        $findings = self::findings($snapshot);

        $connections = self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['connections'][2];

        self::assertSame(['5 [Warning]', '5'], [$connections['Recently refused'], $connections['Refused connections']]);
        self::assertSame('over the last ' . self::nb('60 s'), self::cardHints(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['connections / Recently refused']);
        self::assertSame([self::nb('1.0 req/s'), '12.0'], [$connections['Requests per second'], $connections['Requests per connection']]);
        self::assertSame(
            'Nginx refused 5 connections over the last ' . self::nb('60 s'),
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'nginx.refused'))[0]->sentence,
        );

        $earlier = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(18_460, 18_455)]);

        self::assertSame('5 [Info]', self::cards(self::detail()->sections(self::instance($earlier), self::findings($earlier), Snapshots::NOW))['connections'][2]['Refused connections']);
    }

    public function testRefusalsLeftOutOfTheChecksAreNotSaidToBeFine(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()]);
        $detail = new NginxDetail(new StackChecks(['nginx.refused'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame('0', self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW))['connections'][2]['Refused connections']);
    }

    public function testAShareAndItsCheckShowTheSameFigure(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(active: 2_766), 'nginx.config' => WebServerPayloads::nginxConfig()]);
        $findings = self::findings($snapshot);

        $connections = self::cards(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW))['connections'][2];

        self::assertSame(self::nb('90 %') . ' (warn, High load, ' . self::nb('2,766 / 3,072') . ')', $connections['Active connections']);
        self::assertSame(
            'Nginx holds ' . self::nb('90 %') . ' of its connections (2,766 of 3,072)',
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'nginx.connections'))[0]->sentence,
        );
    }

    public function testAGaugeLeftOutOfTheChecksIsNotSaidToBeFine(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()]);
        $detail = new NginxDetail(new StackChecks(['nginx.connections'], false, new MockClock('@' . Snapshots::NOW)));

        self::assertSame(self::nb('0.3 %') . ' (info, ' . self::nb('12 / 3,072') . ')', self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW))['connections'][2]['Active connections']);
    }

    public function testWithoutConfigurationTheSettingsSayWhy(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, [
            'nginx' => WebServerPayloads::nginxStatus(),
            'nginx.config' => WebServerPayloads::nginxConfigWithoutSettings(),
            'eol.nginx' => WebServerPayloads::cycles(),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['cards: version, max-connections', 'cards: connections', 'notice: The Nginx settings could not be read'], self::titles($sections), 'the notice stands where the settings would');
        self::assertSame([self::NO_SETTINGS], self::describe([$sections[2]]));
        self::assertSame(['Max connections' => '—'], self::cards($sections)['max-connections'][2]);
        self::assertSame('— (info, 12)', self::cards($sections)['connections'][2]['Active connections']);
        self::assertSame('connection limit unknown', self::cardHints($sections)['connections / Active connections']);
    }

    public function testSettingsThatCouldNotBeReadLeaveTheirReasonToTheirCheck(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus()], ['nginx.config' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        self::assertSame(['cards: connections'], self::titles(self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW)), 'neither card nor notice');
        self::assertSame(
            [['nginx.config.failed', 'Info', 'The Nginx settings could not be read', Snapshots::FAILURE]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $findings),
        );
    }

    public function testAStatusPageThatCouldNotBeReadLeavesTheSettings(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx.config' => WebServerPayloads::nginxConfig()], ['nginx' => ResultState::Failed]);

        self::assertSame([self::ROWS[0], self::ROWS[2]], self::titles(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)));
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, [], ['nginx' => ResultState::Pending, 'nginx.config' => ResultState::Pending, 'eol.nginx' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures'], ['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)), 'one per collector: the screen keeps a single one');
        self::assertSame([], self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()], ['nginx' => ResultState::Stale]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(self::ROWS, self::titles($sections));
        self::assertSame([], self::ages($sections));
    }

    public function testOutdatedSettingsSayTheirAgeOnTheirCardsAndWhyTheyCouldNotBeReadAgain(): void
    {
        $payloads = ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()];
        $outdated = Snapshots::of(Component::Nginx, $payloads, ['nginx.config' => ResultState::Stale]);
        $age = ['read ' . self::nb('1 h') . ' ago', null, null];

        self::assertSame(
            [DetailCard::VERSION => $age, 'max-connections' => $age, 'config' => $age],
            self::ages(self::detail()->sections(self::instance($outdated), [], Snapshots::NOW)),
        );

        $failed = new ComponentSnapshot(Component::Nginx, [
            ...$outdated->results,
            'nginx.config' => new CollectorResult('nginx.config', WebServerPayloads::nginxConfig(), ResultState::Stale, 'nginx -T timed out', Snapshots::NOW - 720, expiresAt: Snapshots::NOW + 30),
        ]);
        $sections = self::detail()->sections(self::instance($failed), [], Snapshots::NOW);

        self::assertSame(
            ['read ' . self::nb('12 min') . ' ago', 'warn', 'Could not be read again: nginx -T timed out (next try in ' . self::nb('30 s') . ')'],
            self::ages($sections)['config'],
        );
        self::assertSame(self::ROWS, self::titles($sections), 'no notice tells it twice');
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::Nginx, ['nginx' => [], 'nginx.config' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::Nginx, [
                'nginx' => ['status' => ['active' => 'many', 'accepts' => [1], 'reading' => null]],
                'nginx.config' => ['version' => ['1.26'], 'cpu_count' => 'four', 'config' => ['worker_processes' => 'auto', 'worker_connections' => 'lots', 'config_path' => '/etc/nginx/nginx.conf', 'gzip' => ['on'], 'error_log' => ['x'], 'sendfile' => 'maybe']],
                'eol.nginx' => ['cycles' => 'soon'],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame(['cards: version, max-connections', 'cards: connections', 'notice: The Nginx settings could not be read'], self::titles($empty));
        self::assertSame([
            'Active connections' => '— (info)',
            'Reading' => '—',
            'Writing' => '—',
            'Waiting' => '—',
            'Requests per second' => '—',
            'Requests per connection' => '—',
            'Recently refused' => '—',
            'Refused connections' => '—',
            'Accepted' => '—',
            'Handled' => '—',
            'Requests' => '—',
        ], self::cards($empty)['connections'][2]);
        self::assertSame(self::ROWS, self::titles($odd));
        self::assertSame([
            'File' => '/etc/nginx/nginx.conf',
            'user' => '—',
            'worker_processes' => 'auto',
            'worker_connections' => '—',
            'access_log' => '—',
            'error_log' => '—',
            'Log level' => '—',
            'sendfile' => 'maybe',
            'tcp_nopush' => 'off {neutral}',
            'tcp_nodelay' => 'on {ok}',
            'keepalive_timeout' => self::nb('75 s'),
            'gzip' => '—',
            'server_tokens' => 'on {warn}',
            'ssl_protocols' => '—',
            'ssl_prefer_server_ciphers' => 'off {neutral}',
        ], self::cards($odd)['config'][2], 'no badge for a value that is neither on nor off, no default in place of a value that cannot be read nor without a version');
    }

    private static function detail(): NginxDetail
    {
        return new NginxDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
