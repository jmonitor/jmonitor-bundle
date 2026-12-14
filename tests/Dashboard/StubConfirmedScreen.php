<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ConfirmedActionScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\DetailScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Confirmation;

final class StubConfirmedScreen implements BlockScreenInterface, DetailScreenInterface, ConfirmedActionScreenInterface
{
    /** @param array<string, Confirmation|\Throwable|null> $confirmations */
    public function __construct(private readonly array $confirmations) {}

    public function id(): string
    {
        return 'confirmed';
    }

    public function label(): string
    {
        return 'Confirmed';
    }

    public function heading(): string
    {
        return 'Stub heading';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function blocks(ScreenRequest $request): array
    {
        return [];
    }

    public function actions(): array
    {
        return array_combine(array_keys($this->confirmations), array_map(ucfirst(...), array_keys($this->confirmations)));
    }

    public function confirmation(string $action): ?Confirmation
    {
        $confirmation = $this->confirmations[$action] ?? null;

        if ($confirmation instanceof \Throwable) {
            throw $confirmation;
        }

        return $confirmation;
    }

    public function run(string $action): void {}
}
