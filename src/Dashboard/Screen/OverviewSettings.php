<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The settings of the bundle that change what the screens show, each with the key that sets it.
 */
final class OverviewSettings
{
    private const EASYADMIN = 'Jmonitor\\JmonitorBundle\\EasyAdmin\\';
    private const STANDALONE = 'Jmonitor\\JmonitorBundle\\Controller\\';

    /**
     * @param list<string>       $ignoredChecks
     * @param array<string, int> $slowRoutes route name or pattern => its own threshold, in ms
     */
    public function __construct(
        private readonly bool $recording,
        private readonly int $flushInterval,
        private readonly int $retention,
        private readonly string $connection,
        private readonly int $slowRequest,
        private readonly int $slowQuery,
        private readonly int $nPlusOne,
        private readonly ?string $dashboardPermission,
        private readonly ?string $easyAdminPermission,
        private readonly array $ignoredChecks,
        private readonly ?RequestStack $requests = null,
        private readonly array $slowRoutes = [],
    ) {}

    /**
     * The permission is the one of the host that shows the page: the standalone page or EasyAdmin; another host
     * checks its own.
     *
     * @param bool $storage false when there is no connection to store the metrics in
     *
     * @return list<CardSetting>
     */
    public function settings(bool $storage = true): array
    {
        $ignored = \count($this->ignoredChecks);
        $kept = Period::kept($this->retention);

        return array_values(array_filter([
            new CardSetting('Recording', $this->recording ? 'on, flushed every ' . Format::number($this->flushInterval) . ' s' : 'off', 'jmonitor.recording.enabled, jmonitor.recording.flush_interval'),
            new CardSetting('Kept for', self::retention($kept === [] ? $this->retention : end($kept)->value), 'jmonitor.storage.retention'),
            new CardSetting('Storage', $storage ? $this->connection : 'none', 'jmonitor.storage.connection'),
            new CardSetting('Slow request', 'from ' . Format::number($this->slowRequest) . ' ms', 'jmonitor.recording.slow_threshold'),
            $this->slowRoutes(),
            new CardSetting('Slow query', 'from ' . Format::number($this->slowQuery) . ' ms', 'jmonitor.recording.sql.slow_threshold'),
            new CardSetting('N+1', 'from ' . Format::number($this->nPlusOne) . ' runs', 'jmonitor.recording.sql.n_plus_one_threshold'),
            $this->permission(),
            new CardSetting('Ignored checks', $ignored === 0 ? 'none' : Format::number($ignored), 'jmonitor.ignore_checks' . ($ignored === 0 ? '' : ': ' . implode(', ', $this->ignoredChecks))),
        ]));
    }

    private function slowRoutes(): ?CardSetting
    {
        if ($this->slowRoutes === []) {
            return null;
        }

        $routes = array_map(static fn(string|int $route, int $threshold): string => $route . ' from ' . Format::number($threshold) . ' ms', array_keys($this->slowRoutes), $this->slowRoutes);

        return new CardSetting('Slow routes', Format::number(\count($routes)), 'jmonitor.recording.slow_routes: ' . implode(', ', $routes));
    }

    private function permission(): ?CardSetting
    {
        $controller = $this->requests?->getMainRequest()?->attributes->get('_controller');
        $controller = \is_array($controller) ? ($controller[0] ?? null) : $controller;
        $controller = \is_string($controller) ? $controller : '';

        [$key, $permission] = match (true) {
            str_starts_with($controller, self::EASYADMIN) => ['jmonitor.easyadmin.permission', $this->easyAdminPermission ?? 'access_control only'],
            str_starts_with($controller, self::STANDALONE) => ['jmonitor.dashboard.permission', $this->dashboardPermission ?? 'debug mode only'],
            default => [null, null],
        };

        return $key === null ? null : new CardSetting('Permission', $permission, $key);
    }

    private static function retention(int $seconds): string
    {
        if ($seconds % 86_400 === 0) {
            $days = intdiv($seconds, 86_400);

            return $days === 1 ? '1 day' : Format::number($days) . ' days';
        }

        $hours = (int) round($seconds / 3_600);

        return $hours === 1 ? '1 hour' : Format::number($hours) . ' hours';
    }
}
