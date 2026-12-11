<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** A raised check, as the list of the top bar tells it. */
final class Alert
{
    /**
     * @param 'bad'|'warn'          $tone
     * @param string                $source the card or the component it belongs to
     * @param string                $path   the JMonitor path of the modal that details it
     * @param array<string, string> $query  what its link carries
     * @param ?string               $anchor what its link shows in that modal
     */
    public function __construct(
        public readonly string $id,
        public readonly string $tone,
        public readonly string $headline,
        public readonly string $source,
        public readonly string $path,
        public readonly array $query = [],
        public readonly ?string $anchor = null,
    ) {}
}
