<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Collector;

use Jmonitor\JmonitorBundle\Stack\Collector\FrankenPhpMetricsCollector;
use Jmonitor\JmonitorBundle\Stack\Collector\MissingPrerequisiteException;
use Jmonitor\JmonitorBundle\Stack\Collector\UnreachableServerException;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\CommandTrap;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\Failures;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeUrlFetcher;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\WebServerPayloads;
use PHPUnit\Framework\TestCase;

final class FrankenPhpMetricsCollectorTest extends TestCase
{
    private const ENDPOINT = 'http://localhost:2019/metrics';
    private const MESSAGE = 'Cannot read the FrankenPHP metrics at http://localhost:2019/metrics. Enable them with the "metrics" global option of the Caddyfile, and check "jmonitor.stack.frankenphp.endpoint".';

    public function testItReadsTheWorkerMode(): void
    {
        $fetcher = new FakeUrlFetcher(self::export('worker'));
        $collector = new FrankenPhpMetricsCollector(self::ENDPOINT, $fetcher);

        $payload = $collector->collect();

        self::assertSame(self::ENDPOINT, $fetcher->url);
        self::assertSame('worker', $payload['mode']);
        self::assertSame(13, $payload['busy_threads']);
        self::assertSame(16, $payload['total_threads']);
        self::assertSame(0, $payload['queue_depth']);
        self::assertSame(['/app/public/index.php', 'api'], array_column($payload['workers'], 'name'));
        self::assertSame([
            'name' => '/app/public/index.php',
            'total_workers' => 8,
            'busy_workers' => 2,
            'worker_request_time' => 125.5,
            'worker_request_count' => 10000,
            'ready_workers' => 8,
            'worker_crashes' => 1,
            'worker_restarts' => 3,
            'worker_queue_depth' => 0,
        ], $payload['workers'][0]);
        self::assertSame(WebServerPayloads::frankenphpWorker(), $payload, 'what the detail and the checks read is what the collector gives');
        self::assertSame('frankenphp', $collector->getName());
        self::assertSame(1, $collector->getVersion());
        self::assertSame(1, $fetcher->calls, 'the version of the collector reads nothing');
    }

    public function testItAddsUpThePhpRequestsOfEveryServerAndAnswer(): void
    {
        $export = <<<'PROM'
            frankenphp_total_threads 8
            frankenphp_busy_threads 1
            caddy_http_requests_total{handler="php",server="srv0"} 40
            caddy_http_requests_total{handler="php",server="srv1"} 2
            caddy_http_requests_total{handler="file_server",server="srv0"} 900
            caddy_http_requests_total{server="srv0",handler="subroute"} 942
            caddy_http_request_duration_seconds_bucket{code="200",handler="php",method="GET",server="srv0",le="+Inf"} 39
            caddy_http_request_duration_seconds_sum{code="200",handler="php",method="GET",server="srv0"} 1.5
            caddy_http_request_duration_seconds_count{code="200",handler="php",method="GET",server="srv0"} 39
            caddy_http_request_duration_seconds_sum{code="500",handler="php",method="POST",server="srv1"} 0.25
            caddy_http_request_duration_seconds_count{code="500",handler="php",method="POST",server="srv1"} 2
            caddy_http_request_duration_seconds_sum{code="200",handler="file_server",method="GET",server="srv0"} 7
            caddy_http_request_duration_seconds_count{code="200",handler="file_server",method="GET",server="srv0"} 900
            caddy_http_request_duration_seconds_sum{code="200",handler="phpx",method="GET",server="srv0"} NaN
            process_resident_memory_bytes 6.5536e+07
            process_start_time_seconds 1.77990004025e+09
            PROM;

        $payload = (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher($export)))->collect();

        self::assertSame(
            ['started_at' => 1_779_900_040, 'memory' => 65_536_000, 'requests' => 42, 'request_seconds' => 1.75, 'timed_requests' => 41],
            array_intersect_key($payload, ['started_at' => 0, 'memory' => 0, 'requests' => 0, 'request_seconds' => 0, 'timed_requests' => 0]),
        );
    }

    public function testAnExportWithoutTheProcessNorARequestLeavesThemUnknown(): void
    {
        $export = <<<'PROM'
            frankenphp_total_threads 8
            frankenphp_busy_threads 0
            process_start_time_seconds soon
            process_resident_memory_bytes -1
            caddy_http_requests_total{handler="php",server="srv0"} many
            PROM;

        $payload = (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher($export)))->collect();

        self::assertSame(
            ['mode' => 'classic', 'busy_threads' => 0, 'total_threads' => 8, 'queue_depth' => null, 'workers' => [], 'started_at' => null, 'memory' => null, 'requests' => null, 'request_seconds' => null, 'timed_requests' => null],
            $payload,
        );
    }

    public function testAWorkerThatNeverCrashedNorQueuedCountsZero(): void
    {
        $export = <<<'PROM'
            frankenphp_total_threads 8
            frankenphp_busy_threads 4
            frankenphp_queue_depth 0
            frankenphp_total_workers{worker="/app/public/index.php"} 4
            frankenphp_ready_workers{worker="/app/public/index.php"} 4
            frankenphp_worker_request_count{worker="/app/public/index.php"} 12
            frankenphp_worker_request_time{worker="/app/public/index.php"} 1.5
            PROM;

        $payload = (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher($export)))->collect();

        self::assertSame([[
            'name' => '/app/public/index.php',
            'total_workers' => 4,
            'worker_request_time' => 1.5,
            'worker_request_count' => 12,
            'ready_workers' => 4,
            'busy_workers' => 0,
            'worker_crashes' => 0,
            'worker_restarts' => 0,
            'worker_queue_depth' => 0,
        ]], $payload['workers']);
    }

    public function testItReadsTheClassicMode(): void
    {
        $fetcher = new FakeUrlFetcher(self::export('classic'));
        $payload = (new FrankenPhpMetricsCollector(self::ENDPOINT, $fetcher))->collect();

        self::assertSame(WebServerPayloads::frankenphpClassic(), $payload);
        self::assertSame(1, $fetcher->calls, 'one request reads the threads, the process and the requests of Caddy');
    }

    public function testItGivesNoVersion(): void
    {
        $payload = (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher(self::export('worker'))))->collect();

        self::assertArrayNotHasKey('version', $payload);
    }

    public function testCaddyMetricsWithoutFrankenPhpAreAMissingPrerequisite(): void
    {
        $e = Failures::thrownBy(static fn() => (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher(self::export('caddy-only'))))->collect());

        self::assertContains(MissingPrerequisiteException::class, Failures::causes($e));
        self::assertSame(self::MESSAGE, $e->getMessage());
    }

    public function testAnUnreachableEndpointStaysUnreachable(): void
    {
        $reader = new UnreachableServerException('Nothing answered at http://localhost:2019/metrics: Connection refused');

        $e = Failures::thrownBy(static fn() => (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher(null, $reader)))->collect());

        self::assertContains(UnreachableServerException::class, Failures::causes($e));
        self::assertNotContains(MissingPrerequisiteException::class, Failures::causes($e));
        self::assertSame(self::MESSAGE, $e->getMessage());
        self::assertSame($reader, $e->getPrevious());
    }

    public function testAMissingPrerequisiteOfTheReaderStaysOne(): void
    {
        $reader = new MissingPrerequisiteException('http://localhost:2019/metrics answered HTTP 404: it is not a status page.');

        $e = Failures::thrownBy(static fn() => (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher(null, $reader)))->collect());

        self::assertContains(MissingPrerequisiteException::class, Failures::causes($e));
        self::assertSame($reader, $e->getPrevious());
    }

    public function testItRunsNoCommand(): void
    {
        $trap = new CommandTrap('frankenphp');

        try {
            (new FrankenPhpMetricsCollector(self::ENDPOINT, new FakeUrlFetcher(self::export('classic'))))->collect();
            $started = $trap->started();
        } finally {
            $trap->release();
        }

        self::assertFalse($started);
    }

    public function testTheModeIsReadAgainAtEachCollect(): void
    {
        $fetcher = new FakeUrlFetcher(self::export('caddy-only'));
        $collector = new FrankenPhpMetricsCollector(self::ENDPOINT, $fetcher);
        Failures::thrownBy(static fn() => $collector->collect());

        $fetcher->content = self::export('worker');

        self::assertSame('worker', $collector->collect()['mode']);
    }

    private static function export(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__) . '/Fixtures/FrankenPhp/metrics-' . $name . '.prom');
    }
}
