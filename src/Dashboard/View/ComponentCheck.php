<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ComponentCheck
{
    /**
     * @param string              $id    the id of the check, such as "php.opcache_memory"
     * @param string              $word  the name of its tone, always written
     * @param 'bad'|'warn'|'info' $tone
     * @param ?string             $cause the technical reason of a failure
     * @param ?string             $age   how old the data it judges is
     */
    public function __construct(
        public readonly string $id,
        public readonly string $word,
        public readonly string $tone,
        public readonly string $title,
        public readonly string $explanation,
        public readonly ?string $cause = null,
        public readonly ?string $age = null,
    ) {}
}
