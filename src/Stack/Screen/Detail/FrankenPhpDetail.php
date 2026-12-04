<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\FrankenPhpReading;
use Jmonitor\JmonitorBundle\Stack\Reading\FrankenPhpWorker;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class FrankenPhpDetail implements DetailInterface
{
    private const THREAD_WORDS = ['Available capacity', 'High load', 'Every thread busy'];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'frankenphp', $now, $reading, function () use ($snapshot, $findings): array {
            $frankenPhp = FrankenPhpReading::of($snapshot);
            $worker = $frankenPhp->mode === 'worker' && $frankenPhp->workers !== [];
            $sections = [new DetailRow([
                new DetailColumn([
                    new DetailCard(DetailCard::VERSION, 'FrankenPHP version', [new DetailZone([new BigValue('Version', Sections::value($frankenPhp->version))])]),
                    new DetailCard('mode', 'Execution mode', [new DetailZone([new BigValue('Mode', Sections::value($frankenPhp->mode === null ? null : ucfirst($frankenPhp->mode)))])]),
                ], 2),
                $this->threadCard($frankenPhp, $findings),
                ...($worker ? [$this->workerSummary($frankenPhp, $snapshot, $findings)] : []),
            ])];

            if ($worker) {
                $sections[] = self::workers($frankenPhp->workers);
            }

            return $sections;
        });
    }

    public static function threads(FrankenPhpReading $frankenPhp): ?string
    {
        [$busy, $total] = $frankenPhp->mode === 'worker'
            ? [$frankenPhp->busyRegularThreads, $frankenPhp->regularThreads]
            : [$frankenPhp->busyThreads, $frankenPhp->totalThreads];

        return $busy === null || $total === null ? null : Sections::fraction($busy, $total);
    }

    /**
     * @param list<Finding> $findings
     */
    private function threadCard(FrankenPhpReading $frankenPhp, array $findings): DetailCard
    {
        $workerThreads = $frankenPhp->mode === 'worker' && $frankenPhp->totalThreads !== null && $frankenPhp->regularThreads !== null
            ? $frankenPhp->totalThreads - $frankenPhp->regularThreads
            : null;

        return new DetailCard('threads', 'Threads', [
            new DetailZone([Sections::gauge(
                $workerThreads === null ? 'Busy threads' : 'Busy request threads',
                $frankenPhp->threadsPercent,
                false,
                null,
                self::THREAD_WORDS,
                self::threads($frankenPhp),
                $frankenPhp->threadsNote,
            )], 3),
            new DetailZone([new FigureList([
                new Figure('Total threads', self::count($frankenPhp->totalThreads)),
                ...($workerThreads === null ? [] : [new Figure('Worker threads', (string) $workerThreads)]),
                self::judged('Queue', $frankenPhp->queue, Sections::mark($findings, 'frankenphp.queue'), $this->checks->judges('frankenphp.queue')),
            ])], 2),
        ], weight: 3);
    }

    /**
     * @param list<Finding> $findings
     */
    private function workerSummary(FrankenPhpReading $frankenPhp, ComponentSnapshot $snapshot, array $findings): DetailCard
    {
        $workers = $frankenPhp->workers;
        $sum = static fn(\Closure $field): ?int => in_array(null, array_map($field, $workers), true) ? null : (int) array_sum(array_map($field, $workers));
        $rates = array_map(static fn(FrankenPhpWorker $worker): ?float => $worker->requestsPerSecond->value, $workers);
        $requests = in_array(null, $rates, true) ? null : Figures::rate((float) array_sum($rates), $workers[0]->requestsPerSecond->unit);
        $ready = $sum(static fn(FrankenPhpWorker $worker): ?int => $worker->ready);
        $total = $sum(static fn(FrankenPhpWorker $worker): ?int => $worker->total);

        return new DetailCard('workers', 'Workers', [
            new DetailZone([new BigValue('Requests per second', Sections::value($requests), labelled: true, hint: Sections::span($workers[0]->requestsPerSecond, $snapshot, 'frankenphp'))], 2),
            new DetailZone([new FigureList([
                new Figure('Scripts', (string) count($workers)),
                self::judged('Queue', $sum(static fn(FrankenPhpWorker $worker): ?int => $worker->queue), Sections::mark($findings, 'frankenphp.worker_queue'), $this->checks->judges('frankenphp.worker_queue')),
                new Figure('Ready workers', Sections::value($ready === null || $total === null ? null : Sections::fraction($ready, $total))),
                self::judged('Crashes', $sum(static fn(FrankenPhpWorker $worker): ?int => $worker->crashes), Sections::mark($findings, 'frankenphp.worker_crashes'), $this->checks->judges('frankenphp.worker_crashes'), 'since FrankenPHP started'),
                new Figure('Restarts', self::count($sum(static fn(FrankenPhpWorker $worker): ?int => $worker->restarts)), 'since FrankenPHP started'),
            ])], 3),
        ], weight: 3);
    }

    private static function judged(string $label, ?int $count, ?Mark $mark, bool $judged, ?string $hint = null): Figure
    {
        return new Figure($label, self::count($count), $hint, $mark, badge: $mark === null && $judged && $count === 0 ? 'ok' : null);
    }

    /**
     * @param list<FrankenPhpWorker> $workers
     */
    private static function workers(array $workers): Table
    {
        return new Table(
            'workers',
            'Workers',
            [
                new Column('worker', 'Worker', false),
                new Column('busy', 'Busy'),
                new Column('ready', 'Ready'),
                new Column('requests', 'Requests'),
                new Column('time', 'Avg time'),
                new Column('queue', 'Queue'),
                new Column('crashes', 'Crashes'),
                new Column('restarts', 'Restarts'),
            ],
            array_map(static fn(FrankenPhpWorker $worker): Row => new Row($worker->name, [
                'worker' => new Cell($worker->name),
                'busy' => new Cell(self::count($worker->busy)),
                'ready' => new Cell(self::count($worker->ready)),
                'requests' => new Cell(Sections::value(Sections::rate($worker->requestsPerSecond))),
                'time' => new Cell(Sections::value(Sections::milliseconds($worker->secondsPerRequest))),
                'queue' => new Cell(self::count($worker->queue)),
                'crashes' => new Cell(self::count($worker->crashes)),
                'restarts' => new Cell(self::count($worker->restarts)),
            ], ['data-jm-worker' => $worker->name]), $workers),
            noun: 'worker',
        );
    }

    private static function count(?int $count): string
    {
        return Sections::value($count === null ? null : (string) $count);
    }
}
