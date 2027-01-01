<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Tab
{
    /**
     * @param string                      $id      names its link, as "jm-tab-<id>", and its icon
     * @param 'ok'|'warn'|'bad'|'unknown' $tone    told by its dot
     * @param string                      $path    the JMonitor path of its page
     * @param bool                        $pinned  the browser keeps it in the row
     * @param bool                        $current its page is the one displayed
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $tone,
        public readonly string $path,
        public readonly bool $pinned = false,
        public readonly bool $current = false,
    ) {}
}
