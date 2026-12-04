<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ComponentTile
{
    /**
     * @param string                      $id      "mysql.main", the component and its instance
     * @param 'ok'|'warn'|'bad'|'unknown' $verdict
     * @param list<Vital>                 $figures
     * @param list<ComponentLine>         $lines   the worst first
     * @param ?string                     $path    the JMonitor path of its detail
     * @param array<string, string>       $query   what the link to its detail carries
     * @param ?string                     $hint    read on hover
     * @param bool                        $reading its figures were never read yet
     * @param ?int                        $readAt  Unix timestamp of the data shown
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $verdict,
        public readonly array $figures = [],
        public readonly array $lines = [],
        public readonly ?string $version = null,
        public readonly ?string $path = null,
        public readonly array $query = [],
        public readonly ?string $hint = null,
        public readonly bool $reading = false,
        public readonly ?int $readAt = null,
    ) {}

    /**
     * The tone of its dot: the one of its first line, else its verdict.
     *
     * @return 'ok'|'warn'|'bad'|'unknown'
     */
    public function tone(): string
    {
        return $this->lines[0]->tone ?? $this->verdict;
    }
}
