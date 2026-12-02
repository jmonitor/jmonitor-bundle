<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ApacheReading;
use Jmonitor\JmonitorBundle\Stack\Reading\Values;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class ApacheDetail implements DetailInterface
{
    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'apache', $now, $reading, static function () use ($snapshot, $findings, $now): array {
            $apache = ApacheReading::of($snapshot, new \DateTimeImmutable('@' . $now));
            $busyPercent = $apache->busyWorkers === null || $apache->idleWorkers === null ? null : Values::percent($apache->busyWorkers, $apache->busyWorkers + $apache->idleWorkers);

            $boxes = [
                FigureBox::ofFigures('Workers', [
                    Sections::counted('Busy workers', self::workers($apache), $busyPercent, Sections::mark($findings, 'apache.idle_workers')),
                    Sections::counted(
                        'Used slots',
                        $apache->usedSlots === null || $apache->slots === null ? null : Sections::fraction($apache->usedSlots, $apache->slots),
                        $apache->slotsPercent,
                        Sections::mark($findings, 'apache.workers'),
                    ),
                ]),
                FigureBox::ofFigures('Traffic', [
                    self::traffic('Requests', Sections::rate($apache->requestsPerSecond), $apache->requestsPerSecond, $snapshot),
                    self::traffic('Bytes', self::bytes($apache->bytesPerSecond, '/s'), $apache->bytesPerSecond, $snapshot),
                    self::traffic('Bytes per request', self::bytes($apache->bytesPerRequest), $apache->bytesPerRequest, $snapshot),
                    self::traffic('Time per request', Sections::milliseconds($apache->secondsPerRequest), $apache->secondsPerRequest, $snapshot),
                ]),
                FigureBox::ofFigures('Server', [
                    new Figure('MPM', Sections::value($apache->mpm)),
                    new Figure('Uptime', $apache->uptime === null || $apache->uptime < 0 ? Sections::MISSING : Sections::duration($apache->uptime)),
                ]),
            ];

            if ($apache->scoreboard !== []) {
                $boxes[] = FigureBox::ofFigures('Scoreboard', array_map(
                    static fn(string $state, int $slots): Figure => new Figure($state, (string) $slots),
                    array_keys($apache->scoreboard),
                    array_values($apache->scoreboard),
                ));
            }

            return $boxes;
        });
    }

    public static function workers(ApacheReading $apache): ?string
    {
        return $apache->busyWorkers === null || $apache->idleWorkers === null ? null : Sections::fraction($apache->busyWorkers, $apache->busyWorkers + $apache->idleWorkers);
    }

    private static function traffic(string $label, ?string $value, Rate $rate, ComponentSnapshot $snapshot): Figure
    {
        return new Figure($label, Sections::value($value), Sections::span($rate, $snapshot, 'apache'));
    }

    private static function bytes(Rate $rate, string $suffix = ''): ?string
    {
        return $rate->value === null ? null : Figures::bytes((int) round($rate->value)) . $suffix;
    }
}
