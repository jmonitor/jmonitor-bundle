<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A count marked on a share bar by a tick, such as the highest one reached, and named in its legend.
 */
final class ShareTick
{
    /**
     * @param int     $count where it stands, in what the parts count
     * @param string  $value its count, as it is written
     * @param ?string $hint  read on hover
     * @param ?Mark   $mark  a word beside it, in its tone
     */
    public function __construct(
        public readonly string $label,
        public readonly int $count,
        public readonly string $value,
        public readonly ?string $hint = null,
        public readonly ?Mark $mark = null,
    ) {}
}
