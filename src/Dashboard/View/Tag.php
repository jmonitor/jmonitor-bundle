<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Tag
{
    /**
     * @param 'warn'|'bad' $tone
     * @param ?string      $path  the screen it leads to
     * @param ?string      $table the id of the table it leads to, on the screen of its path or else on the current page
     * @param ?string      $href  the address it leads to, out of the page
     * @param ?string      $hint  read on hover and by a screen reader
     * @param bool         $whole it asks for the whole of the table it leads to, which may only show its first rows
     */
    public function __construct(
        public readonly string $text,
        public readonly string $tone,
        public readonly ?string $path = null,
        public readonly ?string $table = null,
        public readonly ?string $href = null,
        public readonly ?string $hint = null,
        public readonly bool $whole = false,
    ) {}
}
