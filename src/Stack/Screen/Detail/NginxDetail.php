<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\NginxReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class NginxDetail implements DetailInterface
{
    private const CONNECTION_WORDS = ['Available capacity', 'High load', 'Connection limit risk'];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $nginx = NginxReading::of($snapshot, new \DateTimeImmutable('@' . $now));

        return [
            ...Sections::of($snapshot, 'nginx.config', $now, $reading, static fn(): array => self::settings($nginx, $snapshot, $now)),
            ...Sections::of($snapshot, 'nginx', $now, $reading, fn(): array => [$this->status($nginx, $snapshot, $findings)]),
        ];
    }

    public static function connections(NginxReading $nginx): ?string
    {
        if ($nginx->active === null) {
            return null;
        }

        return $nginx->maxConnections === null ? (string) $nginx->active : Sections::fraction($nginx->active, $nginx->maxConnections);
    }

    /**
     * @return list<DetailRow|Notice>
     */
    private static function settings(NginxReading $nginx, ComponentSnapshot $snapshot, int $now): array
    {
        $support = Sections::support($nginx->support, EndOfLife::dates($snapshot->data('eol.nginx'), $nginx->version), $now);
        $identity = new DetailColumn([
            new DetailCard(DetailCard::VERSION, 'Nginx version', [new DetailZone([new BigValue('Version', Sections::value($nginx->version))])], badges: $support === null ? [] : [$support]),
            new DetailCard('max-connections', 'Max connections', [new DetailZone([new BigValue(
                'Max connections',
                $nginx->maxConnections === null ? Sections::MISSING : Figures::count($nginx->maxConnections),
                $nginx->workerProcesses === null || $nginx->workerConnections === null ? null : $nginx->workerProcesses . ' × ' . Figures::count($nginx->workerConnections),
                hint: 'worker_processes × worker_connections',
            )])]),
        ], 2);

        if ($nginx->configPath === null) {
            return [
                new DetailRow([$identity]),
                new Notice('info', 'The Nginx settings could not be read', 'The "nginx" command gave no configuration: it is not installed where PHP runs, or "nginx -T" needs more rights than PHP has.'),
            ];
        }

        return [new DetailRow([
            $identity,
            new DetailCard('core', 'Config: core & system', [new DetailZone([new FigureList([
                new Figure('Configuration file', $nginx->configPath),
                new Figure('user', Sections::value($nginx->user), setting: true),
                new Figure('worker_processes', Sections::value($nginx->workerProcesses), setting: true),
                new Figure('worker_connections', $nginx->workerConnections === null ? Sections::MISSING : Figures::count($nginx->workerConnections), setting: true),
                new Figure('access_log', Sections::value($nginx->accessLog), setting: true),
                new Figure('error_log', Sections::value($nginx->errorLog), setting: true),
                new Figure('Log level', Sections::value($nginx->errorLogLevel)),
            ])])], bounded: true, weight: 3),
            new DetailCard('performance', 'Config: performance & security', [new DetailZone([new FigureList([
                self::onOff('sendfile', $nginx->sendfile, true),
                self::onOff('tcp_nopush', $nginx->tcpNopush, true),
                self::onOff('tcp_nodelay', $nginx->tcpNodelay, true),
                new Figure('keepalive_timeout', $nginx->keepaliveTimeout === null ? Sections::MISSING : Sections::unbroken($nginx->keepaliveTimeout . ' s'), setting: true),
                self::onOff('gzip', $nginx->gzip, true),
                new Figure('ssl_protocols', Sections::value($nginx->sslProtocols), setting: true),
                new Figure('ssl_prefer_server_ciphers', Sections::value($nginx->sslPreferServerCiphers), setting: true),
                self::onOff('server_tokens', $nginx->serverTokens, false),
            ])])], bounded: true, weight: 3),
        ])];
    }

    /**
     * @param list<Finding> $findings
     */
    private function status(NginxReading $nginx, ComponentSnapshot $snapshot, array $findings): DetailRow
    {
        $mark = Sections::mark($findings, 'nginx.refused');
        $recent = Sections::finding($findings, 'nginx.refused')?->severity === Severity::Warning;
        $judged = $this->checks->judges('nginx.refused');
        $elapsed = $snapshot->delta('nginx')?->elapsed;
        $count = static fn(?int $count): string => $count === null ? Sections::MISSING : Figures::count($count);

        return new DetailRow([new DetailCard('connections', 'Connections', [
            new DetailZone([
                Sections::gauge(
                    'Active connections',
                    $nginx->connectionsPercent,
                    $this->checks->judges('nginx.connections'),
                    Sections::mark($findings, 'nginx.connections'),
                    self::CONNECTION_WORDS,
                    self::connections($nginx),
                    $nginx->active !== null && $nginx->maxConnections === null ? 'connection limit unknown' : null,
                ),
                new FigureList([
                    new Figure('Reading', $count($nginx->reading)),
                    new Figure('Writing', $count($nginx->writing)),
                    new Figure('Waiting', $count($nginx->waiting)),
                ]),
            ], 3),
            new DetailZone([
                new BigValue('Requests per second', Sections::value(Sections::rate($nginx->requestsPerSecond)), labelled: true, hint: Sections::span($nginx->requestsPerSecond, $snapshot, 'nginx')),
                new BigValue('Requests per connection', Sections::value(Sections::rate($nginx->requestsPerConnection)), labelled: true, hint: Sections::span($nginx->requestsPerConnection, $snapshot, 'nginx')),
            ], 2),
            new DetailZone([
                new FigureList([new Figure(
                    'Recently refused',
                    $elapsed === null ? Sections::MISSING : $count($nginx->refusedRecently),
                    $elapsed === null ? Sections::span(Rate::pending(), $snapshot, 'nginx') : Figures::lastSeconds($elapsed),
                    $recent ? $mark : null,
                    badge: !$recent && $judged && $elapsed !== null && $nginx->refusedRecently === 0 ? 'ok' : null,
                )]),
                new FigureList([
                    new Figure('Refused connections', $count($nginx->refused), mark: $recent ? null : $mark, badge: $mark === null && $judged && $nginx->refused === 0 ? 'ok' : null),
                    new Figure('Accepted', $count($nginx->accepted)),
                    new Figure('Handled', $count($nginx->handled)),
                    new Figure('Requests', $count($nginx->requests)),
                ], 'Since Nginx started'),
            ], 2),
        ])]);
    }

    /**
     * A setting written "on" or "off", in a badge that tells whether it is the advised one.
     */
    private static function onOff(string $name, ?string $value, bool $advisedOn): Figure
    {
        $on = match ($value) {
            'on' => true,
            'off' => false,
            default => null,
        };

        return new Figure($name, Sections::value($value), setting: true, badge: $on === null ? null : ($on === $advisedOn ? 'ok' : 'warn'));
    }
}
