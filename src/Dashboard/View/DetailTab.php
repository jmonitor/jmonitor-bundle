<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class DetailTab
{
    /**
     * @param list<Gauge|FigureList|BigValue|NameList> $parts
     * @param ?int                                     $count shown beside its title
     */
    public function __construct(
        public readonly string $title,
        public readonly array $parts,
        public readonly ?int $count = null,
    ) {}
}
