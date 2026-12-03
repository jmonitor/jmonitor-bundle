<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\DependencyInjection;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
use Jmonitor\JmonitorBundle\JmonitorBundle;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Tests\Dashboard\FixedReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ApplicationChecksRegistrationTest extends TestCase
{
    private const NOW = 1800000000;
    private const METRICS = [
        Metric::REQUEST_STATUS_PREFIX . '5xx',
        Metric::REQUEST_SLOW,
        Metric::QUERY_SLOW,
        Metric::NPLUS1_CALLS,
        Metric::HTTP_FAILED,
        Metric::HTTP_STATUS_PREFIX . '4xx',
        Metric::HTTP_STATUS_PREFIX . '5xx',
        Metric::CACHE_HIT,
        Metric::CACHE_MISS,
        Metric::MESSAGE_FAILED,
        Metric::TASK_FAILED,
        Metric::COMMAND_FAILED,
    ];
    private const IDS = [
        'requests.server_errors',
        'requests.slow',
        'queries.slow',
        'queries.repeated',
        'http.failures',
        'http.errors',
        'cache.low_hit_rate',
        'messages.failed',
        'tasks.failed',
        'commands.failed',
    ];

    public function testTheTenChecksAreRegisteredInOrder(): void
    {
        $checks = $this->checks([]);
        $reader = new FixedReader(
            totals: array_fill_keys(self::METRICS, new MetricValue(1, 0.0, 0.0)),
            keyTotals: [Metric::CACHE_MISS => [md5('cache.app') => new MetricValue(20, 0.0, 0.0)]],
        );

        $raised = $checks->raised($reader, Period::OneHour, self::NOW);

        static::assertSame([self::METRICS], array_column($reader->totalRequests, 2));
        static::assertSame([[Metric::CACHE_HIT, Metric::CACHE_MISS]], $reader->keyedRequests);
        static::assertSame(self::IDS, array_values(array_filter(self::IDS, $raised->has(...))));
        static::assertSame(
            [
                'requests' => ['1 server error', '1 slow request'],
                'queries' => ['1 slow query', 'Repeated queries (N+1)'],
                'cache' => ['Low cache hit rate'],
                'http' => ['1 call without an answer', '2 error responses'],
                'background' => ['1 message failed', '1 scheduled run failed', '1 command run failed'],
            ],
            array_map(static fn(string $screen): array => array_map(static fn(CardMessage $message): string => $message->text, $checks->messages($raised, $screen)), ['requests' => 'requests', 'queries' => 'queries', 'cache' => 'cache', 'http' => 'http', 'background' => 'background']),
        );
    }

    public function testTheChecksOfQueriesStayWhileSqlRecordingIsOff(): void
    {
        $checks = $this->checks(['recording' => ['sql' => ['enabled' => false]]]);
        $reader = new FixedReader();

        $checks->raised($reader, Period::OneHour, self::NOW);

        static::assertSame([self::METRICS], array_column($reader->totalRequests, 2));
    }

    /** @param array<string, mixed> $config */
    private function checks(array $config): ApplicationChecks
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.project_dir', '/srv/app');
        $container->setParameter('kernel.bundles', []);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $bundle = new JmonitorBundle();
        $bundle->getContainerExtension()?->load([$config], $container);
        $bundle->build($container);
        $container->getDefinition(ApplicationChecks::class)->setPublic(true);
        $container->compile();

        $checks = $container->get(ApplicationChecks::class);
        static::assertInstanceOf(ApplicationChecks::class, $checks);

        return $checks;
    }
}
