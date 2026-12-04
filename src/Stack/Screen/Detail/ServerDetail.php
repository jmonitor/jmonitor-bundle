<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ServerReading;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;

final class ServerDetail implements DetailInterface
{
    private const WORDS = ['Healthy', 'Warning', 'Critical'];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'system', $now, $reading, function () use ($snapshot, $findings): array {
            $server = ServerReading::of($snapshot);

            return [new DetailRow([
                new DetailCard('usage', 'Usage', [
                    new DetailZone([Sections::gauge(
                        'RAM usage',
                        $server->memoryPercent,
                        $this->checks->judges('system.memory'),
                        Sections::mark($findings, 'system.memory'),
                        self::WORDS,
                        Sections::usedOf($server->memoryUsed, $server->memoryTotal),
                    )]),
                    new DetailZone([Sections::gauge(
                        'CPU usage',
                        $server->loadPercent,
                        $this->checks->judges('system.load') && !$server->container,
                        Sections::mark($findings, 'system.load'),
                        self::WORDS,
                        $server->cores === null ? null : ($server->cores === 1 ? '1 core' : $server->cores . ' cores'),
                        $server->container ? CardBuilder::HOST_LOAD : 'The load over 1 minute, against the CPU cores',
                    )]),
                    new DetailZone([Sections::gauge(
                        'Disk usage',
                        $server->diskPercent,
                        $this->checks->judges('system.disk'),
                        Sections::mark($findings, 'system.disk'),
                        self::WORDS,
                        Sections::usedOf($server->diskUsed, $server->diskTotal),
                    )]),
                ], weight: 2),
                new DetailCard('system', 'System information', [new DetailZone([
                    new FigureList(self::system($server)),
                    new FigureList([
                        self::load('1 min', $server->load1),
                        self::load('5 min', $server->load5),
                        self::load('15 min', $server->load15),
                    ], 'Load average', true),
                ])]),
            ])];
        });
    }

    /**
     * @return list<Figure>
     */
    private static function system(ServerReading $server): array
    {
        $figures = [
            new Figure('Hostname', Sections::value($server->hostname)),
            new Figure('OS', Sections::value($server->os)),
            new Figure('Server time', Sections::value(self::time($server))),
            new Figure('Time zone', Sections::value($server->timezone)),
            new Figure('Uptime', $server->uptime === null || $server->uptime < 0 ? Sections::MISSING : Sections::duration($server->uptime)),
        ];

        if ($server->containerMemoryLimit !== null) {
            $figures[] = new Figure('Memory limit', Figures::bytes($server->containerMemoryLimit));
        }

        if ($server->containerCpuQuota !== null) {
            $figures[] = new Figure('CPU quota', Sections::unbroken(Sections::decimal($server->containerCpuQuota, 2) . ($server->containerCpuQuota === 1.0 ? ' CPU' : ' CPUs')));
        }

        return $figures;
    }

    private static function load(string $label, ?float $load): Figure
    {
        return new Figure(Sections::unbroken($label), $load === null ? Sections::MISSING : number_format($load, 2, '.', ''));
    }

    /**
     * In the time zone of the server when it is known.
     */
    private static function time(ServerReading $server): ?string
    {
        if ($server->time === null) {
            return null;
        }

        try {
            $zone = new \DateTimeZone($server->timezone ?? 'UTC');
        } catch (\Exception) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('@' . $server->time))->setTimezone($zone)->format('Y-m-d H:i');
    }
}
