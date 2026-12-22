<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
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

    /** The directives of the main and events contexts: no server block can set them. */
    private const WHOLE_SERVER = ['worker_processes', 'worker_connections'];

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
        $settings = Sections::of($snapshot, 'nginx.config', $now, $reading, static fn(): array => [self::identity($nginx, $snapshot, $now), self::config($nginx)]);
        $identity = array_slice($settings, 0, 1);

        return [
            ...$identity,
            ...Sections::of($snapshot, 'nginx', $now, $reading, fn(): array => [$this->status($nginx, $snapshot, $findings)]),
            ...array_slice($settings, 1),
        ];
    }

    public static function connections(NginxReading $nginx): ?string
    {
        if ($nginx->active === null) {
            return null;
        }

        return $nginx->maxConnections === null ? (string) $nginx->active : Sections::fraction($nginx->active, $nginx->maxConnections);
    }

    private static function identity(NginxReading $nginx, ComponentSnapshot $snapshot, int $now): DetailRow
    {
        $dates = EndOfLife::dates($snapshot->data('eol.nginx'), $nginx->version);
        $support = Sections::support($nginx->support, $dates, $now);
        $supported = Sections::supportFigures($dates, $now);

        return new DetailRow([
            new DetailCard(
                DetailCard::VERSION,
                'Version',
                [new DetailZone([new BigValue('Version', Sections::value($nginx->version)), ...($supported === [] ? [] : [new FigureList($supported)])])],
                badges: $support === null ? [] : [new ValueBadge($support->text, $support->tone)],
            ),
            new DetailCard('max-connections', 'Max connections', [new DetailZone([new BigValue(
                'Max connections',
                $nginx->maxConnections === null ? Sections::MISSING : Figures::count($nginx->maxConnections),
                $nginx->workerProcesses === null || $nginx->workerConnections === null ? null : $nginx->workerProcesses . ' × ' . Figures::count($nginx->workerConnections),
                hint: 'worker_processes × worker_connections',
            )])]),
        ]);
    }

    /**
     * The settings read in the configuration, or why there is none.
     */
    private static function config(NginxReading $nginx): DetailRow|Notice
    {
        if ($nginx->configPath === null) {
            return new Notice('info', 'The Nginx settings could not be read', 'The "nginx" command gave no configuration: it is not installed where PHP runs, or "nginx -T" needs more rights than PHP has.');
        }

        $setting = static fn(string $name, ?string $value, bool $path = false): Figure => new Figure($name, Sections::value($value), self::unwritten($nginx, $name), setting: true, path: $path);

        return new DetailRow([new DetailCard('config', 'Config', [
            new DetailZone([
                new FigureList([
                    new Figure('File', $nginx->configPath, path: true),
                    $setting('user', $nginx->user),
                    $setting('worker_processes', $nginx->workerProcesses),
                    $setting('worker_connections', $nginx->workerConnections === null ? null : Figures::count($nginx->workerConnections)),
                ], 'Process'),
                new FigureList([
                    $setting('access_log', $nginx->accessLog, true),
                    $setting('error_log', $nginx->errorLog, true),
                    new Figure('Log level', Sections::value($nginx->errorLogLevel)),
                ], 'Logs'),
            ]),
            new DetailZone([
                new FigureList([
                    self::onOff($nginx, 'sendfile', $nginx->sendfile, true),
                    self::onOff($nginx, 'tcp_nopush', $nginx->tcpNopush, null),
                    self::onOff($nginx, 'tcp_nodelay', $nginx->tcpNodelay, true),
                    $setting('keepalive_timeout', $nginx->keepaliveTimeout === null ? null : Sections::unbroken($nginx->keepaliveTimeout . ' s')),
                    self::onOff($nginx, 'gzip', $nginx->gzip, true),
                    self::onOff($nginx, 'server_tokens', $nginx->serverTokens, false),
                ], 'HTTP'),
                new FigureList([
                    $setting('ssl_protocols', $nginx->sslProtocols),
                    self::onOff($nginx, 'ssl_prefer_server_ciphers', $nginx->sslPreferServerCiphers, null),
                ], 'TLS'),
            ]),
        ])]);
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
                    new Figure('Waiting', $count($nginx->waiting), $nginx->waiting === null ? null : 'idle keep-alive connections'),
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
     * A setting written "on" or "off", in a badge that tells whether it is the advised one, or in a plain badge when
     * neither is advised.
     */
    private static function onOff(NginxReading $nginx, string $name, ?string $value, ?bool $advisedOn): Figure
    {
        $on = match ($value) {
            'on' => true,
            'off' => false,
            default => null,
        };

        return new Figure($name, Sections::value($value), self::unwritten($nginx, $name), setting: true, badge: match (true) {
            $on === null => null,
            $advisedOn === null => 'neutral',
            default => $on === $advisedOn ? 'ok' : 'warn',
        });
    }

    /**
     * Why the value is the default of Nginx. Only the directives outside the server blocks are read: one that is
     * not set in the http block may still be set for a site.
     */
    private static function unwritten(NginxReading $nginx, string $directive): ?string
    {
        return match (true) {
            !$nginx->isDefault($directive) => null,
            in_array($directive, self::WHOLE_SERVER, true) => 'not set: the default of Nginx',
            default => 'not set in the http block: the default of Nginx',
        };
    }
}
