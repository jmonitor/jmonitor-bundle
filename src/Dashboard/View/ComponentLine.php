<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ComponentLine
{
    /**
     * @param string                 $id    the id of its check, such as "php.opcache_memory"
     * @param string                 $word  the name of its tone, always written
     * @param 'bad'|'warn'|'unknown' $tone
     * @param ?string                $cause the technical reason, read on hover and by a screen reader
     */
    public function __construct(
        public readonly string $id,
        public readonly string $word,
        public readonly string $tone,
        public readonly string $title,
        public readonly ?string $cause = null,
    ) {}
}
