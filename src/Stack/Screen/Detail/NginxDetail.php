<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\NginxReading;
use Jmonitor\JmonitorBundle\Stack\Screen\Marks;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class NginxDetail implements DetailInterface
{
    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $nginx = NginxReading::of($snapshot, new \DateTimeImmutable('@' . $now));

        return [
            ...Sections::of($snapshot, 'nginx', $now, $reading, static fn(): array => self::status($nginx, $snapshot, $findings)),
            ...Sections::of($snapshot, 'nginx.config', $now, $reading, static fn(): array => [self::settings($nginx)]),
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
     * @param list<Finding> $findings
     *
     * @return list<FigureBox>
     */
    private static function status(NginxReading $nginx, ComponentSnapshot $snapshot, array $findings): array
    {
        $elapsed = $snapshot->delta('nginx')?->elapsed;
        $mark = Sections::mark($findings, 'nginx.connections');

        return [
            FigureBox::ofFigures('Usage', [
                $nginx->maxConnections === null
                    ? new Figure('Connections', Sections::value(self::count($nginx->active)), 'connection limit unknown', $mark)
                    : Sections::counted('Connections', self::connections($nginx), $nginx->connectionsPercent, $mark),
            ]),
            FigureBox::ofFigures('Connections', [
                new Figure('Reading', Sections::value(self::count($nginx->reading))),
                new Figure('Writing', Sections::value(self::count($nginx->writing))),
                new Figure('Waiting', Sections::value(self::count($nginx->waiting))),
                self::refused($nginx, $findings, $elapsed),
            ]),
            FigureBox::ofFigures('Traffic', [
                new Figure('Requests', Sections::value(Sections::rate($nginx->requestsPerSecond)), Sections::span($nginx->requestsPerSecond, $snapshot, 'nginx')),
                new Figure('Requests per connection', Sections::value(Sections::rate($nginx->requestsPerConnection)), Sections::span($nginx->requestsPerConnection, $snapshot, 'nginx')),
            ]),
        ];
    }

    /**
     * @param list<Finding> $findings
     */
    private static function refused(NginxReading $nginx, array $findings, ?int $elapsed): Figure
    {
        $finding = Sections::finding($findings, 'nginx.refused');
        $mark = $finding === null ? null : Marks::severity($finding->severity);

        if ($finding?->severity === Severity::Warning && $elapsed !== null) {
            return new Figure('Refused', Sections::value(self::count($nginx->refusedRecently)), Figures::lastSeconds($elapsed), $mark);
        }

        return new Figure('Refused', Sections::value(self::count($nginx->refused)), $nginx->refused === null ? null : 'since Nginx started', $mark);
    }

    private static function settings(NginxReading $nginx): FigureBox|Notice
    {
        if ($nginx->configPath === null) {
            return new Notice('info', 'The Nginx settings could not be read', 'The "nginx" command gave no configuration: it is not installed where PHP runs, or "nginx -T" needs more rights than PHP has.');
        }

        return FigureBox::ofFigures('Settings', [
            new Figure('worker_processes', Sections::value($nginx->workerProcesses), setting: true),
            new Figure('worker_connections', Sections::value(self::count($nginx->workerConnections)), setting: true),
            new Figure('keepalive_timeout', $nginx->keepaliveTimeout === null ? Sections::MISSING : Sections::unbroken($nginx->keepaliveTimeout . ' s'), setting: true),
            new Figure('gzip', Sections::value($nginx->gzip), setting: true),
            new Figure('server_tokens', Sections::value($nginx->serverTokens), setting: true),
            new Figure('ssl_protocols', Sections::value($nginx->sslProtocols), setting: true),
            new Figure('Configuration file', $nginx->configPath),
        ]);
    }

    private static function count(?int $count): ?string
    {
        return $count === null ? null : (string) $count;
    }
}
