<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** The raised checks of the page, counted in the top bar and listed under it. */
final class Alerts
{
    /** @param non-empty-list<Alert> $alerts the critical ones first */
    private function __construct(
        public readonly array $alerts,
    ) {}

    /** @param list<Alert> $alerts in the order of the page */
    public static function of(array $alerts): ?self
    {
        if ($alerts === []) {
            return null;
        }

        usort($alerts, static fn(Alert $a, Alert $b): int => ($a->tone === 'bad' ? 0 : 1) <=> ($b->tone === 'bad' ? 0 : 1));

        return new self($alerts);
    }

    /** @return list<array{tone: 'bad'|'warn', count: int, words: string, mention: string}> the critical one first, none at zero */
    public function counts(): array
    {
        $critical = \count(array_filter($this->alerts, static fn(Alert $alert): bool => $alert->tone === 'bad'));
        $warning = \count($this->alerts) - $critical;
        $counts = [];

        if ($critical > 0) {
            $counts[] = self::count('bad', $critical, 'critical');
        }

        if ($warning > 0) {
            $counts[] = self::count('warn', $warning, $warning === 1 ? 'warning' : 'warnings');
        }

        return $counts;
    }

    /** Such as "3 critical · 2 warnings". */
    public function mention(): string
    {
        return implode(' · ', array_column($this->counts(), 'mention'));
    }

    /**
     * @param 'bad'|'warn' $tone
     *
     * @return array{tone: 'bad'|'warn', count: int, words: string, mention: string}
     */
    private static function count(string $tone, int $count, string $words): array
    {
        return ['tone' => $tone, 'count' => $count, 'words' => $words, 'mention' => $count . ' ' . $words];
    }
}
