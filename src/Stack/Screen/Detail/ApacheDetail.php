<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\ApacheReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class ApacheDetail implements DetailInterface
{
    private const AVAILABLE = 'Available capacity';
    private const NO_IDLE = 'No idle worker';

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

            return [
                self::identity($apache, $snapshot, $now),
                new DetailRow([new DetailCard('workers', 'Workers', [
                    new DetailZone($this->workers($apache, $findings), 3),
                    new DetailZone([
                        new BigValue('Requests per second', Sections::value(Sections::rate($apache->requestsPerSecond)), labelled: true, hint: Sections::span($apache->requestsPerSecond, $snapshot, 'apache')),
                        new BigValue('Time per request', Sections::value(Sections::milliseconds($apache->secondsPerRequest)), labelled: true, hint: Sections::span($apache->secondsPerRequest, $snapshot, 'apache')),
                    ], 2),
                    new DetailZone([
                        new FigureList([
                            self::traffic('Bytes per second', self::bytes($apache->bytesPerSecond, '/s'), $apache->bytesPerSecond, $snapshot),
                            self::traffic('Bytes per request', self::bytes($apache->bytesPerRequest), $apache->bytesPerRequest, $snapshot),
                        ]),
                        new FigureList([
                            new Figure('Requests', $apache->requests === null ? Sections::MISSING : Figures::count($apache->requests)),
                            new Figure('Traffic', $apache->bytes === null ? Sections::MISSING : Figures::bytes($apache->bytes)),
                        ], 'Since Apache started'),
                    ], 2),
                ])]),
            ];
        });
    }

    private static function identity(ApacheReading $apache, ComponentSnapshot $snapshot, int $now): DetailRow
    {
        $dates = EndOfLife::dates($snapshot->data('eol.apache-http-server'), $apache->version);
        $support = Sections::support($apache->support, $dates, $now);
        $about = [...Sections::supportFigures($dates, $now), ...($apache->openssl === null ? [] : [new Figure('OpenSSL', $apache->openssl)])];
        $up = $apache->uptime !== null && $apache->uptime >= 0 ? $apache->uptime : null;

        return new DetailRow([
            new DetailCard(
                DetailCard::VERSION,
                'Version',
                [new DetailZone([new BigValue('Version', Sections::value($apache->version)), ...($about === [] ? [] : [new FigureList($about)])])],
                badges: $support === null ? [] : [new ValueBadge($support->text, $support->tone)],
            ),
            new DetailCard('mpm', 'MPM', [new DetailZone([new BigValue('MPM', Sections::value($apache->mpm), hint: $apache->mpm === null ? null : 'the multi-processing module')])]),
            new DetailCard('uptime', 'Uptime', [new DetailZone([
                new BigValue('Uptime', $up === null ? Sections::MISSING : Sections::duration($up)),
                ...($up === null ? [] : [new FigureList([new Figure('Started', Sections::moment(($snapshot->result('apache')->collectedAt ?? $now) - $up, $now))])]),
            ])]),
        ]);
    }

    /**
     * The workers as Apache holds them: the busy ones, the idle ones it keeps ready, and the slots it has not started.
     *
     * @param list<Finding> $findings
     *
     * @return list<BigValue|ShareBar|FigureList>
     */
    private function workers(ApacheReading $apache, array $findings): array
    {
        $mark = Sections::mark($findings, 'apache.workers');
        $word = match (true) {
            $mark?->tone === 'bad' => new Mark('bad', 'Every slot taken'),
            $mark?->tone === 'warn' => new Mark('warn', 'High load'),
            $apache->hasNoIdleWorker() => Sections::finding($findings, 'apache.idle_workers') === null ? null : new Mark('info', self::NO_IDLE),
            $apache->slotsPercent !== null && $this->checks->judges('apache.workers') => new Mark('ok', self::AVAILABLE),
            default => null,
        };
        $busy = $apache->usedSlots ?? $apache->busyWorkers;
        $parts = [new BigValue('Busy workers', $busy === null ? Sections::MISSING : Figures::count($busy), labelled: true, mark: $word)];

        if ($apache->slots !== null && $apache->slots > 0 && $apache->slotsPercent !== null) {
            $parts[] = new ShareBar(
                'Slots',
                [
                    new SharePart('used', 'Busy', (int) $apache->usedSlots, Figures::count((int) $apache->usedSlots)),
                    new SharePart('spare', 'Idle', (int) $apache->idleSlots, Figures::count((int) $apache->idleSlots), 'waiting for a connection'),
                    new SharePart('free', 'Open slots', (int) $apache->openSlots, Figures::count((int) $apache->openSlots), 'no process started: Apache starts more as the load grows, up to MaxRequestWorkers'),
                ],
                $word === null ? 'info' : $word->tone,
                sprintf('%s of the %s slots of the scoreboard, which may hold more than MaxRequestWorkers', Figures::percent($apache->slotsPercent), Figures::count($apache->slots)),
            );
        }

        if ($apache->states !== []) {
            $parts[] = new FigureList(array_map(
                static fn(string $state, int $slots): Figure => new Figure($state, Figures::count($slots)),
                array_keys($apache->states),
                array_values($apache->states),
            ));
        }

        return $parts;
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
