<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** A line of a digest without a table: a name, then its tag or, without one, a value. */
final class DigestLine
{
    public function __construct(
        public readonly string $name,
        public readonly string $value,
        public readonly ?Tag $tag = null,
    ) {}
}
