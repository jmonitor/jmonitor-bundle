<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class NameList
{
    /**
     * @param list<string> $names
     * @param bool         $mono   names of files or settings
     * @param bool         $inline written one after the other, separated by commas
     */
    public function __construct(
        public readonly array $names,
        public readonly bool $mono = false,
        public readonly bool $inline = false,
    ) {}
}
