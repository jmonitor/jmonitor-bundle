<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * A word in the head of a card, such as "Enabled": a value, not the severity of a check.
 */
final class ValueBadge
{
    /**
     * @param 'ok'|'warn'|'bad'|null $tone null for a word that is neither good nor bad
     */
    public function __construct(
        public readonly string $text,
        public readonly ?string $tone = null,
        public readonly ?string $hint = null,
    ) {}
}
