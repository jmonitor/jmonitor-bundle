<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ServerReading;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;

final class ServerDetail implements DetailInterface
{
    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'system', $now, $reading, static function () use ($snapshot, $findings): array {
            $server = ServerReading::of($snapshot);

            return [
                FigureBox::ofFigures('Usage', [
                    Sections::percentage('Load', $server->loadPercent, Sections::mark($findings, 'system.load'), $server->container ? CardBuilder::HOST_LOAD : null),
                    Sections::percentage('Memory', $server->memoryPercent, Sections::mark($findings, 'system.memory'), Sections::share($server->memoryUsed, $server->memoryTotal)),
                    Sections::percentage('Disk', $server->diskPercent, Sections::mark($findings, 'system.disk'), Sections::share($server->diskUsed, $server->diskTotal)),
                ]),
                FigureBox::ofFigures('Load', self::load($server)),
                FigureBox::ofFigures('System', self::system($server)),
            ];
        });
    }

    /**
     * @return list<Figure>
     */
    private static function load(ServerReading $server): array
    {
        $figures = [];

        foreach (['1' => $server->load1, '5' => $server->load5, '15' => $server->load15] as $minutes => $load) {
            $figures[] = new Figure(Sections::unbroken($minutes . ' min'), $load === null ? Sections::MISSING : number_format($load, 2, '.', ''));
        }

        $figures[] = new Figure('CPU cores', Sections::value($server->cores === null ? null : (string) $server->cores));

        if ($server->containerCpuQuota !== null) {
            $figures[] = new Figure('CPU quota', Sections::unbroken(Sections::decimal($server->containerCpuQuota, 2) . ($server->containerCpuQuota === 1.0 ? ' CPU' : ' CPUs')));
        }

        return $figures;
    }

    /**
     * @return list<Figure>
     */
    private static function system(ServerReading $server): array
    {
        $figures = [
            new Figure('Uptime', $server->uptime === null || $server->uptime < 0 ? Sections::MISSING : Sections::duration($server->uptime)),
            new Figure('Hostname', Sections::value($server->hostname)),
        ];

        if ($server->containerMemoryLimit !== null) {
            $figures[] = new Figure('Memory limit', Figures::bytes($server->containerMemoryLimit));
        }

        return $figures;
    }
}
