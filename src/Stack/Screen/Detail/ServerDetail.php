<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ServerReading;
use Jmonitor\JmonitorBundle\Storage\Read\Series;

final class ServerDetail implements DetailInterface
{
    private const WORDS = ['Healthy', 'Warning', 'Critical'];
    private const HOST_LOAD = 'Load is measured on the host node';
    private const TITLES = ['CPU', 'Memory', 'Disk'];

    /**
     * @param list<?Series> $curves the CPU, the memory and the disk over the period of the page
     */
    public function __construct(
        private readonly StackChecks $checks,
        private readonly array $curves = [],
    ) {}

    /**
     * @param list<?Series> $curves
     */
    public function withCurves(array $curves): self
    {
        return new self($this->checks, $curves);
    }

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'system', $now, $reading, function () use ($snapshot, $findings): array {
            $server = ServerReading::of($snapshot);
            [$cpu, $memory, $disk] = array_map(
                fn(Gauge $gauge, int $i): Gauge => $gauge->withCurve($this->curves[$i] ?? null),
                self::gauges($server, $findings, $this->checks, self::TITLES, true),
                [0, 1, 2],
            );

            return [new DetailRow([
                new DetailCard('cpu', self::TITLES[0], [new DetailZone([$cpu, new FigureList(self::cpu($server))])]),
                new DetailCard('memory', self::TITLES[1], [new DetailZone([$memory, new FigureList(self::memory($server))])]),
                new DetailCard('disk', self::TITLES[2], [new DetailZone([$disk, new FigureList(self::used($server->diskUsed, $server->diskTotal, 'Free'))])]),
                new DetailCard('system', 'System information', [new DetailZone([new FigureList(self::system($server))])], aside: true),
            ])];
        });
    }

    /**
     * @param list<Finding>                 $findings
     * @param array{string, string, string} $labels
     * @param bool                          $titled   a card names each gauge and lists what goes with it
     *
     * @return array{Gauge, Gauge, Gauge} the CPU, the memory and the disk
     */
    public static function gauges(ServerReading $server, array $findings, StackChecks $checks, array $labels, bool $titled = false): array
    {
        return [
            Sections::gauge(
                $labels[0],
                $server->loadPercent,
                $checks->judges('system.load') && !$server->container,
                Sections::mark($findings, 'system.load'),
                self::WORDS,
                $titled || $server->cores === null ? null : ($server->cores === 1 ? '1 core' : $server->cores . ' cores'),
                $server->container ? self::HOST_LOAD : 'The load over 1 minute, against the CPU cores',
                $titled,
            ),
            Sections::gauge(
                $labels[1],
                $server->memoryPercent,
                $checks->judges('system.memory'),
                Sections::mark($findings, 'system.memory'),
                self::WORDS,
                $titled ? null : Sections::usedOf($server->memoryUsed, $server->memoryTotal),
                titled: $titled,
            ),
            Sections::gauge(
                $labels[2],
                $server->diskPercent,
                $checks->judges('system.disk'),
                Sections::mark($findings, 'system.disk'),
                self::WORDS,
                $titled ? null : Sections::usedOf($server->diskUsed, $server->diskTotal),
                titled: $titled,
            ),
        ];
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

        return $figures;
    }

    /**
     * The load the gauge is a share of, and the cores it is measured against.
     *
     * @return list<Figure>
     */
    private static function cpu(ServerReading $server): array
    {
        $figures = [
            self::load('Load 1 min', $server->load1),
            self::load('Load 5 min', $server->load5),
            self::load('Load 15 min', $server->load15),
            new Figure('Cores', $server->cores === null ? Sections::MISSING : (string) $server->cores),
        ];

        if ($server->containerCpuQuota !== null) {
            $figures[] = new Figure('CPU quota', Sections::unbroken(Sections::decimal($server->containerCpuQuota, 2) . ($server->containerCpuQuota === 1.0 ? ' CPU' : ' CPUs')));
        }

        return $figures;
    }

    /**
     * @return list<Figure>
     */
    private static function memory(ServerReading $server): array
    {
        $figures = self::used($server->memoryUsed, $server->memoryTotal, 'Available');

        if ($server->containerMemoryLimit !== null) {
            $figures[] = new Figure('Memory limit', Figures::bytes($server->containerMemoryLimit));
        }

        return $figures;
    }

    /**
     * @param string $rest what the part that is not used is called
     *
     * @return list<Figure>
     */
    private static function used(?int $used, ?int $total, string $rest): array
    {
        return [
            new Figure('Used', $used === null ? Sections::MISSING : Figures::bytes($used)),
            new Figure($rest, $used === null || $total === null ? Sections::MISSING : Figures::bytes(max(0, $total - $used))),
            new Figure('Total', $total === null ? Sections::MISSING : Figures::bytes($total)),
        ];
    }

    private static function load(string $label, ?float $load): Figure
    {
        return new Figure($label, $load === null ? Sections::MISSING : number_format($load, 2, '.', ''));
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
