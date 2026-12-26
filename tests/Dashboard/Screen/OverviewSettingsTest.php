<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewSettings;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class OverviewSettingsTest extends TestCase
{
    private const STANDALONE = 'Jmonitor\JmonitorBundle\Controller\DashboardController::index';
    private const EASYADMIN = 'Jmonitor\JmonitorBundle\EasyAdmin\JmonitorController::page';

    public function testTheDefaultsWithTheKeyOfEachOnHover(): void
    {
        $settings = (new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, null, null, [], self::host(self::STANDALONE)))->settings();

        static::assertEquals([
            new CardSetting('Recording', 'on, flushed every 10 s', 'jmonitor.recording.enabled, jmonitor.recording.flush_interval'),
            new CardSetting('Kept for', '7 days', 'jmonitor.storage.retention'),
            new CardSetting('Storage', 'default', 'jmonitor.storage.connection'),
            new CardSetting('Slow request', 'from 1,000 ms', 'jmonitor.recording.slow_threshold'),
            new CardSetting('Slow query', 'from 100 ms', 'jmonitor.recording.sql.slow_threshold'),
            new CardSetting('N+1', 'from 10 runs', 'jmonitor.recording.sql.n_plus_one_threshold'),
            new CardSetting('Permission', 'debug mode only', 'jmonitor.dashboard.permission'),
            new CardSetting('Ignored checks', 'none', 'jmonitor.ignore_checks'),
        ], $settings);
    }

    public function testSettingsOtherThanTheDefaults(): void
    {
        $settings = (new OverviewSettings(false, 30, 21600, 'monitoring', 2500, 40, 25, 'ROLE_ADMIN', 'ROLE_OPS', ['php.opcache_memory', 'redis.memory'], self::host(self::STANDALONE)))->settings();

        static::assertEquals([
            new CardSetting('Recording', 'off', 'jmonitor.recording.enabled, jmonitor.recording.flush_interval'),
            new CardSetting('Kept for', '6 hours', 'jmonitor.storage.retention'),
            new CardSetting('Storage', 'monitoring', 'jmonitor.storage.connection'),
            new CardSetting('Slow request', 'from 2,500 ms', 'jmonitor.recording.slow_threshold'),
            new CardSetting('Slow query', 'from 40 ms', 'jmonitor.recording.sql.slow_threshold'),
            new CardSetting('N+1', 'from 25 runs', 'jmonitor.recording.sql.n_plus_one_threshold'),
            new CardSetting('Permission', 'ROLE_ADMIN', 'jmonitor.dashboard.permission'),
            new CardSetting('Ignored checks', '2', 'jmonitor.ignore_checks: php.opcache_memory, redis.memory'),
        ], $settings);
    }

    public function testTheRoutesWithTheirOwnThresholdAreCounted(): void
    {
        $settings = new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, null, null, [], null, ['app_ai' => 8000, 'export_*' => 30000]);

        static::assertEquals(new CardSetting('Slow routes', '2', 'jmonitor.recording.slow_routes: app_ai from 8,000 ms, export_* from 30,000 ms'), self::setting($settings, 'Slow routes'));
    }

    public function testWithoutAConnectionToStoreTheMetricsTheStorageIsNone(): void
    {
        $settings = new OverviewSettings(true, 10, 604800, 'monitoring', 1000, 100, 10, null, null, []);
        $storage = static fn(array $rows): array => array_values(array_filter($rows, static fn(CardSetting $setting): bool => $setting->label === 'Storage'));

        static::assertEquals([new CardSetting('Storage', 'none', 'jmonitor.storage.connection')], $storage($settings->settings(false)));
        static::assertEquals([new CardSetting('Storage', 'monitoring', 'jmonitor.storage.connection')], $storage($settings->settings()));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function retentions(): iterable
    {
        yield 'seven days' => [604800, '7 days'];
        yield 'a day' => [86400, '1 day'];
        yield 'six hours' => [21600, '6 hours'];
        yield 'an hour' => [3600, '1 hour'];
        yield 'between a day and seven' => [259200, '1 day'];
        yield 'between an hour and six' => [5400, '1 hour'];
    }

    #[DataProvider('retentions')]
    public function testTheRetentionShownIsTheLongestPeriodItKeeps(int $seconds, string $text): void
    {
        static::assertSame($text, self::setting(new OverviewSettings(true, 10, $seconds, 'default', 1000, 100, 10, null, null, []), 'Kept for')?->value);
    }

    /**
     * @return iterable<string, array{mixed, ?CardSetting}>
     */
    public static function hosts(): iterable
    {
        yield 'the standalone page' => [self::STANDALONE, new CardSetting('Permission', 'ROLE_ADMIN', 'jmonitor.dashboard.permission')];
        yield 'a refresh of the standalone page' => ['Jmonitor\JmonitorBundle\Controller\DashboardController::fragment', new CardSetting('Permission', 'ROLE_ADMIN', 'jmonitor.dashboard.permission')];
        yield 'the standalone page as an array' => [['Jmonitor\JmonitorBundle\Controller\DashboardController', 'index'], new CardSetting('Permission', 'ROLE_ADMIN', 'jmonitor.dashboard.permission')];
        yield 'EasyAdmin' => [self::EASYADMIN, new CardSetting('Permission', 'ROLE_OPS', 'jmonitor.easyadmin.permission')];
        yield 'a refresh under EasyAdmin' => ['Jmonitor\JmonitorBundle\EasyAdmin\JmonitorController::fragment', new CardSetting('Permission', 'ROLE_OPS', 'jmonitor.easyadmin.permission')];
        yield 'another back office' => ['App\Controller\BackOfficeController::monitoring', null];
        yield 'no controller' => [null, null];
    }

    #[DataProvider('hosts')]
    public function testThePermissionIsTheOneOfTheHostThatShowsThePage(mixed $controller, ?CardSetting $permission): void
    {
        static::assertEquals($permission, self::setting(new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, 'ROLE_ADMIN', 'ROLE_OPS', [], self::host($controller)), 'Permission'));
    }

    public function testWithoutRequestThereIsNoPermission(): void
    {
        static::assertNull(self::setting(new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, 'ROLE_ADMIN', 'ROLE_OPS', []), 'Permission'));
        static::assertNull(self::setting(new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, 'ROLE_ADMIN', 'ROLE_OPS', [], new RequestStack()), 'Permission'));
    }

    public function testThePermissionOfEasyAdminWithoutRoleIsAccessControlOnly(): void
    {
        static::assertEquals(new CardSetting('Permission', 'access_control only', 'jmonitor.easyadmin.permission'), self::setting(new OverviewSettings(true, 10, 604800, 'default', 1000, 100, 10, 'ROLE_ADMIN', null, [], self::host(self::EASYADMIN)), 'Permission'));
    }

    private static function host(mixed $controller): RequestStack
    {
        $requests = new RequestStack();
        $request = new Request();
        if ($controller !== null) {
            $request->attributes->set('_controller', $controller);
        }
        $requests->push($request);

        return $requests;
    }

    private static function setting(OverviewSettings $settings, string $label): ?CardSetting
    {
        foreach ($settings->settings() as $setting) {
            if ($setting->label === $label) {
                return $setting;
            }
        }

        return null;
    }
}
