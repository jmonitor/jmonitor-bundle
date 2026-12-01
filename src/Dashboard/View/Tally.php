<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Tally
{
    /**
     * @param list<TallyFigure> $figures
     * @param ?string           $status     the word shown in place of the figures
     * @param 'warn'|'bad'|null $tone       the tone of the tag, which frames the tally; null for a tag without tone
     * @param string            $definition read on hover; a screen reader hears it after a tag that carries a tone
     */
    public function __construct(
        public readonly string $label,
        public readonly array $figures = [],
        public readonly ?string $status = null,
        public readonly ?string $tag = null,
        public readonly ?string $tone = null,
        public readonly string $definition = '',
    ) {}
}
