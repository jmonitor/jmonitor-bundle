<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** What a card shows in place of a table: its first rows, drawn. */
final class DigestFace
{
    public const AVATARS = 'avatars';
    public const GAUGES = 'gauges';
    public const TILES = 'tiles';
    public const NEXT = 'next';
    public const LINES = 'lines';

    /**
     * @param self::*        $kind
     * @param list<FaceItem> $items    none while its card has no row, or is not read yet
     * @param ?string        $figure   the total it opens on
     * @param string         $label    what that total counts
     * @param bool           $optional whether its card also renders its table, which the reader can choose in its place
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $items = [],
        public readonly ?string $figure = null,
        public readonly string $label = '',
        public readonly bool $optional = false,
    ) {}

    /** Whether its card is half as high as the others, and shares its column with another short one. */
    public function isShort(): bool
    {
        return $this->kind === self::GAUGES || $this->kind === self::TILES;
    }
}
