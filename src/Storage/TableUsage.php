<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage;

final class TableUsage
{
    /**
     * @param bool $estimated whether the database estimates its rows rather than counting them
     * @param ?int $bytes     the room the table and its indexes take, null when the database does not tell it
     */
    public function __construct(
        public readonly string $name,
        public readonly int $rows,
        public readonly bool $estimated,
        public readonly ?int $bytes,
    ) {}
}
