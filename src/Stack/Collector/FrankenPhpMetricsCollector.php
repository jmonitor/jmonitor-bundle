<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

use Jmonitor\Collector\CollectorInterface;
use Jmonitor\Collector\FrankenPhp\FrankenPhpCollector;
use Jmonitor\Exceptions\JmonitorException;
use Jmonitor\Prometheus\PrometheusMetricsProvider;
use Jmonitor\Utils\ShellExecutor;
use Jmonitor\Utils\UrlFetcher;

/**
 * The FrankenPHP metrics of Caddy without the version, with no command run, and what the same export says of the
 * process and of the PHP requests Caddy served. An export without any FrankenPHP metric is a missing prerequisite,
 * and the failure of the reader stays in the chain of causes.
 */
final readonly class FrankenPhpMetricsCollector implements CollectorInterface
{
    /**
     * FrankenPHP only exports these for a worker from its first request, crash, restart or queued request on.
     */
    private const UNTOUCHED = [
        'busy_workers' => 0,
        'ready_workers' => 0,
        'worker_request_count' => 0,
        'worker_request_time' => 0.0,
        'worker_crashes' => 0,
        'worker_restarts' => 0,
        'worker_queue_depth' => 0,
    ];

    /**
     * What Caddy counts for each of its servers and each answer of its PHP handler, added up.
     */
    private const PHP_REQUESTS = [
        'caddy_http_requests_total' => 'requests',
        'caddy_http_request_duration_seconds_sum' => 'request_seconds',
        'caddy_http_request_duration_seconds_count' => 'timed_requests',
    ];

    public function __construct(
        private string $endpoint,
        private UrlFetcher $fetcher,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws MissingPrerequisiteException the export has no FrankenPHP metric
     * @throws UnreachableServerException   the metrics could not be read
     */
    public function collect(): array
    {
        $message = sprintf('Cannot read the FrankenPHP metrics at %s. Enable them with the "metrics" global option of the Caddyfile, and check "jmonitor.stack.frankenphp.endpoint".', $this->endpoint);

        try {
            $export = $this->fetcher->fetch($this->endpoint);
            $payload = $this->inner($export)->collect();
        } catch (JmonitorException|\RuntimeException $e) {
            throw UnreachableServerException::withRootCause($message, $e);
        }

        if (($payload['mode'] ?? null) === null) {
            throw new MissingPrerequisiteException($message);
        }

        unset($payload['version']);
        $payload['workers'] = array_map(static fn(array $worker): array => $worker + self::UNTOUCHED, $payload['workers']);

        return $payload + self::process($export) + self::phpRequests($export);
    }

    public function getVersion(): int
    {
        return $this->inner()->getVersion();
    }

    public function getName(): string
    {
        return 'frankenphp';
    }

    /**
     * The collector of the library on an export already read: one request serves it and what is read beside it.
     */
    private function inner(string $export = ''): FrankenPhpCollector
    {
        $read = new class ($export) extends UrlFetcher {
            public function __construct(
                private readonly string $export,
            ) {}

            public function fetch(string $url): string
            {
                return $this->export;
            }
        };

        return new FrankenPhpCollector(new PrometheusMetricsProvider($this->endpoint, $read), new class extends ShellExecutor {
            public function execute(string $command): ?string
            {
                return null;
            }
        });
    }

    /**
     * When the FrankenPHP process started and the memory it holds, PHP included.
     *
     * @return array{started_at: ?int, memory: ?int}
     */
    private static function process(string $export): array
    {
        $read = static fn(string $metric): ?int => preg_match('/^' . $metric . '\s+(\S+)\s*$/m', $export, $found) === 1 && is_numeric($found[1]) && (float) $found[1] > 0 && (float) $found[1] < \PHP_INT_MAX
            ? (int) (float) $found[1]
            : null;

        return ['started_at' => $read('process_start_time_seconds'), 'memory' => $read('process_resident_memory_bytes')];
    }

    /**
     * The PHP requests Caddy served and the time they took, null before the first one: Caddy only exports them then.
     *
     * @return array{requests: ?int, request_seconds: ?float, timed_requests: ?int}
     */
    private static function phpRequests(string $export): array
    {
        $sums = ['requests' => null, 'request_seconds' => null, 'timed_requests' => null];
        preg_match_all('/^(' . implode('|', array_keys(self::PHP_REQUESTS)) . ')\{([^}]*)\}\s+(\S+)\s*$/m', $export, $samples, \PREG_SET_ORDER);

        foreach ($samples as [, $metric, $labels, $value]) {
            if (preg_match('/(?:^|,)\s*handler="php"/', $labels) === 1 && is_numeric($value) && is_finite((float) $value)) {
                $sums[self::PHP_REQUESTS[$metric]] = ($sums[self::PHP_REQUESTS[$metric]] ?? 0.0) + (float) $value;
            }
        }

        return [
            'requests' => $sums['requests'] === null ? null : (int) $sums['requests'],
            'request_seconds' => $sums['request_seconds'],
            'timed_requests' => $sums['timed_requests'] === null ? null : (int) $sums['timed_requests'],
        ];
    }
}
