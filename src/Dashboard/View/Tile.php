<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Storage\Read\Series;

final class Tile
{
    public const NO_VALUE = '—';

    /**
     * @param string     $definition what the figure means, read on hover
     * @param ?Series    $series     its count in each bucket of the period
     * @param ?string    $sort       the sort of the table of the screen it leads to, in descending order, while it carries a tag
     * @param ?string    $table      the id of the table of the page it leads to, in place of the first one, while it carries a tag; in a section, it leads to the top of the section
     * @param ?CheckLine $check      the check its value raises
     * @param ?float     $share      from 0 to 1, when its value is a share
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly string $definition = '',
        public readonly ?Tag $tag = null,
        public readonly ?Series $series = null,
        public readonly ?string $sort = null,
        public readonly ?string $table = null,
        public readonly ?CheckLine $check = null,
        public readonly ?float $share = null,
    ) {}

    public function isMuted(): bool
    {
        return $this->value === '0' || $this->value === self::NO_VALUE;
    }

    /**
     * @param list<?CheckLine> $checks
     *
     * @return 'ok'|'warn'|'bad' the tone of the worst of them
     */
    public static function worstTone(array $checks): string
    {
        $tone = 'ok';

        foreach ($checks as $check) {
            if ($check?->tone === 'bad') {
                return 'bad';
            }

            if ($check !== null) {
                $tone = 'warn';
            }
        }

        return $tone;
    }
}
