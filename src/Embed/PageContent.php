<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Embed;

final class PageContent
{
    /**
     * @param list<string>          $stylesheets
     * @param list<string>          $scripts
     * @param array<string, string> $headers
     * @param string                $actions the period, the actions and Live, for a host that shows them in its own header
     * @param string                $version the version of the bundle, which opens the details of JMonitor, for the same host
     * @param string                $alerts  the counters of the raised checks and their list, for the same host
     */
    public function __construct(
        public readonly string $html,
        public readonly string $title,
        public readonly array $stylesheets,
        public readonly array $scripts,
        public readonly array $headers,
        public readonly string $actions = '',
        public readonly string $version = '',
        public readonly string $alerts = '',
    ) {}
}
