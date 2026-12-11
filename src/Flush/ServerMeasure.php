<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Flush;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Stack\Collector\ProcSystemAdapter;
use Jmonitor\JmonitorBundle\Stack\WebNode;

/**
 * The CPU and the memory of the web server, as the card of the server shows them, taken at each flush.
 */
final class ServerMeasure
{
    public function __construct(
        private readonly WebNode $node,
        private readonly bool $enabled = true,
        private readonly ProcSystemAdapter $adapter = new ProcSystemAdapter(),
        private readonly string $osFamily = \PHP_OS_FAMILY,
    ) {}

    /**
     * The key of the measures: the name of the web server.
     */
    public function key(): string
    {
        return $this->node->name ?? '';
    }

    /**
     * @return array<string, float> metric type => percent, without what could not be read
     */
    public function take(): array
    {
        if (!$this->enabled || $this->osFamily !== 'Linux') {
            return [];
        }

        $this->adapter->reset();
        $values = [];

        $load = $this->adapter->getLoad1();
        $cores = $this->adapter->getCoreCount();
        if ($load !== null && $cores !== null && $cores > 0) {
            $values[Metric::SYSTEM_CPU] = $load / $cores * 100;
        }

        $total = $this->adapter->getTotalMemory();
        $available = $this->adapter->getAvailableMemory();
        if ($total !== null && $total > 0 && $available !== null) {
            $values[Metric::SYSTEM_MEMORY] = max(0, $total - $available) / $total * 100;
        }

        return array_filter($values, is_finite(...));
    }
}
