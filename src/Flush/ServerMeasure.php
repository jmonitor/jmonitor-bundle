<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Flush;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Stack\Collector\ProcSystemAdapter;
use Jmonitor\JmonitorBundle\Stack\WebNode;

/**
 * The CPU, the memory and the disk of the web server, taken at each flush.
 */
final class ServerMeasure
{
    public function __construct(
        private readonly WebNode $node,
        private readonly bool $enabled = true,
        private readonly ProcSystemAdapter $adapter = new ProcSystemAdapter(),
        private readonly string $osFamily = \PHP_OS_FAMILY,
        private readonly string $disk = '/',
    ) {}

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

        $load = \function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [])[0] ?? null : null;
        $cores = $this->adapter->getCoreCount();
        if ($load !== null && $cores !== null && $cores > 0) {
            $values[Metric::SYSTEM_CPU] = $load / $cores * 100;
        }

        $total = $this->adapter->getTotalMemory();
        $available = $this->adapter->getAvailableMemory();
        if ($total !== null && $total > 0 && $available !== null) {
            $values[Metric::SYSTEM_MEMORY] = max(0, $total - $available) / $total * 100;
        }

        $space = $this->adapter->getDiskTotalSpace($this->disk);
        if ($space > 0) {
            $values[Metric::SYSTEM_DISK] = max(0, $space - $this->adapter->getDiskFreeSpace($this->disk)) / $space * 100;
        }

        return array_filter($values, is_finite(...));
    }
}
