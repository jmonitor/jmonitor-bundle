<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ServerCard
{
    /**
     * @param 'ok'|'warn'|'bad'|'unknown' $tone    told by its dot
     * @param list<Gauge>                 $gauges
     * @param ?string                     $system  such as "Debian GNU/Linux 13"
     * @param bool                        $reading it was never read yet
     * @param ?string                     $reason  why it could not be read, shown instead of its gauges
     * @param ?string                     $path    the JMonitor path of its detail
     * @param ?int                        $readAt  Unix timestamp of the data shown
     */
    public function __construct(
        public readonly string $tone,
        public readonly array $gauges = [],
        public readonly ?string $system = null,
        public readonly bool $reading = false,
        public readonly ?string $reason = null,
        public readonly ?string $path = null,
        public readonly ?int $readAt = null,
    ) {}
}
