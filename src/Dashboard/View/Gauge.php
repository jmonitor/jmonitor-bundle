<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A share drawn as a half circle, its value in the middle and its label under it.
 */
final class Gauge
{
    /**
     * @param ?float                   $percent drawn between 0 and 100
     * @param 'ok'|'warn'|'bad'|'info' $tone    ok when a check judges it and lets it pass, info when no check judges it
     * @param ?string                  $word    what its tone means, under a judged gauge
     * @param ?string                  $detail  such as "55 MB / 128 MB"
     * @param ?string                  $hint    read on hover
     * @param bool                     $titled  its card names it: its label is only read by a screen reader
     * @param list<?float>             $curve   its average in each bucket of the period, drawn in place of its share
     * @param ?string                  $span    the period of its curve, such as 1h
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly ?float $percent,
        public readonly string $tone,
        public readonly ?string $word = null,
        public readonly ?string $detail = null,
        public readonly ?string $hint = null,
        public readonly bool $titled = false,
        public readonly array $curve = [],
        public readonly ?string $span = null,
    ) {}

    /**
     * @param list<?float> $curve
     */
    public function withCurve(array $curve, ?string $span): self
    {
        return new self($this->label, $this->value, $this->percent, $this->tone, $this->word, $this->detail, $this->hint, $this->titled, $curve, $span);
    }

    public function isMissing(): bool
    {
        return $this->value === Tile::NO_VALUE;
    }
}
