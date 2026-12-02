<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Vital
{
    public const READING = 'Reading…';

    public function __construct(
        public readonly string $label,
        public readonly string $value,
        public readonly ?string $hint = null,
    ) {}

    public function isMissing(): bool
    {
        return $this->value === Tile::NO_VALUE;
    }

    public function isReading(): bool
    {
        return $this->value === self::READING;
    }

    public function isRead(): bool
    {
        return !$this->isMissing() && !$this->isReading();
    }

    public function isMuted(): bool
    {
        return $this->value === '0' || !$this->isRead();
    }
}
