<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** What a screen of the application says on the page: its tone, a few figures and its first lines. */
final class Digest
{
    public const MAX_LINES = 3;

    /** @var list<DigestLine> */
    public readonly array $lines;

    /**
     * @param string                   $id     the id of the screen it opens
     * @param 'ok'|'warn'|'bad'        $tone
     * @param list<list<DigestFigure>> $groups its figures, a rule between two groups
     * @param list<DigestLine>         $lines  the first ones are kept
     * @param bool                     $empty  whether its screen recorded nothing in the period
     * @param list<string>             $names  the name of each group, by its rank, when its figures need one
     * @param list<Alert>              $alerts the checks of its screen that its figures raise
     * @param ?int                     $top    the number of lines it keeps of a longer list, said beside its title
     * @param ?string                  $none   what it says when it has neither figure nor line
     * @param ?DigestTable             $table  in place of its lines
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $tone,
        public readonly array $groups,
        array $lines = [],
        public readonly bool $empty = false,
        public readonly array $names = [],
        public readonly array $alerts = [],
        public readonly ?int $top = null,
        public readonly ?string $none = null,
        public readonly ?DigestTable $table = null,
    ) {
        $this->lines = \array_slice($lines, 0, self::MAX_LINES);
    }
}
