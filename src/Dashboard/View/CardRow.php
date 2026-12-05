<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class CardRow
{
    /**
     * @param string                      $id       the id of its link, as "jm-<id>": made of what it leads to, never of its rank or its value
     * @param 'ok'|'warn'|'bad'|'unknown' $tone     told by its dot
     * @param ?string                     $detail   shown in grey after its name, cut to its width and whole on hover
     * @param bool                        $reading  says Reading… under its name
     * @param ?string                     $path     the JMonitor path it leads to, a link only while that screen is available
     * @param array<string, string>       $query    what its link carries
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $tone,
        public readonly ?string $detail = null,
        public readonly ?string $value = null,
        public readonly bool $reading = false,
        public readonly ?string $path = null,
        public readonly array $query = [],
    ) {}
}
