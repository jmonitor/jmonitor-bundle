<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** A line of a digest: a name, then its worst tag or, without one, a value. */
final class DigestLine
{
    private function __construct(
        public readonly Cell $name,
        public readonly ?Tag $tag,
        public readonly ?string $label,
        public readonly ?string $value,
    ) {}

    public static function tagged(Cell $name, Tag $tag): self
    {
        return new self($name, $tag, null, null);
    }

    /** @param ?string $label what the value measures, in grey before it */
    public static function valued(Cell $name, string $value, ?string $label = null): self
    {
        return new self($name, null, $label, $value);
    }

    /** @param list<Tag> $tags the worst first */
    public static function of(Cell $name, array $tags, string $value, ?string $label = null): self
    {
        return isset($tags[0]) ? self::tagged($name, $tags[0]) : self::valued($name, $value, $label);
    }
}
