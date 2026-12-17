<?php

declare(strict_types=1);

use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Controller\DashboardController;
use Jmonitor\JmonitorBundle\Controller\StandaloneUrls;
use Jmonitor\JmonitorBundle\Dashboard\ActionGuard;
use Jmonitor\JmonitorBundle\Dashboard\Assets;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\CacheHitRateCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedCommandsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\LateTasksCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\RepeatedQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\DashboardAccess;
use Jmonitor\JmonitorBundle\Dashboard\DeclaredTasks;
use Jmonitor\JmonitorBundle\Dashboard\PageRenderer;
use Jmonitor\JmonitorBundle\Dashboard\Screen\CacheScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ExceptionsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\HttpScreen;
use Jmonitor\JmonitorBundle\Dashboard\Release\GithubReleaseSource;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\Release\ReleaseSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Flush\FlushFailures;
use Jmonitor\JmonitorBundle\Flush\FlushLock;
use Jmonitor\JmonitorBundle\Buffer\FileBuffer;
use Jmonitor\JmonitorBundle\Storage\StorageTablesInterface;
use Jmonitor\JmonitorBundle\Dashboard\Screen\JmonitorScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewSettings;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\UsersScreen;
use Jmonitor\JmonitorBundle\Dashboard\ScreenBuilder;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRegistry;
use Jmonitor\JmonitorBundle\Dashboard\Section\CommandsSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\LastRuns;
use Jmonitor\JmonitorBundle\Dashboard\Section\MessagesSection;
use Jmonitor\JmonitorBundle\Dashboard\Section\TasksSection;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentDigest;
use Jmonitor\JmonitorBundle\Embed\JmonitorPage;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Jmonitor\JmonitorBundle\Stack\Screen\QueuesBlocks;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_locator;

return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->set(DashboardAccess::class)
        ->args([
            param('jmonitor.dashboard.enabled'),
            param('kernel.debug'),
            param('jmonitor.dashboard.permission_required'),
            param('jmonitor.dashboard.permission'),
            service('security.authorization_checker')->nullOnInvalid(),
        ]);

    $services->set(StandaloneUrls::class)
        ->args([service('router')->nullOnInvalid()]);

    $services->set(DashboardController::class)
        ->public()
        ->args([
            service(DashboardAccess::class),
            service(JmonitorPage::class),
            service(StandaloneUrls::class),
            service('twig')->nullOnInvalid(),
        ]);

    $services->set(JmonitorPage::class)
        ->public()
        ->args([service_locator([PageRenderer::class => service(PageRenderer::class)])]);

    $services->set(Assets::class);

    $services->set(ActionGuard::class)
        ->args([service('security.csrf.token_manager')->nullOnInvalid()]);

    $customLogger = $builder->getParameter('jmonitor.logger');
    $pageRenderer = $services->set(PageRenderer::class)
        ->args([
            service(ScreenRegistry::class),
            service(ScreenBuilder::class),
            service(Flusher::class)->nullOnInvalid(),
            service('twig')->nullOnInvalid(),
            service(Assets::class),
            service(ActionGuard::class),
            \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
        ]);

    if ($customLogger === null) {
        $pageRenderer->tag('monolog.logger', ['channel' => 'jmonitor']);
    }

    $screenBuilder = $services->set(ScreenBuilder::class)
        ->args([
            service(ReaderInterface::class)->nullOnInvalid(),
            param('jmonitor.recording.enabled'),
            service('jmonitor.clock'),
            service(BufferDirectory::class)->nullOnInvalid(),
            \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
            service(ApplicationChecks::class),
            param('jmonitor.storage.retention'),
        ]);

    if ($customLogger === null) {
        $screenBuilder->tag('monolog.logger', ['channel' => 'jmonitor']);
    }

    $services->set(ApplicationChecks::class)
        ->args([tagged_iterator('jmonitor.check')]);

    $services->set(ServerErrorsCheck::class)
        ->tag('jmonitor.check');

    $services->set(SlowRequestsCheck::class)
        ->tag('jmonitor.check');

    $services->set(SlowQueriesCheck::class)
        ->tag('jmonitor.check');

    $services->set(RepeatedQueriesCheck::class)
        ->tag('jmonitor.check');

    $services->set(HttpFailuresCheck::class)
        ->tag('jmonitor.check');

    $services->set(HttpErrorsCheck::class)
        ->tag('jmonitor.check');

    $services->set(CacheHitRateCheck::class)
        ->tag('jmonitor.check');

    $services->set(FailedMessagesCheck::class)
        ->tag('jmonitor.check');

    $services->set(FailedTasksCheck::class)
        ->tag('jmonitor.check');

    $services->set(LateTasksCheck::class)
        ->tag('jmonitor.check');

    $services->set(FailedCommandsCheck::class)
        ->tag('jmonitor.check');

    $services->set(ScreenRegistry::class)
        ->args([tagged_iterator('jmonitor.screen')]);

    $services->set(RequestsScreen::class)
        ->args([service(ApplicationChecks::class), param('jmonitor.recording.slow_threshold')])
        ->tag('jmonitor.screen', ['priority' => 100]);

    $background = array_filter(
        ['jmonitor.recording.messenger', 'jmonitor.recording.scheduler', 'jmonitor.recording.commands.enabled'],
        static fn(string $option): bool => $builder->getParameter($option) !== false,
    ) !== [];
    $security = isset($builder->getParameter('kernel.bundles')['SecurityBundle']);

    $overview = $services->set(OverviewScreen::class)
        ->args([
            service(ApplicationChecks::class),
            [
                service(RequestsScreen::class),
                service(QueriesScreen::class),
                service(ExceptionsScreen::class),
                service(HttpScreen::class)->ignoreOnInvalid(),
                service(UsersScreen::class)->ignoreOnInvalid(),
                service(CacheScreen::class),
                ...($background ? [service('jmonitor.screen.background')] : []),
                service(JmonitorScreen::class),
            ],
            service(PackageVersions::class),
            service(OverviewSettings::class),
            service(StackGlanceInterface::class)->nullOnInvalid(),
            \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
            $security ? [] : [inline_service(AbsentDigest::class)->args(['Users', 'SecurityBundle not enabled', param('jmonitor.recording.users')])],
        ])
        ->tag('jmonitor.screen', ['priority' => 110]);

    if ($customLogger === null) {
        $overview->tag('monolog.logger', ['channel' => 'jmonitor']);
    }

    $services->set(OverviewSettings::class)
        ->args([
            param('jmonitor.recording.enabled'),
            param('jmonitor.recording.flush_interval'),
            param('jmonitor.storage.retention'),
            param('jmonitor.storage.connection'),
            param('jmonitor.recording.slow_threshold'),
            param('jmonitor.recording.sql.slow_threshold'),
            param('jmonitor.recording.sql.n_plus_one_threshold'),
            param('jmonitor.dashboard.permission'),
            param('jmonitor.easyadmin.permission'),
            param('jmonitor.stack.ignore_checks'),
            service('request_stack')->nullOnInvalid(),
        ]);

    if (isset($builder->getParameter('kernel.bundles')['FrameworkBundle'])) {
        $services->set('jmonitor.release.cache')
            ->parent('cache.app')
            ->private()
            ->tag('cache.pool');

        $services->set(ReleaseSourceInterface::class, GithubReleaseSource::class);

        $releases = $services->set(Releases::class)
            ->args([
                service('jmonitor.release.cache'),
                service(ReleaseSourceInterface::class),
                \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
            ]);

        if ($customLogger === null) {
            $releases->tag('monolog.logger', ['channel' => 'jmonitor']);
        }
    }

    $versions = $services->set(PackageVersions::class)
        ->args([
            service(Releases::class)->nullOnInvalid(),
            \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
        ]);

    if ($customLogger === null) {
        $versions->tag('monolog.logger', ['channel' => 'jmonitor']);
    }

    $services->set(QueriesScreen::class)
        ->args([
            $builder->getParameter('jmonitor.recording.sql.enabled') !== false,
            service(ApplicationChecks::class),
            param('jmonitor.recording.sql.slow_threshold'),
            param('jmonitor.recording.sql.n_plus_one_threshold'),
        ])
        ->tag('jmonitor.screen', ['priority' => 90]);

    $jmonitor = $services->set(JmonitorScreen::class)
        ->args([
            service(StorageTablesInterface::class)->nullOnInvalid(),
            service(PackageVersions::class),
            service(FileBuffer::class)->nullOnInvalid(),
            service(FlushLock::class)->nullOnInvalid(),
            service(BufferDirectory::class)->nullOnInvalid(),
            service(FlushFailures::class)->nullOnInvalid(),
            \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
        ])
        ->tag('kernel.reset', ['method' => 'reset'])
        ->tag('jmonitor.screen', ['priority' => 10]);

    if ($customLogger === null) {
        $jmonitor->tag('monolog.logger', ['channel' => 'jmonitor']);
    }

    $services->set(CacheScreen::class)
        ->args([param('jmonitor.recording.cache'), service(ApplicationChecks::class)])
        ->tag('jmonitor.screen', ['priority' => 80]);

    $services->set(HttpScreen::class)
        ->args([param('jmonitor.recording.http_client'), service(ApplicationChecks::class)])
        ->tag('jmonitor.screen', ['priority' => 70]);

    $services->set('jmonitor.screen.background', ComposedScreen::class)
        ->args([
            'background',
            'Background',
            'Everything your application does without a visitor waiting for the answer',
            [service(MessagesSection::class), service(TasksSection::class), service(CommandsSection::class)],
        ])
        ->tag('jmonitor.screen', ['priority' => 15]);

    $services->set(LastRuns::class)
        ->args([param('jmonitor.storage.retention')]);

    $services->set(MessagesSection::class)
        ->args([true, param('jmonitor.recording.messenger'), service(QueuesBlocks::class)->nullOnInvalid(), service(ApplicationChecks::class), service(LastRuns::class)]);

    $declaredTasks = $services->set(DeclaredTasks::class)
        ->args([
            tagged_locator('scheduler.schedule_provider', 'name'),
            \is_string($customLogger) ? service($customLogger) : service('logger')->nullOnInvalid(),
        ]);

    if ($customLogger === null) {
        $declaredTasks->tag('monolog.logger', ['channel' => 'jmonitor']);
    }

    $services->set(TasksSection::class)
        ->args([param('jmonitor.recording.scheduler'), service(DeclaredTasks::class), service(ApplicationChecks::class), service(LastRuns::class), param('jmonitor.recording.enabled'), param('jmonitor.recording.flush_interval')]);

    $services->set(CommandsSection::class)
        ->args([param('jmonitor.recording.commands.enabled'), service(ApplicationChecks::class), service(LastRuns::class)]);

    $services->set(ExceptionsScreen::class)
        ->args([param('jmonitor.recording.exceptions'), service(ApplicationChecks::class)])
        ->tag('jmonitor.screen', ['priority' => 30]);

    if ($security) {
        $services->set(UsersScreen::class)
            ->args([param('jmonitor.recording.users'), service(ApplicationChecks::class), param('jmonitor.recording.slow_threshold')])
            ->tag('jmonitor.screen', ['priority' => 20]);
    }

    $services->set(JmonitorExtension::class)
        ->tag('twig.extension');
};
