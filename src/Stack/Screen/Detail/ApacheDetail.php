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
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ApacheReading;
use Jmonitor\JmonitorBundle\Stack\Reading\Values;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class ApacheDetail implements DetailInterface
{
    private const SLOT_WORDS = ['Available capacity', 'High load', 'Every slot taken'];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'apache', $now, $reading, function () use ($snapshot, $findings, $now): array {
            $apache = ApacheReading::of($snapshot, new \DateTimeImmutable('@' . $now));
            $busyPercent = $apache->busyWorkers === null || $apache->idleWorkers === null ? null : Values::percent($apache->busyWorkers, $apache->busyWorkers + $apache->idleWorkers);
            $support = Sections::support($apache->support, EndOfLife::dates($snapshot->data('eol.apache-http-server'), $apache->version), $now);

            return [
                new DetailRow([
                    new DetailColumn([
                        new DetailCard(DetailCard::VERSION, 'Apache version', [new DetailZone([new BigValue('Version', Sections::value($apache->version))])], badges: $support === null ? [] : [$support]),
                        new DetailCard('server', 'Server', [new DetailZone([new FigureList([
                            new Figure('MPM', Sections::value($apache->mpm), $apache->mpm === null ? null : 'the multi-processing module'),
                            new Figure('Uptime', $apache->uptime === null || $apache->uptime < 0 ? Sections::MISSING : Sections::duration($apache->uptime)),
                        ])])]),
                    ], 2),
                    new DetailCard('workers', 'Workers', [
                        new DetailZone([Sections::gauge(
                            'Busy workers',
                            $busyPercent,
                            false,
                            Sections::mark($findings, 'apache.idle_workers'),
                            self::SLOT_WORDS,
                            self::workers($apache),
                        )]),
                        new DetailZone([Sections::gauge(
                            'Used slots',
                            $apache->slotsPercent,
                            $this->checks->judges('apache.workers'),
                            Sections::mark($findings, 'apache.workers'),
                            self::SLOT_WORDS,
                            $apache->usedSlots === null || $apache->slots === null ? null : Sections::fraction($apache->usedSlots, $apache->slots),
                            'the slots of the scoreboard, which may hold more than MaxRequestWorkers',
                        )]),
                    ], weight: 3),
                ]),
                new DetailRow([
                    new DetailCard('traffic', 'Traffic', [
                        new DetailZone([new BigValue('Requests per second', Sections::value(Sections::rate($apache->requestsPerSecond)), labelled: true, hint: Sections::span($apache->requestsPerSecond, $snapshot, 'apache'))]),
                        new DetailZone([new FigureList([
                            self::traffic('Bytes per second', self::bytes($apache->bytesPerSecond, '/s'), $apache->bytesPerSecond, $snapshot),
                            self::traffic('Bytes per request', self::bytes($apache->bytesPerRequest), $apache->bytesPerRequest, $snapshot),
                            self::traffic('Time per request', Sections::milliseconds($apache->secondsPerRequest), $apache->secondsPerRequest, $snapshot),
                        ])], 2),
                    ], weight: 3),
                    ...($apache->scoreboard === [] ? [] : [new DetailCard('scoreboard', 'Scoreboard', [new DetailZone([new FigureList(array_map(
                        static fn(string $state, int $slots): Figure => new Figure($state, Figures::count($slots)),
                        array_keys($apache->scoreboard),
                        array_values($apache->scoreboard),
                    ))])], weight: 2)]),
                ]),
            ];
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
