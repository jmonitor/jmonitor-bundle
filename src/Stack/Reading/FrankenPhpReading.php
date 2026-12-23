<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Metric\Ratios;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final readonly class FrankenPhpReading
{
    /**
     * A running worker always holds its thread: in worker mode, the regular threads are those left to the other
     * requests.
     *
     * @param ?string                $caddy             the version of the Caddy it is built on
     * @param ?string                $mode              "worker" or "classic"
     * @param ?int                   $queue             requests waiting for a regular thread
     * @param list<FrankenPhpWorker> $workers
     * @param ?int                   $startedAt         when its process started
     * @param ?int                   $memory            the resident memory of its process, PHP included, in bytes
     * @param ?int                   $requests          the PHP requests Caddy served since it started, the workers included
     * @param Rate                   $requestsPerSecond of those requests
     * @param Rate                   $secondsPerRequest of those requests, the wait for a thread included
     */
    private function __construct(
        public ?string $version,
        public ?string $caddy,
        public ?string $mode,
        public ?int $busyThreads,
        public ?int $totalThreads,
        public ?int $busyRegularThreads,
        public ?int $regularThreads,
        public ?int $queue,
        public array $workers,
        public ?int $startedAt,
        public ?int $memory,
        public ?int $requests,
        public Rate $requestsPerSecond,
        public Rate $secondsPerRequest,
    ) {}

    public static function of(ComponentSnapshot $snapshot): self
    {
        $data = $snapshot->data('frankenphp');
        $delta = $snapshot->delta('frankenphp');
        $mode = Values::string($data['mode'] ?? null);
        $mode = in_array($mode, ['worker', 'classic'], true) ? $mode : null;
        $busy = Values::int($data['busy_threads'] ?? null);
        $total = Values::int($data['total_threads'] ?? null);

        $workers = [];

        foreach (is_array($data['workers'] ?? null) ? array_values($data['workers']) : [] as $rank => $worker) {
            if (is_array($worker)) {
                $workers[] = FrankenPhpWorker::of($worker, $rank, $delta);
            }
        }

        $workerThreads = $mode === 'worker' ? array_sum(array_map(static fn(FrankenPhpWorker $worker): int => max(0, $worker->total ?? 0), $workers)) : 0;
        $regular = $total === null ? null : Values::int(max(0, $total - $workerThreads));
        $busyRegular = $busy === null ? null : Values::int(max(0, $busy - $workerThreads));
        $requests = Values::int($data['requests'] ?? null);
        $started = Values::int($data['started_at'] ?? null);
        $memory = Values::int($data['memory'] ?? null);

        return new self(
            Values::string($snapshot->data('frankenphp.version')['version'] ?? null),
            Values::string($snapshot->data('frankenphp.version')['caddy'] ?? null),
            $mode,
            $busy,
            $total,
            $busyRegular,
            $regular,
            Values::int($data['queue_depth'] ?? null),
            $workers,
            $started !== null && $started > 0 ? $started : null,
            $memory !== null && $memory > 0 ? $memory : null,
            $requests,
            Ratios::perSecond($delta, 'requests', 'req/s', $requests),
            Ratios::average($delta, 'request_seconds', 'timed_requests', Values::float($data['request_seconds'] ?? null), Values::int($data['timed_requests'] ?? null), 's', FrankenPhpWorker::SINCE_START),
        );
    }
}
