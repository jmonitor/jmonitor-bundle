<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ComponentPill
{
    /**
     * @param string                      $id      names its link, as "jm-component-<id>"
     * @param 'ok'|'warn'|'bad'|'unknown' $tone    the worst of its instances
     * @param ?string                     $version left out when its instances do not share it
     * @param ?string                     $hint    what its worst check says, or else its informative ones, read on hover and by a screen reader
     * @param bool                        $reading it was never read yet
     * @param ?string                     $path    the JMonitor path of its detail
     * @param array<string, string>       $query   what its link carries
     * @param bool                        $info    it is healthy and raises informative checks
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $tone,
        public readonly ?string $version = null,
        public readonly ?string $hint = null,
        public readonly bool $reading = false,
        public readonly ?string $path = null,
        public readonly array $query = [],
        public readonly bool $info = false,
    ) {}
}
