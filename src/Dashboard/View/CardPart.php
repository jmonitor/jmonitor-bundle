<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** One of the tables that share the card of a composed screen. */
final class CardPart
{
    /**
     * @param string       $id    what its sort is kept under
     * @param ?DigestTable $table null while it has no row, or is not read yet
     * @param ?DigestFace  $face  what it shows in place of its table once the page is read from afar
     * @param ?string      $far   what its head adds then
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly ?DigestTable $table = null,
        public readonly ?DigestFace $face = null,
        public readonly ?string $far = null,
    ) {}
}
