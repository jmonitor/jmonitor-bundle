<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\FrankenPhpReading;
use Jmonitor\JmonitorBundle\Stack\Reading\FrankenPhpWorker;
use Jmonitor\JmonitorBundle\Stack\Reading\Values;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class FrankenPhpDetail implements DetailInterface
{
    private const AVAILABLE = 'Available capacity';
    private const WAITING = 'Requests waiting';
    private const SINCE_START = 'Since FrankenPHP started';

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $frankenPhp = FrankenPhpReading::of($snapshot);
        $version = Sections::of($snapshot, 'frankenphp.version', $now, $reading, static fn(): array => [new DetailRow([
            new DetailCard(DetailCard::VERSION, 'Version', [new DetailZone([
                new BigValue('Version', Sections::value($frankenPhp->version)),
                ...($frankenPhp->caddy === null ? [] : [new FigureList([new Figure('Caddy', $frankenPhp->caddy, 'the web server FrankenPHP is built on')])]),
            ])]),
        ])]);
        $versionCard = ($version[0] ?? null) instanceof DetailRow ? $version[0]->items[0] : null;
        $main = Sections::of($snapshot, 'frankenphp', $now, $reading, function () use ($frankenPhp, $versionCard, $snapshot, $findings, $now): array {
            $scripts = $frankenPhp->mode === 'worker' ? $frankenPhp->workers : [];
            $first = [
                ...($versionCard instanceof DetailCard ? [$versionCard] : []),
                new DetailCard('mode', 'Execution mode', [new DetailZone([new BigValue('Mode', Sections::value($frankenPhp->mode === null ? null : ucfirst($frankenPhp->mode)))])]),
                ...($scripts === [] ? [] : [$this->pool($frankenPhp, $findings)]),
                ...self::information($frankenPhp, $snapshot, $now),
            ];

            if ($scripts === []) {
                return [new DetailRow($first), new DetailRow([$this->threads($frankenPhp, $snapshot, $findings)])];
            }

            $files = array_count_values(array_map(static fn(FrankenPhpWorker $worker): string => $worker->file, $scripts));

            return [
                new DetailRow($first),
                ...array_map(fn(FrankenPhpWorker $worker): DetailRow => new DetailRow([$this->script($worker, $files[$worker->file] === 1, $snapshot, $findings)]), $scripts),
            ];
        });

        $sections = ($main[0] ?? null) instanceof DetailRow ? $main : [...array_filter($version, static fn(object $section): bool => $section instanceof DetailRow), ...$main];
        $reads = array_values(array_filter([...$main, ...$version], static fn(object $section): bool => $section instanceof FigureBox));

        return [...array_values(array_filter($sections, static fn(object $section): bool => !$section instanceof FigureBox)), ...array_slice($reads, 0, 1)];
    }

    /**
     * Beside the rest, what the process says of itself; nothing when its export says neither.
     *
     * @return list<DetailCard>
     */
    private static function information(FrankenPhpReading $frankenPhp, ComponentSnapshot $snapshot, int $now): array
    {
        $read = $snapshot->result('frankenphp')->collectedAt ?? $now;
        $up = $frankenPhp->startedAt !== null && $frankenPhp->startedAt <= $read ? $read - $frankenPhp->startedAt : null;

        if ($up === null && $frankenPhp->memory === null) {
            return [];
        }

        return [new DetailCard('information', 'FrankenPHP information', [new DetailZone([new FigureList([
            new Figure('Uptime', $up === null ? Sections::MISSING : Sections::duration($up)),
            ...($frankenPhp->startedAt === null || $up === null ? [] : [new Figure('Started', Sections::moment($frankenPhp->startedAt, $now))]),
            $frankenPhp->memory === null ? new Figure('Memory') : new Figure('Memory', Figures::bytes($frankenPhp->memory), 'the resident memory of the FrankenPHP process, PHP included'),
        ])])], aside: true)];
    }

    /**
     * In worker mode, what the threads are for: those that run the workers, and those left to the requests no
     * worker takes, busy or idle.
     *
     * @param list<Finding> $findings
     */
    private function pool(FrankenPhpReading $frankenPhp, array $findings): DetailCard
    {
        $queue = Sections::mark($findings, 'frankenphp.queue');
        $parts = [new BigValue('Total threads', self::count($frankenPhp->totalThreads))];

        if ($frankenPhp->totalThreads !== null && $frankenPhp->totalThreads > 0 && $frankenPhp->regularThreads !== null && $frankenPhp->busyRegularThreads !== null) {
            $held = $frankenPhp->totalThreads - $frankenPhp->regularThreads;
            $busy = min($frankenPhp->busyRegularThreads, $frankenPhp->regularThreads);
            $parts[] = new ShareBar('Threads', [
                new SharePart('spare', 'Workers', $held, Figures::count($held), 'running the workers: a worker holds its thread, busy or not'),
                new SharePart('used', 'Busy', $busy, Figures::count($busy), 'serving a request that no worker takes'),
                new SharePart('free', 'Idle', $frankenPhp->regularThreads - $busy, Figures::count($frankenPhp->regularThreads - $busy), 'left to the requests that no worker takes'),
            ], $queue !== null && in_array($queue->tone, ['warn', 'bad'], true) ? $queue->tone : 'info');
        }

        $parts[] = new FigureList([$this->queue($frankenPhp->queue, $queue, 'frankenphp.queue', 'requests waiting for a thread that runs no worker')]);

        return new DetailCard('threads', 'Threads', [new DetailZone($parts)]);
    }

    /**
     * Without a worker, the threads serve every request: their level, and what Caddy says of the PHP requests.
     *
     * @param list<Finding> $findings
     */
    private function threads(FrankenPhpReading $frankenPhp, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $queue = Sections::mark($findings, 'frankenphp.queue');

        return new DetailCard('threads', 'Threads', [
            new DetailZone([
                $this->level('Busy threads', $frankenPhp->busyRegularThreads, $frankenPhp->regularThreads, $queue, 'frankenphp.queue', 'No idle thread'),
                new FigureList([$this->queue($frankenPhp->queue, $queue, 'frankenphp.queue', 'requests waiting for a thread')]),
            ], 3),
            new DetailZone(self::traffic($frankenPhp->requestsPerSecond, $frankenPhp->secondsPerRequest, $snapshot), 2),
            new DetailZone([new FigureList([
                new Figure('Requests', self::count($frankenPhp->requests), $frankenPhp->requests === null ? null : 'PHP requests served'),
            ], self::SINCE_START)], 2),
        ]);
    }

    /**
     * One worker script: its workers are a pool of their own, with its queue, its traffic and its crashes.
     *
     * @param bool          $short    its file alone names it among the scripts
     * @param list<Finding> $findings
     */
    private function script(FrankenPhpWorker $worker, bool $short, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $queue = $worker->queue !== null && $worker->queue >= 1 ? Sections::mark($findings, 'frankenphp.worker_queue') : null;
        $crashed = Sections::finding($findings, 'frankenphp.worker_crashes');
        $mark = Sections::mark($findings, 'frankenphp.worker_crashes');
        $recent = $crashed?->severity === Severity::Warning;
        $judged = $this->checks->judges('frankenphp.worker_crashes');
        $elapsed = $snapshot->delta('frankenphp')?->elapsed;
        $lately = $recent && $worker->crashesRecently !== null && $worker->crashesRecently >= 1 ? $mark : null;
        $since = !$recent && $worker->crashes !== null && $worker->crashes >= 1 ? $mark : null;

        return new DetailCard(
            'workers-' . hash('crc32b', $worker->name),
            $worker->name === '' ? 'Workers' : 'Workers · ' . ($short ? $worker->file : $worker->name),
            [
                new DetailZone([
                    $this->level('Busy workers', $worker->busy, $worker->total, $queue, 'frankenphp.worker_queue', 'No idle worker'),
                    new FigureList([
                        $this->queue($worker->queue, $queue, 'frankenphp.worker_queue', 'requests waiting for a worker'),
                        $worker->ready === null || $worker->total === null
                            ? new Figure('Ready')
                            : new Figure('Ready', Sections::fraction($worker->ready, $worker->total), 'workers that started and can take a request'),
                    ]),
                ], 3),
                new DetailZone(self::traffic($worker->requestsPerSecond, $worker->secondsPerRequest, $snapshot), 2),
                new DetailZone([
                    new FigureList([new Figure(
                        'Recent crashes',
                        $elapsed === null ? Sections::MISSING : self::count($worker->crashesRecently),
                        $elapsed === null ? Sections::span(Rate::pending(), $snapshot, 'frankenphp') : Figures::lastSeconds($elapsed),
                        $lately,
                        badge: $lately === null && $judged && $elapsed !== null && $worker->crashesRecently === 0 ? 'ok' : null,
                    )]),
                    new FigureList([
                        new Figure('Crashes', self::count($worker->crashes), mark: $since, badge: $judged && $worker->crashes === 0 ? 'ok' : null),
                        new Figure('Restarts', self::count($worker->restarts), $worker->restarts === null ? null : 'restarted on purpose, as when its script ends its loop: a crash is counted apart'),
                    ], self::SINCE_START),
                ], 2),
            ],
            hint: $short && $worker->file !== $worker->name ? $worker->name : null,
        );
    }

    /**
     * @return list<BigValue>
     */
    private static function traffic(Rate $requestsPerSecond, Rate $secondsPerRequest, ComponentSnapshot $snapshot): array
    {
        return [
            new BigValue('Requests per second', Sections::value(Sections::rate($requestsPerSecond)), labelled: true, hint: Sections::span($requestsPerSecond, $snapshot, 'frankenphp')),
            new BigValue('Time per request', Sections::value(Sections::milliseconds($secondsPerRequest)), labelled: true, hint: Sections::span($secondsPerRequest, $snapshot, 'frankenphp')),
        ];
    }

    /**
     * A level no threshold judges: orange while its queue check is raised, blue once nothing is idle, and green
     * while the check judges it and something is.
     *
     * @param ?Mark  $queued the mark of the check of its queue, when requests wait
     * @param string $full   what it says when nothing is idle
     */
    private function level(string $label, ?int $busy, ?int $total, ?Mark $queued, string $check, string $full): Gauge
    {
        $percent = Values::percent($busy, $total);
        $percent = $percent === null ? null : min(100.0, $percent);
        [$tone, $word] = match (true) {
            $percent === null => ['info', null],
            $queued !== null && in_array($queued->tone, ['warn', 'bad'], true) => [$queued->tone, self::WAITING],
            $percent >= 100.0 => ['info', $full],
            $this->checks->judges($check) => ['ok', self::AVAILABLE],
            default => ['info', null],
        };

        return new Gauge(
            $label,
            $percent === null ? Sections::MISSING : Figures::percent($percent),
            $percent,
            $tone,
            $word,
            $busy === null || $total === null ? null : Sections::fraction($busy, $total),
        );
    }

    private function queue(?int $waiting, ?Mark $mark, string $check, string $hint): Figure
    {
        return new Figure('Queue', self::count($waiting), $waiting === null ? null : $hint, $mark, badge: $mark === null && $waiting === 0 && $this->checks->judges($check) ? 'ok' : null);
    }

    private static function count(?int $count): string
    {
        return $count === null ? Sections::MISSING : Figures::count($count);
    }
}
