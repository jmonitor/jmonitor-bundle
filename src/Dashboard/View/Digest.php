<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** What a screen of the application says on the page: its tone, a few figures and its first rows, or the cards of its sections. */
final class Digest
{
    public const MAX_LINES = 5;
    private const NONE = 'Nothing recorded';

    /** Whether one of its figures draws its curve. */
    public readonly bool $curve;

    /**
     * @param string                   $id     the id of the screen it opens
     * @param 'ok'|'warn'|'bad'        $tone
     * @param list<list<DigestFigure>> $groups its figures, a rule between two groups
     * @param bool                     $empty  whether its screen recorded nothing in the period
     * @param list<Alert>              $alerts the checks of its screen that its figures raise
     * @param string                   $none   what it says when it has no table
     * @param list<CardPart>           $parts  the cards it is made of, in place of its own
     * @param ?string                  $far    what its head adds: what a face counts, or what goes with a curve once the page is read from afar
     * @param ?DigestFace              $face   what it shows in place of its table
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $tone,
        public readonly array $groups,
        public readonly bool $empty = false,
        public readonly array $alerts = [],
        public readonly string $none = self::NONE,
        public readonly ?DigestTable $table = null,
        public readonly array $parts = [],
        public readonly ?string $far = null,
        public readonly ?DigestFace $face = null,
    ) {
        $this->curve = array_filter(array_merge(...$groups), static fn(DigestFigure $figure): bool => $figure->series !== null) !== [];
    }
}
