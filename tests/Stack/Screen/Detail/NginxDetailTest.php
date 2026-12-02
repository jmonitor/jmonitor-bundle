<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\NginxDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;

final class NginxDetailTest extends TestCase
{
    use DescribesSections;

    public function testNginxShowsItsConnectionsTrafficAndSettings(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, [
            'nginx' => WebServerPayloads::nginxStatus(),
            'nginx.config' => WebServerPayloads::nginxConfig(),
            'eol.nginx' => WebServerPayloads::cycles(),
        ]);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([
            ['box', 'Usage', ['Connections' => self::nb('12 / 3072')]],
            ['box', 'Connections', ['Reading' => '1', 'Writing' => '3', 'Waiting' => '8', 'Refused' => '0']],
            ['box', 'Traffic', ['Requests' => '—', 'Requests per connection' => '2.2']],
            ['box', 'Settings', [
                'worker_processes' => 'auto (4 CPUs)',
                'worker_connections' => '768',
                'keepalive_timeout' => self::nb('65 s'),
                'gzip' => 'on',
                'server_tokens' => 'off',
                'ssl_protocols' => 'TLSv1.2 TLSv1.3',
                'Configuration file' => '/etc/nginx/nginx.conf',
            ]],
        ], self::describe($blocks));

        $hints = self::hints($blocks);
        self::assertSame(self::nb('0.3 %'), $hints['Usage / Connections']);
        self::assertSame('since Nginx started', $hints['Connections / Refused']);
        self::assertSame('at the next refresh', $hints['Traffic / Requests']);
        self::assertSame(
            ['Settings / worker_processes', 'Settings / worker_connections', 'Settings / keepalive_timeout', 'Settings / gzip', 'Settings / server_tokens', 'Settings / ssl_protocols'],
            self::settings($blocks),
        );
        self::assertContains('nginx.end_of_life', array_map(static fn(Finding $finding): string => $finding->id, self::findings($snapshot)), 'the end of life is left to its check');
        self::assertSame('since Nginx started', $hints['Traffic / Requests per connection']);
    }

    public function testTheConnectionsShowTheirCountAgainstTheLimitAndDrawTheirShare(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()]);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Connections' => self::nb('12 / 3072')], self::describe($blocks)[0][2]);
        self::assertSame(['Usage / Connections'], array_keys(self::shares($blocks)));
        self::assertEqualsWithDelta(0.39, self::shares($blocks)['Usage / Connections'], 0.01);
    }

    public function testRefusalsBetweenTheLastSamplesAreWhatItsCheckJudges(): void
    {
        $status = WebServerPayloads::nginxStatus(18_460, 18_455, 41_260);
        $delta = Snapshots::delta(WebServerPayloads::nginxStatus(), $status);
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => $status, 'nginx.config' => WebServerPayloads::nginxConfig()], deltas: ['nginx' => $delta]);
        $findings = self::findings($snapshot);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame('5 [Warning]', self::describe($blocks)[1][2]['Refused']);
        self::assertSame('over the last ' . self::nb('60 s'), self::hints($blocks)['Connections / Refused']);
        self::assertSame(
            'Nginx refused 5 connections over the last ' . self::nb('60 s'),
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'nginx.refused'))[0]->sentence,
        );
        self::assertSame(['Requests' => self::nb('1.0 req/s'), 'Requests per connection' => '12.0'], self::describe($blocks)[2][2]);
        self::assertSame('over the last ' . self::nb('60 s'), self::hints($blocks)['Traffic / Requests per connection']);

        $earlier = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(18_460, 18_455)]);

        self::assertSame('5 [Info]', self::describe((new NginxDetail())->sections(self::instance($earlier), self::findings($earlier), Snapshots::NOW))[1][2]['Refused']);
    }

    public function testAShareAndItsCheckShowTheSameFigure(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(active: 2_766), 'nginx.config' => WebServerPayloads::nginxConfig()]);
        $findings = self::findings($snapshot);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['Connections' => self::nb('2766 / 3072') . ' [Warning]'], self::describe($blocks)[0][2]);
        self::assertSame(self::nb('90 %'), self::hints($blocks)['Usage / Connections']);
        self::assertSame(
            'Nginx holds ' . self::nb('90 %') . ' of its connections (2766 of 3072)',
            array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->id === 'nginx.connections'))[0]->sentence,
        );
    }

    public function testWithoutConfigurationTheSettingsSayWhy(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, [
            'nginx' => WebServerPayloads::nginxStatus(),
            'nginx.config' => WebServerPayloads::nginxConfigWithoutSettings(),
            'eol.nginx' => WebServerPayloads::cycles(),
        ]);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['box', 'Usage', ['Connections' => '12']], self::describe($blocks)[0]);
        self::assertSame('connection limit unknown', self::hints($blocks)['Usage / Connections']);
        self::assertSame([], self::shares($blocks), 'no bar without a limit');
        self::assertSame([['notice', 'info', 'The Nginx settings could not be read', 'The "nginx" command gave no configuration: it is not installed where PHP runs, or "nginx -T" needs more rights than PHP has.']], array_slice(self::describe($blocks), 3), 'a box left without a figure is not rendered');
    }

    public function testSettingsThatCouldNotBeReadLeaveTheirReasonToTheirCheck(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus()], ['nginx.config' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['box', 'Usage', ['Connections' => '12']], self::describe($blocks)[0]);
        self::assertSame(['Usage', 'Connections', 'Traffic'], self::titles($blocks), 'neither box nor notice');
        self::assertSame(
            [['nginx.config.failed', 'Info', 'The Nginx settings could not be read', Snapshots::FAILURE]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $findings),
        );
    }

    public function testAStatusPageThatCouldNotBeReadLeavesTheSettings(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx.config' => WebServerPayloads::nginxConfig()], ['nginx' => ResultState::Failed]);

        self::assertSame(['Settings'], self::titles((new NginxDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)));
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, [], ['nginx' => ResultState::Pending, 'nginx.config' => ResultState::Pending, 'eol.nginx' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures'], ['reading', 'More figures']], self::describe((new NginxDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)), 'one per collector: the screen keeps a single one');
        self::assertSame([], (new NginxDetail())->sections(self::instance($snapshot), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedMainValueLeavesItsAgeToTheHeadOfThePage(): void
    {
        $snapshot = Snapshots::of(Component::Nginx, ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()], ['nginx' => ResultState::Stale]);

        $blocks = (new NginxDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Usage', 'Connections', 'Traffic', 'Settings'], self::titles($blocks));
        self::assertSame([], self::ages($blocks));
    }

    public function testOutdatedSettingsSayTheirAgeOnTheirBoxAndWhyTheyCouldNotBeReadAgain(): void
    {
        $payloads = ['nginx' => WebServerPayloads::nginxStatus(), 'nginx.config' => WebServerPayloads::nginxConfig()];
        $outdated = Snapshots::of(Component::Nginx, $payloads, ['nginx.config' => ResultState::Stale]);

        self::assertSame(['Settings' => ['read ' . self::nb('1 h') . ' ago', null, null]], self::ages((new NginxDetail())->sections(self::instance($outdated), [], Snapshots::NOW)));

        $failed = new ComponentSnapshot(Component::Nginx, [
            ...$outdated->results,
            'nginx.config' => new CollectorResult('nginx.config', WebServerPayloads::nginxConfig(), ResultState::Stale, 'nginx -T timed out', Snapshots::NOW - 720, expiresAt: Snapshots::NOW + 30),
        ]);
        $blocks = (new NginxDetail())->sections(self::instance($failed), [], Snapshots::NOW);

        self::assertSame(
            ['Settings' => ['read ' . self::nb('12 min') . ' ago', 'warn', 'Could not be read again: nginx -T timed out (next try in ' . self::nb('30 s') . ')']],
            self::ages($blocks),
        );
        self::assertSame(['Usage', 'Connections', 'Traffic', 'Settings'], self::titles($blocks), 'no notice tells it twice');

        $unscheduled = new ComponentSnapshot(Component::Nginx, [
            ...$outdated->results,
            'nginx.config' => new CollectorResult('nginx.config', WebServerPayloads::nginxConfig(), ResultState::Stale, 'nginx -T timed out'),
        ]);

        self::assertSame(
            ['Settings' => ['read earlier', 'warn', 'Could not be read again: nginx -T timed out']],
            self::ages((new NginxDetail())->sections(self::instance($unscheduled), [], Snapshots::NOW)),
        );
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            (new NginxDetail())->sections(self::instance(Snapshots::of(Component::Nginx, ['nginx' => [], 'nginx.config' => []])), [], Snapshots::NOW),
            (new NginxDetail())->sections(self::instance(Snapshots::of(Component::Nginx, [
                'nginx' => ['status' => ['active' => 'many', 'accepts' => [1], 'reading' => null]],
                'nginx.config' => ['version' => ['1.26'], 'cpu_count' => 'four', 'config' => ['worker_processes' => 'auto', 'worker_connections' => 'lots', 'config_path' => '/etc/nginx/nginx.conf', 'gzip' => ['on']]],
                'eol.nginx' => ['cycles' => 'soon'],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            ['box', 'Usage', ['Connections' => '—']],
            ['box', 'Connections', ['Reading' => '—', 'Writing' => '—', 'Waiting' => '—', 'Refused' => '—']],
            ['box', 'Traffic', ['Requests' => '—', 'Requests per connection' => '—']],
            ['notice', 'info', 'The Nginx settings could not be read', 'The "nginx" command gave no configuration: it is not installed where PHP runs, or "nginx -T" needs more rights than PHP has.'],
        ], self::describe($empty));
        self::assertSame([
            ['box', 'Usage', ['Connections' => '—']],
            ['box', 'Connections', ['Reading' => '—', 'Writing' => '—', 'Waiting' => '—', 'Refused' => '—']],
            ['box', 'Traffic', ['Requests' => '—', 'Requests per connection' => '—']],
            ['box', 'Settings', [
                'worker_processes' => 'auto',
                'worker_connections' => '—',
                'keepalive_timeout' => '—',
                'gzip' => '—',
                'server_tokens' => '—',
                'ssl_protocols' => '—',
                'Configuration file' => '/etc/nginx/nginx.conf',
            ]],
        ], self::describe($odd));
    }
}
