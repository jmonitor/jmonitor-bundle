<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Dashboard\Check\CheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;

/**
 * A check that is another one with a severity of its own.
 */
final class OtherSeverityCheck implements CheckInterface
{
    public function __construct(
        private readonly CheckInterface $check,
        private readonly Severity $severity,
    ) {}

    public function id(): string
    {
        return $this->check->id();
    }

    public function severity(): Severity
    {
        return $this->severity;
    }

    public function screen(): string
    {
        return $this->check->screen();
    }

    public function screenLabel(): string
    {
        return $this->check->screenLabel();
    }

    public function metrics(): array
    {
        return $this->check->metrics();
    }

    public function headline(array $totals): string
    {
        return $this->check->headline($totals);
    }
}
