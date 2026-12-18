<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** One of the cards a composed screen has on the Overview, drawn as a face. */
final class CardPart
{
    /**
     * @param string       $id    what its sort is kept under
     * @param ?DigestTable $table the rows and the sorts of its face; null while it has no row, or is not read yet
     * @param ?string      $far   what its head says it counts
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly DigestFace $face,
        public readonly ?DigestTable $table = null,
        public readonly ?string $far = null,
    ) {}
}
