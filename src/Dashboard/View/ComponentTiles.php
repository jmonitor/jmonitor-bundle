<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ComponentTiles
{
    /**
     * @param list<ComponentTile>   $tiles
     * @param ?string               $more   what was left out, as a sentence
     * @param list<AbsentComponent> $absent the components looked for and not found
     */
    public function __construct(
        public readonly array $tiles,
        public readonly ?string $more = null,
        public readonly array $absent = [],
    ) {}
}
