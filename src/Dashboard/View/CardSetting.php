<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class CardSetting
{
    /**
     * @param ?string $hint read on hover
     * @param ?Mark   $mark shown after its value
     * @param ?string $link the address its mark leads to
     */
    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly ?string $hint = null,
        public readonly ?Mark $mark = null,
        public readonly ?string $link = null,
    ) {}
}
