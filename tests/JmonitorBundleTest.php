<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\JmonitorBundle;
use Jmonitor\JmonitorBundle\Log\RedactingLogger;
use EasyCorp\Bundle\EasyAdminBundle\EasyAdminBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Jmonitor\JmonitorBundle\Dashboard\DashboardAccess;
use Jmonitor\JmonitorBundle\Dashboard\PageRenderer;
use Jmonitor\JmonitorBundle\Dashboard\ScreenBuilder;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRegistry;
use Jmonitor\JmonitorBundle\DependencyInjection\StorageConnectionPass;
use Jmonitor\JmonitorBundle\Dashboard\Assets;
use Jmonitor\JmonitorBundle\EasyAdmin\Access;
use Jmonitor\JmonitorBundle\EasyAdmin\JmonitorController;
use Jmonitor\JmonitorBundle\Embed\JmonitorPage;
use Jmonitor\JmonitorBundle\Flush\FlushFailures;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Jmonitor\JmonitorBundle\Flush\LabelSync;
use Jmonitor\JmonitorBundle\Flush\ServerMeasure;
use Jmonitor\JmonitorBundle\Recording\CommandRecorder;
use Jmonitor\JmonitorBundle\Recording\ExceptionRecorder;
use Jmonitor\JmonitorBundle\Recording\HttpClient\CallRecorder;
use Jmonitor\JmonitorBundle\Recording\MessengerRecorder;
use Jmonitor\JmonitorBundle\Recording\Recorder;
use Jmonitor\JmonitorBundle\Recording\RequestRecorder;
use Jmonitor\JmonitorBundle\Recording\Sql\Dbal\Middleware;
use Jmonitor\JmonitorBundle\Recording\Sql\LabelStore;
use Jmonitor\JmonitorBundle\Recording\Sql\QueryDigester;
use Jmonitor\JmonitorBundle\Recording\UserRecorder;
use Jmonitor\JmonitorBundle\Stack\Collector\PhpCli;
use Jmonitor\JmonitorBundle\Stack\Collector\ProcessRunner;
use Jmonitor\JmonitorBundle\Stack\Collector\QueuesCollector;
use Jmonitor\JmonitorBundle\Stack\Command\QueuesCommand;
use Jmonitor\JmonitorBundle\Stack\Detection\ApacheDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\ComponentRegistry;
use Jmonitor\JmonitorBundle\Stack\Detection\DatabaseInstances;
use Jmonitor\JmonitorBundle\Stack\Detection\FrankenPhpDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\MysqlDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\NginxDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\PhpDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\PostgresqlDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\QueuesInstance;
use Jmonitor\JmonitorBundle\Stack\Detection\RedisDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\RedisDsns;
use Jmonitor\JmonitorBundle\Stack\Detection\SymfonyDetector;
use Jmonitor\JmonitorBundle\Stack\Detection\SystemDetector;
use Jmonitor\JmonitorBundle\Stack\Read\LocalStackReader;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheProbe;
use Jmonitor\JmonitorBundle\Stack\Snapshot\SnapshotProvider;
use Jmonitor\JmonitorBundle\Stack\WebNode;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;

class JmonitorBundleTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     * @param array<string, class-string>|null $bundles
     */
    private function loadBundle(
        array $config,
        string $environment = 'test',
        string $projectDir = '/srv/app',
        ?array $bundles = null,
        bool $debug = false,
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        // Minimal kernel params expected by Symfony's ExtensionTrait
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('kernel.project_dir', $projectDir);
        $container->setParameter('kernel.bundles', $bundles ?? ['SecurityBundle' => SecurityBundle::class]);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $bundle = new JmonitorBundle();
        $extension = $bundle->getContainerExtension();
        // Load configuration and services into the container
        $extension->load([$config], $container);

        return $container;
    }

    public function testRecordingParametersHaveDefaultsWithoutApiKey(): void
    {
        $container = $this->loadBundle([], environment: 'prod');

        static::assertTrue($container->getParameter('jmonitor.recording.enabled'));
        static::assertSame(10, $container->getParameter('jmonitor.recording.flush_interval'));
        static::assertSame(1000, $container->getParameter('jmonitor.recording.slow_threshold'));
        static::assertSame([], $container->getParameter('jmonitor.recording.ignore_routes'));
        static::assertNull($container->getParameter('jmonitor.recording.buffer_dir'));
        static::assertSame('default', $container->getParameter('jmonitor.storage.connection'));
        static::assertSame(604800, $container->getParameter('jmonitor.storage.retention'));
        static::assertTrue($container->getParameter('jmonitor.dashboard.enabled'));
        static::assertNull($container->getParameter('jmonitor.dashboard.permission'));
    }

    public function testRecordingIsDisabledByDefaultInTestEnvironment(): void
    {
        static::assertFalse($this->loadBundle([], environment: 'test')->getParameter('jmonitor.recording.enabled'));
        static::assertTrue($this->loadBundle(['recording' => ['enabled' => true]], environment: 'test')->getParameter('jmonitor.recording.enabled'));
        static::assertFalse($this->loadBundle(['recording' => ['enabled' => false]], environment: 'prod')->getParameter('jmonitor.recording.enabled'));
    }

    public function testAppIdDependsOnProjectDirAndEnvironment(): void
    {
        $a = $this->loadBundle([], environment: 'prod', projectDir: '/srv/a')->getParameter('jmonitor.recording.app_id');
        $b = $this->loadBundle([], environment: 'prod', projectDir: '/srv/b')->getParameter('jmonitor.recording.app_id');
        $c = $this->loadBundle([], environment: 'dev', projectDir: '/srv/a')->getParameter('jmonitor.recording.app_id');

        static::assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $a);
        static::assertNotSame($a, $b);
        static::assertNotSame($a, $c);
    }

    public function testPermissionWithoutSecurityBundleIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->loadBundle(['dashboard' => ['permission' => 'ROLE_ADMIN']], environment: 'prod', bundles: []);
    }

    public function testEmptyPermissionIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->loadBundle(['dashboard' => ['permission' => '']], environment: 'prod');
    }

    public function testThePermissionRequirementIsKnownWhenTheContainerIsBuilt(): void
    {
        $container = $this->loadBundle(['dashboard' => ['permission' => '%env(default::JMONITOR_PERMISSION)%']]);

        static::assertTrue($container->getParameter('jmonitor.dashboard.permission_required'));
        static::assertSame('%env(default::JMONITOR_PERMISSION)%', $container->getParameter('jmonitor.dashboard.permission'));
        static::assertSame(['%jmonitor.dashboard.permission_required%', '%jmonitor.dashboard.permission%'], \array_slice($container->getDefinition(DashboardAccess::class)->getArguments(), 2, 2));
        static::assertFalse($this->loadBundle([])->getParameter('jmonitor.dashboard.permission_required'));
    }

    public function testTheEasyAdminOptionIsOffByDefault(): void
    {
        $container = $this->loadBundle([], environment: 'prod');

        static::assertFalse($container->getParameter('jmonitor.easyadmin.enabled'));
        static::assertNull($container->getParameter('jmonitor.easyadmin.permission'));
        static::assertFalse($container->getParameter('jmonitor.easyadmin.permission_required'));
        static::assertSame([], $container->findTaggedServiceIds('ea.admin_route_controller'));

        $prefix = 'Jmonitor\\JmonitorBundle\\EasyAdmin\\';
        foreach ($container->getDefinitions() as $id => $definition) {
            static::assertStringStartsNotWith($prefix, $id);
            static::assertStringStartsNotWith($prefix, (string) $definition->getClass());
        }
    }

    /**
     * @return iterable<string, array{bool|array<string, mixed>, string|null, bool}>
     */
    public static function easyAdminActivationProvider(): iterable
    {
        yield 'true' => [true, null, false];
        yield 'enabled' => [['enabled' => true], null, false];
        yield 'a permission' => [['permission' => 'ROLE_X'], 'ROLE_X', true];
        yield 'a permission read from the environment' => [['permission' => '%env(default::JMONITOR_PERMISSION)%'], '%env(default::JMONITOR_PERMISSION)%', true];
    }

    /**
     * @param bool|array<string, mixed> $easyadmin
     */
    #[Group('easyadmin')]
    #[DataProvider('easyAdminActivationProvider')]
    public function testTheEasyAdminOptionIsTurnedOnByTrueOrByAPermission(bool|array $easyadmin, ?string $permission, bool $required): void
    {
        $container = $this->loadBundle(['easyadmin' => $easyadmin], bundles: $this->easyAdminBundles());

        static::assertTrue($container->getParameter('jmonitor.easyadmin.enabled'));
        static::assertSame($required, $container->getParameter('jmonitor.easyadmin.permission_required'));
        static::assertSame($permission, $container->getParameter('jmonitor.easyadmin.permission'));
    }

    public function testTheEasyAdminOptionWithoutEasyAdminIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "jmonitor.easyadmin" option requires the EasyAdminBundle: install easycorp/easyadmin-bundle 5.11.2 or later, or turn the option off.');

        $this->loadBundle(['easyadmin' => true], bundles: []);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function easyAdminOptionsFromTheEnvironment(): iterable
    {
        yield 'enabled' => [['enabled' => '%env(bool:JMONITOR_EASYADMIN)%']];
        yield 'the option itself' => ['%env(bool:JMONITOR_EASYADMIN)%'];
    }

    #[DataProvider('easyAdminOptionsFromTheEnvironment')]
    public function testTheEasyAdminOptionCannotBeReadFromTheEnvironment(mixed $easyadmin): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "jmonitor.easyadmin" option cannot be read from an environment variable: its routes are fixed when the container is built.');

        $this->loadBundle(['easyadmin' => $easyadmin], bundles: $this->easyAdminBundles());
    }

    #[DataProvider('easyAdminOptionsFromTheEnvironment')]
    public function testAKernelRefusesTheEasyAdminOptionReadFromTheEnvironment(mixed $easyadmin): void
    {
        $kernel = new TestKernel('test', true, ['easyadmin' => $easyadmin], withDoctrine: false, withHttpClient: false);

        try {
            $kernel->boot();
            static::fail('The kernel booted.');
        } catch (\LogicException $exception) {
            static::assertSame('The "jmonitor.easyadmin" option cannot be read from an environment variable: its routes are fixed when the container is built.', $exception->getMessage());
        } finally {
            (new Filesystem())->remove($kernel->getVarDir());
        }
    }

    #[Group('easyadmin')]
    public function testAPermissionReadFromTheEnvironmentIsAccepted(): void
    {
        $container = $this->loadBundle(['easyadmin' => ['enabled' => true, 'permission' => '%env(JMONITOR_PERMISSION)%']], bundles: $this->easyAdminBundles());

        static::assertTrue($container->getParameter('jmonitor.easyadmin.enabled'));
        static::assertTrue($container->getParameter('jmonitor.easyadmin.permission_required'));
    }

    public function testTheEasyAdminOptionCannotBeUsedWithJmonitorEasyadminBundle(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "jmonitor.easyadmin" option cannot be used together with jmonitor/easyadmin-bundle, which declares the same routes: remove that package, or turn the option off.');

        $this->loadBundle(['easyadmin' => true], bundles: ['JmonitorEasyAdminBundle' => 'Jmonitor\\EasyAdminBundle\\JmonitorEasyAdminBundle', ...$this->easyAdminBundles()]);
    }

    #[Group('easyadmin')]
    public function testAnEmptyEasyAdminPermissionIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "jmonitor.easyadmin.permission" option must not be empty.');

        $this->loadBundle(['easyadmin' => ['permission' => '']], bundles: $this->easyAdminBundles());
    }

    #[Group('easyadmin')]
    public function testAnEasyAdminPermissionWithoutSecurityBundleIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "jmonitor.easyadmin.permission" option requires the SecurityBundle.');

        $this->loadBundle(['easyadmin' => ['permission' => 'ROLE_X']], bundles: ['EasyAdminBundle' => EasyAdminBundle::class]);
    }

    #[Group('easyadmin')]
    public function testTheEasyAdminOptionRegistersALazyController(): void
    {
        $container = $this->loadBundle(['easyadmin' => ['permission' => 'ROLE_X']], bundles: $this->easyAdminBundles());

        static::assertTrue($container->hasDefinition(JmonitorController::class));
        $definition = $container->getDefinition(JmonitorController::class);
        static::assertTrue($definition->hasTag('controller.service_arguments'));
        static::assertTrue($definition->hasTag('ea.admin_route_controller'));
        static::assertFalse($definition->isPublic());

        $arguments = array_values($definition->getArguments());
        static::assertCount(2, $arguments);
        static::assertInstanceOf(Reference::class, $arguments[0]);
        static::assertSame(JmonitorPage::class, (string) $arguments[0]);
        static::assertInstanceOf(ServiceLocatorArgument::class, $arguments[1]);
        $locator = $arguments[1]->getValues();
        static::assertEqualsCanonicalizing(['twig', 'router', Access::class, Assets::class], array_keys($locator));
        static::assertSame(Access::class, (string) $locator[Access::class]);
        static::assertSame(Assets::class, (string) $locator[Assets::class]);

        $access = $container->getDefinition(Access::class);
        static::assertFalse($access->isPublic());
        static::assertSame(['%jmonitor.easyadmin.permission_required%', '%jmonitor.easyadmin.permission%'], \array_slice($access->getArguments(), 0, 2));
        static::assertSame('security.authorization_checker', (string) $access->getArgument(2));
    }

    public function testAPermissionIsIgnoredWhileTheOptionIsOff(): void
    {
        $container = $this->loadBundle(['easyadmin' => ['enabled' => false, 'permission' => '']], bundles: []);

        static::assertFalse($container->getParameter('jmonitor.easyadmin.enabled'));
        static::assertNull($container->getParameter('jmonitor.easyadmin.permission'));
        static::assertFalse($container->getParameter('jmonitor.easyadmin.permission_required'));
    }

    /**
     * @return array<string, class-string>
     */
    private function easyAdminBundles(): array
    {
        return ['SecurityBundle' => SecurityBundle::class, 'EasyAdminBundle' => EasyAdminBundle::class];
    }

    public function testRetentionIsAtMostSevenDays(): void
    {
        static::assertSame(604800, $this->loadBundle(['storage' => ['retention' => 604800]])->getParameter('jmonitor.storage.retention'));

        static::assertSame('%jmonitor.storage.retention%', (string) $this->loadBundle([], environment: 'prod')->getDefinition(Aggregator::class)->getArgument(2));

        $this->expectException(InvalidConfigurationException::class);
        $this->loadBundle(['storage' => ['retention' => 604801]]);
    }

    public function testFlushIntervalIsAtMostFiveMinutes(): void
    {
        static::assertSame(300, $this->loadBundle(['recording' => ['flush_interval' => 300]])->getParameter('jmonitor.recording.flush_interval'));

        $this->expectException(InvalidConfigurationException::class);
        $this->loadBundle(['recording' => ['flush_interval' => 301]]);
    }

    private const SQL_SERVICES = [Middleware::class, QueryDigester::class, LabelStore::class, LabelSync::class];

    public function testSqlRecordingHasDefaults(): void
    {
        $container = $this->loadBundle([], environment: 'prod');

        static::assertTrue($container->getParameter('jmonitor.recording.sql.enabled'));
        static::assertSame(100, $container->getParameter('jmonitor.recording.sql.slow_threshold'));
        static::assertSame(10, $container->getParameter('jmonitor.recording.sql.n_plus_one_threshold'));
        foreach (self::SQL_SERVICES as $id) {
            static::assertTrue($container->hasDefinition($id), $id);
        }
        static::assertSame([[]], $container->getDefinition(Middleware::class)->getTag('doctrine.middleware'));
        static::assertSame(Recorder::class, (string) $container->getDefinition(Middleware::class)->getArgument(0));
        static::assertSame(QueryDigester::class, (string) $container->getDefinition(Recorder::class)->getArgument(3));
        static::assertSame(LabelSync::class, (string) $container->getDefinition(Flusher::class)->getArgument('$labels'));
        static::assertSame(Recorder::class, (string) $container->getDefinition(Flusher::class)->getArgument('$recorder'));
        static::assertSame(FlushFailures::class, (string) $container->getDefinition(Flusher::class)->getArgument('$failures'));
    }

    public function testSqlRecordingTakesTheProvidedValues(): void
    {
        $container = $this->loadBundle(['recording' => ['sql' => ['slow_threshold' => 250, 'n_plus_one_threshold' => 3]]], environment: 'prod');

        static::assertSame(250, $container->getParameter('jmonitor.recording.sql.slow_threshold'));
        static::assertSame(3, $container->getParameter('jmonitor.recording.sql.n_plus_one_threshold'));
        static::assertSame('%jmonitor.recording.sql.slow_threshold%', (string) $container->getDefinition(Recorder::class)->getArgument(4));
        static::assertSame('%jmonitor.recording.sql.n_plus_one_threshold%', (string) $container->getDefinition(QueryDigester::class)->getArgument(1));
    }

    public function testSqlRecordingCanBeSwitchedOff(): void
    {
        $container = $this->loadBundle(['recording' => ['sql' => ['enabled' => false]]], environment: 'prod');

        static::assertFalse($container->getParameter('jmonitor.recording.sql.enabled'));
        static::assertTrue($container->hasDefinition(Recorder::class));
        foreach (self::SQL_SERVICES as $id) {
            static::assertFalse($container->hasDefinition($id), $id);
        }
        static::assertFalse($container->getDefinition(Flusher::class)->getArguments()['$labels'] ?? false);
    }

    public function testTheFlushMeasuresTheServerWhileRecordingAndTheServerOfTheStackAreOn(): void
    {
        $bundles = ['FrameworkBundle' => FrameworkBundle::class];
        $container = $this->loadBundle([], environment: 'prod', bundles: $bundles);

        static::assertSame(ServerMeasure::class, (string) $container->getDefinition(Flusher::class)->getArgument('$server'));
        static::assertSame([WebNode::class, '%jmonitor.recording.enabled%'], array_map('strval', $container->getDefinition(ServerMeasure::class)->getArguments()));

        foreach ([
            'recording off' => [['recording' => ['enabled' => false]], $bundles],
            'stack off' => [['stack' => false], $bundles],
            'server off' => [['stack' => ['system' => false]], $bundles],
            'no FrameworkBundle' => [[], []],
        ] as $case => [$config, $with]) {
            $container = $this->loadBundle($config, environment: 'prod', bundles: $with);

            static::assertFalse($container->hasDefinition(ServerMeasure::class), $case);
            static::assertArrayNotHasKey('$server', $container->getDefinition(Flusher::class)->getArguments(), $case);
        }
    }

    public function testNoSqlServiceWhenRecordingIsOff(): void
    {
        $container = $this->loadBundle(['recording' => ['enabled' => false]], environment: 'prod');

        foreach (self::SQL_SERVICES as $id) {
            static::assertFalse($container->hasDefinition($id), $id);
        }
    }

    public function testTheScreensAndThePublicServiceExistWhileThePageIsOff(): void
    {
        $container = $this->loadBundle(['dashboard' => ['enabled' => false]], environment: 'prod');

        foreach ([ScreenRegistry::class, ScreenBuilder::class, PageRenderer::class, JmonitorPage::class] as $id) {
            static::assertTrue($container->hasDefinition($id), $id);
        }
        static::assertTrue($container->getDefinition(JmonitorPage::class)->isPublic());
    }

    public function testTheContainerCompilesWithoutARouter(): void
    {
        $container = $this->loadBundle([], environment: 'prod', bundles: []);
        (new JmonitorBundle())->build($container);

        $container->compile();

        static::assertFalse($container->has('router'));
        static::assertInstanceOf(JmonitorPage::class, $container->get(JmonitorPage::class));
    }

    public function testTheReaderAndTheClockExistWhileRecordingAndThePageAreOff(): void
    {
        $container = $this->loadBundle(['recording' => ['enabled' => false], 'dashboard' => ['enabled' => false]], environment: 'prod');

        static::assertTrue($container->has(ReaderInterface::class));
        static::assertTrue($container->hasDefinition('jmonitor.clock'));
        foreach ([Recorder::class, RequestRecorder::class, CommandRecorder::class, MessengerRecorder::class, ExceptionRecorder::class, UserRecorder::class, CallRecorder::class] as $id) {
            static::assertFalse($container->hasDefinition($id), $id);
        }
    }

    public function testNoSqlMiddlewareWithoutDoctrineBundle(): void
    {
        $container = $this->loadBundle([], environment: 'prod', bundles: []);

        (new StorageConnectionPass())->process($container);

        static::assertFalse($container->hasDefinition(Middleware::class));
        static::assertFalse($container->hasDefinition(LabelSync::class));
    }

    public function testCommandRecordingHasDefaults(): void
    {
        $container = $this->loadBundle([], environment: 'prod');

        static::assertTrue($container->getParameter('jmonitor.recording.commands.enabled'));
        static::assertSame([], $container->getParameter('jmonitor.recording.commands.ignore'));

        $definition = $container->getDefinition(CommandRecorder::class);
        static::assertSame(Recorder::class, (string) $definition->getArgument(0));
        static::assertSame(Flusher::class, (string) $definition->getArgument(1));
        static::assertSame('%jmonitor.recording.commands.ignore%', $definition->getArgument(2));
        static::assertSame('%jmonitor.recording.exceptions%', $definition->getArgument(3));
        static::assertTrue($definition->hasTag('kernel.event_subscriber'));
        static::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    }

    public function testCommandRecordingTakesTheProvidedPatterns(): void
    {
        $container = $this->loadBundle(['recording' => ['commands' => ['ignore' => ['app:internal:*']]]], environment: 'prod');

        static::assertTrue($container->getParameter('jmonitor.recording.commands.enabled'));
        static::assertSame(['app:internal:*'], $container->getParameter('jmonitor.recording.commands.ignore'));
    }

    public function testCommandRecordingCanBeSwitchedOff(): void
    {
        $container = $this->loadBundle(['recording' => ['commands' => false]], environment: 'prod');

        static::assertFalse($container->getParameter('jmonitor.recording.commands.enabled'));
        static::assertFalse($container->hasDefinition(CommandRecorder::class));
        static::assertTrue($container->hasDefinition(RequestRecorder::class));
    }

    public function testNoCommandRecorderWhenRecordingIsOff(): void
    {
        static::assertFalse($this->loadBundle(['recording' => ['enabled' => false]], environment: 'prod')->hasDefinition(CommandRecorder::class));
    }

    public function testMessengerRecordingHasDefaults(): void
    {
        $container = $this->loadBundle([], environment: 'prod');

        static::assertTrue($container->getParameter('jmonitor.recording.messenger'));
        static::assertTrue($container->getParameter('jmonitor.recording.scheduler'));

        $definition = $container->getDefinition(MessengerRecorder::class);
        static::assertSame(Recorder::class, (string) $definition->getArgument(0));
        static::assertSame(Flusher::class, (string) $definition->getArgument(1));
        static::assertSame('%jmonitor.recording.messenger%', $definition->getArgument(2));
        static::assertSame('%jmonitor.recording.scheduler%', $definition->getArgument(3));
        static::assertSame('%jmonitor.recording.exceptions%', $definition->getArgument(4));
        static::assertTrue($definition->hasTag('kernel.event_subscriber'));
        static::assertSame([['method' => 'reset']], $definition->getTag('kernel.reset'));
    }

    public function testMessengerRecorderStaysWhileMessagesOrTasksAreRecorded(): void
    {
        static::assertTrue($this->loadBundle(['recording' => ['messenger' => false]], environment: 'prod')->hasDefinition(MessengerRecorder::class));
        static::assertTrue($this->loadBundle(['recording' => ['scheduler' => false]], environment: 'prod')->hasDefinition(MessengerRecorder::class));
    }

    public function testNoMessengerRecorderWhenMessagesAndTasksAreOff(): void
    {
        $container = $this->loadBundle(['recording' => ['messenger' => false, 'scheduler' => false]], environment: 'prod');

        static::assertFalse($container->getParameter('jmonitor.recording.messenger'));
        static::assertFalse($container->getParameter('jmonitor.recording.scheduler'));
        static::assertFalse($container->hasDefinition(MessengerRecorder::class));
    }

    public function testNoMessengerRecorderWhenRecordingIsOff(): void
    {
        static::assertFalse($this->loadBundle(['recording' => ['enabled' => false]], environment: 'prod')->hasDefinition(MessengerRecorder::class));
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function invalidSqlThresholds(): iterable
    {
        yield 'slow threshold' => [['slow_threshold' => 0]];
        yield 'slow threshold of a route' => [['slow_routes' => ['app_home' => 0]]];
        yield 'N+1 threshold' => [['n_plus_one_threshold' => 0]];
    }

    /**
     * @param array<string, int> $sql
     */
    #[DataProvider('invalidSqlThresholds')]
    public function testSqlThresholdsArePositive(array $sql): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->loadBundle(['recording' => ['sql' => $sql]]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, int, list<array<string, string>>}>
     */
    public static function loggers(): iterable
    {
        yield 'default logger' => [[], 'logger', ContainerInterface::NULL_ON_INVALID_REFERENCE, [['channel' => 'jmonitor']]];
        yield 'configured logger' => [['logger' => 'app.jmonitor_logger'], 'app.jmonitor_logger', ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, []];
    }

    /**
     * @param array<string, mixed>        $config
     * @param list<array<string, string>> $channel
     */
    #[DataProvider('loggers')]
    public function testEveryLineGoesThroughTheRedactingLogger(array $config, string $logger, int $invalidBehavior, array $channel): void
    {
        $container = $this->loadBundle($config, environment: 'prod', bundles: ['FrameworkBundle' => FrameworkBundle::class, 'SecurityBundle' => 'Symfony\\Bundle\\SecurityBundle\\SecurityBundle']);

        $definition = $container->getDefinition(RedactingLogger::class);
        $reference = $definition->getArgument(0);
        static::assertInstanceOf(Reference::class, $reference);
        static::assertSame($logger, (string) $reference);
        static::assertSame($invalidBehavior, $reference->getInvalidBehavior());
        static::assertSame($channel, $definition->getTag('monolog.logger'));

        $redacted = 0;
        foreach ($container->getDefinitions() as $id => $other) {
            if ($id === RedactingLogger::class) {
                continue;
            }

            static::assertFalse($other->hasTag('monolog.logger'), $id);
            $arguments = $other->getArguments();
            array_walk_recursive($arguments, static function (mixed $argument) use ($id, $logger, &$redacted): void {
                $argument = $argument instanceof ServiceClosureArgument ? $argument->getValues()[0] : $argument;
                static::assertNotSame($logger, $argument instanceof Reference ? (string) $argument : null, $id);
                $redacted += $argument instanceof Reference && (string) $argument === RedactingLogger::class ? 1 : 0;
            });
        }
        static::assertGreaterThan(10, $redacted);
    }

    public function testTheRecorderGetsItsLoggerOnlyWhenItLogs(): void
    {
        $closure = $this->loadBundle([], environment: 'prod')->getDefinition(Recorder::class)->getArgument(1);

        static::assertInstanceOf(ServiceClosureArgument::class, $closure);
        static::assertSame(RedactingLogger::class, (string) $closure->getValues()[0]);
    }

    public function testTheStackIsOnByDefault(): void
    {
        $container = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        static::assertTrue($container->getParameter('jmonitor.stack.enabled'));
        static::assertTrue($container->getParameter('jmonitor.stack.end_of_life'));
        static::assertTrue($container->getParameter('jmonitor.stack.symfony.flex'));
        static::assertTrue($container->getParameter('jmonitor.stack.symfony.advisories'));
        static::assertSame(
            ['system' => ['enabled' => 'auto'], 'php' => ['enabled' => 'auto'], 'symfony' => ['enabled' => 'auto'], 'frankenphp' => ['enabled' => 'auto'], 'apache' => ['enabled' => 'auto'], 'nginx' => ['enabled' => 'auto'], 'mysql' => ['enabled' => 'auto'], 'postgresql' => ['enabled' => 'auto'], 'redis' => ['enabled' => 'auto']],
            $container->getParameter('jmonitor.stack.components'),
        );
        static::assertTrue($container->hasDefinition('jmonitor.stack.cache'));
    }

    public function testTheStackLoadsWithoutDoctrine(): void
    {
        $container = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        static::assertTrue($container->hasDefinition('jmonitor.stack.cache'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function removedOptions(): iterable
    {
        yield 'project_api_key' => [['project_api_key' => 'key']];
        yield 'http_client' => [['http_client' => 'http_client']];
        yield 'collectors' => [['collectors' => ['system' => ['enabled' => true]]]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('removedOptions')]
    public function testARemovedOptionIsIgnoredWithADeprecation(array $config): void
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $container = $this->loadBundle($config);
        } finally {
            restore_error_handler();
        }

        static::assertCount(1, $deprecations);
        static::assertStringContainsString(\sprintf('The "jmonitor.%s" option has no effect', array_key_first($config)), $deprecations[0]);
        static::assertEquals($this->loadBundle([])->getParameterBag()->all(), $container->getParameterBag()->all());
    }

    public function testTheApiKeyLeavesNoUnusedEnvironmentVariable(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.project_dir', '/srv/app');
        $container->setParameter('kernel.bundles', ['FrameworkBundle' => FrameworkBundle::class]);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->registerExtension((new JmonitorBundle())->getContainerExtension() ?? throw new \LogicException());
        $container->loadFromExtension('jmonitor', ['project_api_key' => '%env(JMONITOR_API_KEY)%']);

        set_error_handler(static fn(): bool => true, \E_USER_DEPRECATED);

        try {
            (new MergeExtensionConfigurationPass())->process($container);
        } finally {
            restore_error_handler();
        }

        static::assertArrayNotHasKey('JMONITOR_API_KEY', $container->getEnvCounters());
    }

    public function testTurningTheStackOffRegistersNothing(): void
    {
        $container = $this->loadBundle(['stack' => false], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        static::assertFalse($container->getParameter('jmonitor.stack.enabled'));
        foreach ($container->getDefinitions() as $id => $definition) {
            static::assertStringStartsNotWith('jmonitor.stack.', $id);
            static::assertStringStartsNotWith('Jmonitor\\JmonitorBundle\\Stack\\', $id);
            static::assertStringStartsNotWith('Jmonitor\\JmonitorBundle\\Stack\\', (string) $definition->getClass());
        }
    }

    public function testWithoutFrameworkBundleTheStackIsOff(): void
    {
        $container = $this->loadBundle(['stack' => true]);

        static::assertFalse($container->getParameter('jmonitor.stack.enabled'));
        foreach ($container->getDefinitions() as $id => $definition) {
            static::assertStringStartsNotWith('jmonitor.stack.', $id);
            static::assertStringStartsNotWith('Jmonitor\\JmonitorBundle\\Stack\\', $id);
            static::assertStringStartsNotWith('Jmonitor\\JmonitorBundle\\Stack\\', (string) $definition->getClass());
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, array{enabled: 'auto'|bool}>, 2: bool, 3?: bool}>
     */
    public static function stackComponentProvider(): iterable
    {
        $auto = ['system' => ['enabled' => 'auto'], 'php' => ['enabled' => 'auto'], 'symfony' => ['enabled' => 'auto'], 'frankenphp' => ['enabled' => 'auto'], 'apache' => ['enabled' => 'auto'], 'nginx' => ['enabled' => 'auto'], 'mysql' => ['enabled' => 'auto'], 'postgresql' => ['enabled' => 'auto'], 'redis' => ['enabled' => 'auto']];

        yield 'system: false' => [['system' => false], array_replace($auto, ['system' => ['enabled' => false]]), true];
        yield 'php: true' => [['php' => true], array_replace($auto, ['php' => ['enabled' => true]]), true];
        yield 'symfony: false' => [['symfony' => false], array_replace($auto, ['symfony' => ['enabled' => false]]), true];
        yield 'symfony: { flex: false }' => [['symfony' => ['flex' => false]], $auto, false];
        yield 'symfony: { advisories: false }' => [['symfony' => ['advisories' => false]], $auto, true, false];
        yield 'symfony: { enabled: true }' => [['symfony' => ['enabled' => true]], array_replace($auto, ['symfony' => ['enabled' => true]]), true];
    }

    /**
     * @param array<string, mixed>                       $stack
     * @param array<string, array{enabled: 'auto'|bool}> $components
     */
    #[DataProvider('stackComponentProvider')]
    public function testAComponentTakesAutoTrueOrFalse(array $stack, array $components, bool $flex, bool $advisories = true): void
    {
        $container = $this->loadBundle(['stack' => $stack]);

        static::assertSame($components, $container->getParameter('jmonitor.stack.components'));
        static::assertSame($flex, $container->getParameter('jmonitor.stack.symfony.flex'));
        static::assertSame($advisories, $container->getParameter('jmonitor.stack.symfony.advisories'));
    }

    public function testEachWebServerHasItsSwitchAndItsEndpoint(): void
    {
        $default = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        static::assertSame('http://localhost:2019/metrics', $default->getParameter('jmonitor.stack.frankenphp.endpoint'));
        static::assertSame('http://localhost/server-status', $default->getParameter('jmonitor.stack.apache.endpoint'));
        static::assertSame('http://localhost/nginx_status', $default->getParameter('jmonitor.stack.nginx.endpoint'));

        $set = $this->loadBundle(['stack' => ['nginx' => false, 'apache' => ['endpoint' => 'http://127.0.0.1:8080/status'], 'frankenphp' => ['enabled' => true]]]);
        $components = $set->getParameter('jmonitor.stack.components');

        static::assertIsArray($components);
        static::assertSame(['enabled' => true], $components['frankenphp']);
        static::assertSame(['enabled' => 'auto'], $components['apache']);
        static::assertSame(['enabled' => false], $components['nginx']);
        static::assertSame('http://127.0.0.1:8080/status', $set->getParameter('jmonitor.stack.apache.endpoint'));
        static::assertSame('http://localhost/nginx_status', $set->getParameter('jmonitor.stack.nginx.endpoint'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function webServerProvider(): iterable
    {
        yield 'frankenphp' => ['frankenphp'];
        yield 'apache' => ['apache'];
        yield 'nginx' => ['nginx'];
    }

    #[DataProvider('webServerProvider')]
    public function testAnEmptyEndpointIsRefused(string $webServer): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.stack.' . $webServer . '.endpoint"');

        $this->loadBundle(['stack' => [$webServer => ['endpoint' => '']]]);
    }

    public function testMysqlHasItsSwitchAndItsConnections(): void
    {
        $default = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);
        $off = $this->loadBundle(['stack' => ['mysql' => false]]);
        $listed = $this->loadBundle(['stack' => ['mysql' => ['connections' => ['default', 'legacy']]]]);
        $named = $this->loadBundle(['stack' => ['mysql' => ['enabled' => true, 'connections' => ['default' => null, 'my-legacy' => null]]]]);

        $mysql = static fn(ContainerBuilder $container): mixed => ((array) $container->getParameter('jmonitor.stack.components'))['mysql'] ?? null;

        static::assertSame(['enabled' => 'auto'], $mysql($default));
        static::assertSame([], $default->getParameter('jmonitor.stack.mysql.connections'));
        static::assertSame(['enabled' => false], $mysql($off));
        static::assertSame(['default' => [], 'legacy' => []], $listed->getParameter('jmonitor.stack.mysql.connections'));
        static::assertSame(['enabled' => true], $mysql($named));
        static::assertSame(['default' => [], 'my-legacy' => []], $named->getParameter('jmonitor.stack.mysql.connections'));
        static::assertSame([['index' => 'mysql']], $default->getDefinition(MysqlDetector::class)->getTag('jmonitor.stack.detector'));
        static::assertSame(
            [DatabaseInstances::class, '%jmonitor.stack.mysql.connections%', '%jmonitor.stack.end_of_life%'],
            array_map(strval(...), $default->getDefinition(MysqlDetector::class)->getArguments()),
        );
    }

    public function testAnOptionUnderAMysqlConnectionIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.stack.mysql.connections.default"');

        $this->loadBundle(['stack' => ['mysql' => ['connections' => ['default' => ['limit' => 3]]]]]);
    }

    public function testAConnectionBothListedAndExcludedIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The Doctrine connection "legacy_backup" is both listed under "jmonitor.stack.mysql.connections" and excluded by "jmonitor.stack.exclude_connections".');

        $this->loadBundle(['stack' => ['exclude_connections' => ['*_backup'], 'mysql' => ['connections' => ['default', 'legacy_backup']]]]);
    }

    public function testPostgresqlHasItsSwitchItsConnectionsAndItsSchema(): void
    {
        $default = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);
        $off = $this->loadBundle(['stack' => ['postgresql' => false]]);
        $set = $this->loadBundle(['stack' => ['postgresql' => ['connections' => ['default'], 'schema' => 'app']]]);
        $named = $this->loadBundle(['stack' => ['postgresql' => ['enabled' => true, 'connections' => ['default' => null, 'my-legacy' => null]]]]);

        $postgresql = static fn(ContainerBuilder $container): mixed => ((array) $container->getParameter('jmonitor.stack.components'))['postgresql'] ?? null;

        static::assertSame(['enabled' => 'auto'], $postgresql($default));
        static::assertSame([], $default->getParameter('jmonitor.stack.postgresql.connections'));
        static::assertSame('public', $default->getParameter('jmonitor.stack.postgresql.schema'));
        static::assertSame(['enabled' => false], $postgresql($off));
        static::assertSame(['default' => []], $set->getParameter('jmonitor.stack.postgresql.connections'));
        static::assertSame('app', $set->getParameter('jmonitor.stack.postgresql.schema'));
        static::assertSame(['enabled' => 'auto'], $postgresql($set));
        static::assertSame(['enabled' => true], $postgresql($named));
        static::assertSame(['default' => [], 'my-legacy' => []], $named->getParameter('jmonitor.stack.postgresql.connections'));
        static::assertSame([['index' => 'postgresql']], $default->getDefinition(PostgresqlDetector::class)->getTag('jmonitor.stack.detector'));
        static::assertSame(
            [DatabaseInstances::class, '%jmonitor.stack.postgresql.connections%', '%jmonitor.stack.postgresql.schema%', '%jmonitor.stack.end_of_life%'],
            array_map(strval(...), $default->getDefinition(PostgresqlDetector::class)->getArguments()),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPostgresqlSchemas(): iterable
    {
        yield 'empty' => [''];
        yield 'null' => [null];
        yield 'not a string' => [5];
    }

    #[DataProvider('invalidPostgresqlSchemas')]
    public function testAnEmptyPostgresqlSchemaIsRefused(mixed $schema): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.stack.postgresql.schema"');

        $this->loadBundle(['stack' => ['postgresql' => ['schema' => $schema]]]);
    }

    public function testAPostgresqlConnectionBothListedAndExcludedIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The Doctrine connection "legacy_backup" is both listed under "jmonitor.stack.postgresql.connections" and excluded by "jmonitor.stack.exclude_connections".');

        $this->loadBundle(['stack' => ['exclude_connections' => ['*_backup'], 'postgresql' => ['connections' => ['default', 'legacy_backup']]]]);
    }

    public function testRedisHasItsSwitchAndItsConnections(): void
    {
        $default = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);
        $off = $this->loadBundle(['stack' => ['redis' => false]], bundles: ['FrameworkBundle' => FrameworkBundle::class]);
        $set = $this->loadBundle(['stack' => ['redis' => ['enabled' => true, 'connections' => [
            'main' => 'redis://cache.internal:6379',
            'sessions' => ['dsn' => 'redis://sessions.internal:6379/1'],
            'escaped' => 'redis://:p%%40ss@cache.internal',
        ]]]], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        $redis = static fn(ContainerBuilder $container): mixed => ((array) $container->getParameter('jmonitor.stack.components'))['redis'] ?? null;

        static::assertSame(['enabled' => 'auto'], $redis($default));
        static::assertSame([], $default->getDefinition(RedisDsns::class)->getArgument(1));
        static::assertSame(['enabled' => false], $redis($off));
        static::assertSame(['enabled' => true], $redis($set));
        static::assertSame(
            ['main' => 'redis://cache.internal:6379', 'sessions' => 'redis://sessions.internal:6379/1', 'escaped' => 'redis://:p%%40ss@cache.internal'],
            $set->getDefinition(RedisDsns::class)->getArgument(1),
        );
        static::assertSame([['index' => 'redis']], $default->getDefinition(RedisDetector::class)->getTag('jmonitor.stack.detector'));
        static::assertSame([RedisDsns::class, '%jmonitor.stack.end_of_life%'], array_map(strval(...), $default->getDefinition(RedisDetector::class)->getArguments()));
        static::assertSame([['method' => 'reset']], $default->getDefinition(RedisDsns::class)->getTag('kernel.reset'));
    }

    public function testAnEnvironmentVariableNamesARedisServer(): void
    {
        foreach (['short' => '%env(REDIS_URL)%', 'long' => ['dsn' => '%env(REDIS_URL)%']] as $form => $connection) {
            $container = new ContainerBuilder();
            $container->setParameter('kernel.environment', 'test');
            $container->setParameter('kernel.debug', false);
            $container->setParameter('kernel.project_dir', '/srv/app');
            $container->setParameter('kernel.bundles', ['FrameworkBundle' => FrameworkBundle::class]);
            $container->setParameter('kernel.build_dir', sys_get_temp_dir());
            $container->registerExtension((new JmonitorBundle())->getContainerExtension() ?? throw new \LogicException());
            $container->loadFromExtension('jmonitor', ['stack' => ['redis' => ['connections' => ['main' => $connection]]]]);

            (new MergeExtensionConfigurationPass())->process($container);
            (new ValidateEnvPlaceholdersPass())->process($container);

            $dsn = $container->getDefinition(RedisDsns::class)->getArgument(1)['main'] ?? null;
            static::assertIsString($dsn, $form);
            static::assertSame('%env(REDIS_URL)%', $container->resolveEnvPlaceholders($dsn, '%%env(%s)%%'), $form);
        }
    }

    public function testARedisConnectionWithoutIdIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Each Redis connection needs an id.');

        $this->loadBundle(['stack' => ['redis' => ['connections' => ['redis://cache.internal']]]]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidRedisDsns(): iterable
    {
        yield 'empty' => [''];
        yield 'empty, long form' => [['dsn' => '']];
        yield 'null' => [null];
        yield 'missing' => [[]];
        yield 'not a string' => [['dsn' => 5]];
    }

    #[DataProvider('invalidRedisDsns')]
    public function testAnEmptyRedisDsnIsRefused(mixed $connection): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.stack.redis.connections.main');

        $this->loadBundle(['stack' => ['redis' => ['connections' => ['main' => $connection]]]]);
    }

    public function testNoRedisDsnBecomesAParameter(): void
    {
        $container = $this->loadBundle(['stack' => ['redis' => ['connections' => ['main' => 'redis://jm-user:jm-secret@jm-host.internal:6390']]]], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        $parameters = serialize($container->getParameterBag()->all());

        static::assertStringNotContainsString('jm-secret', $parameters);
        static::assertStringNotContainsString('jm-host', $parameters);
        static::assertStringNotContainsString('jm-user', $parameters);
    }

    public function testIgnoredChecksAreAListOfIdentifiers(): void
    {
        $default = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);
        $set = $this->loadBundle(['ignore_checks' => ['symfony.flex_recipes', 'x.y', 'cache.low_hit_rate:app.search']]);

        static::assertSame([], $default->getParameter('jmonitor.ignore_checks'));
        static::assertSame(['symfony.flex_recipes', 'x.y', 'cache.low_hit_rate:app.search'], $set->getParameter('jmonitor.ignore_checks'));
    }

    public function testIgnoredChecksRefuseAnythingButStrings(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.ignore_checks');

        $this->loadBundle(['ignore_checks' => [['a']]]);
    }

    #[DataProvider('namesNoCheckTakes')]
    public function testOnlyTheHitRateIsIgnoredForOneName(string $ignored): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('only takes a name after "cache.low_hit_rate:"');

        $this->loadBundle(['ignore_checks' => [$ignored]]);
    }

    /** @return iterable<string, array{string}> */
    public static function namesNoCheckTakes(): iterable
    {
        yield 'a route' => ['requests.slow:app_home'];
        yield 'a check of the stack' => ['mysql.failed:default'];
        yield 'no name' => ['cache.low_hit_rate:'];
    }

    public function testTheSlowRoutesAreThresholdsByRouteName(): void
    {
        $default = $this->loadBundle([]);
        $set = $this->loadBundle(['recording' => ['slow_routes' => ['api.estimate-v2' => 8000, 'export_*' => 30000]]]);

        static::assertSame([], $default->getParameter('jmonitor.recording.slow_routes'));
        static::assertSame(['api.estimate-v2' => 8000, 'export_*' => 30000], $set->getParameter('jmonitor.recording.slow_routes'));
        static::assertSame('%jmonitor.recording.slow_routes%', (string) $set->getDefinition(Aggregator::class)->getArgument(3));
    }

    public function testTheExcludedConnectionsAreAListOfPatterns(): void
    {
        $default = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);
        $single = $this->loadBundle(['stack' => ['exclude_connections' => 'shard_*']]);
        $list = $this->loadBundle(['stack' => ['exclude_connections' => ['*_backup', 'legacy?']]]);

        static::assertSame([], $default->getParameter('jmonitor.stack.exclude_connections'));
        static::assertSame(['shard_*'], $single->getParameter('jmonitor.stack.exclude_connections'));
        static::assertSame(['*_backup', 'legacy?'], $list->getParameter('jmonitor.stack.exclude_connections'));
        static::assertSame('%jmonitor.stack.exclude_connections%', $default->getDefinition(DatabaseInstances::class)->getArgument(3));
    }

    public function testAnEmptyPatternIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.stack.exclude_connections');

        $this->loadBundle(['stack' => ['exclude_connections' => ['legacy', '']]]);
    }

    public function testAnUnknownComponentSettingIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"jmonitor.stack.system"');

        $this->loadBundle(['stack' => ['system' => 'maybe']]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function stackOptionsFromTheEnvironment(): iterable
    {
        yield 'the option itself' => ['%env(bool:JMONITOR_STACK)%'];
        yield 'enabled' => [['enabled' => '%env(bool:JMONITOR_STACK)%']];
    }

    #[DataProvider('stackOptionsFromTheEnvironment')]
    public function testTheStackOptionCannotComeFromAnEnvironmentVariable(mixed $stack): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "jmonitor.stack" option cannot be read from an environment variable: its services are registered when the container is built.');

        $this->loadBundle(['stack' => $stack]);
    }

    public function testTheStackWiresItsDetectorsLazily(): void
    {
        $container = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        $detectors = $container->findTaggedServiceIds('jmonitor.stack.detector');
        static::assertEqualsCanonicalizing([SystemDetector::class, PhpDetector::class, SymfonyDetector::class, FrankenPhpDetector::class, ApacheDetector::class, NginxDetector::class, MysqlDetector::class, PostgresqlDetector::class, RedisDetector::class], array_keys($detectors));
        static::assertSame([['index' => 'system']], $detectors[SystemDetector::class]);
        static::assertSame([['index' => 'php']], $detectors[PhpDetector::class]);
        static::assertSame([['index' => 'symfony']], $detectors[SymfonyDetector::class]);
        static::assertSame([['index' => 'frankenphp']], $detectors[FrankenPhpDetector::class]);
        static::assertSame([['index' => 'apache']], $detectors[ApacheDetector::class]);
        static::assertSame([['index' => 'nginx']], $detectors[NginxDetector::class]);
        static::assertSame([['index' => 'mysql']], $detectors[MysqlDetector::class]);
        static::assertSame([['index' => 'postgresql']], $detectors[PostgresqlDetector::class]);
        static::assertSame([['index' => 'redis']], $detectors[RedisDetector::class]);

        $registry = $container->getDefinition(ComponentRegistry::class);
        static::assertFalse($registry->isPublic());
        $locator = $registry->getArgument(0);
        static::assertInstanceOf(ServiceLocatorArgument::class, $locator);
        static::assertSame('jmonitor.stack.detector', $locator->getTaggedIteratorArgument()?->getTag());
        static::assertSame('index', $locator->getTaggedIteratorArgument()->getIndexAttribute());
        static::assertSame('%jmonitor.stack.components%', $registry->getArgument(1));
        static::assertSame([['method' => 'reset']], $registry->getTag('kernel.reset'));
    }

    public function testTheStackIsReadThroughOnePrivateReader(): void
    {
        $container = $this->loadBundle([], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        $reader = $container->getDefinition(LocalStackReader::class);
        static::assertFalse($reader->isPublic());
        static::assertSame(
            [ComponentRegistry::class, SnapshotProvider::class, CacheProbe::class, 'jmonitor.stack.cache', 'jmonitor.clock', WebNode::class],
            array_map(strval(...), \array_slice($reader->getArguments(), 0, 6)),
        );
        static::assertSame(LocalStackReader::class, (string) $container->getAlias(StackReaderInterface::class));
        static::assertFalse($container->getAlias(StackReaderInterface::class)->isPublic());

        $off = $this->loadBundle(['stack' => false], bundles: ['FrameworkBundle' => FrameworkBundle::class]);

        static::assertFalse($off->hasDefinition(LocalStackReader::class));
        static::assertFalse($off->hasAlias(StackReaderInterface::class));
    }

    public function testTheQueueCountHasItsSwitch(): void
    {
        $framework = ['FrameworkBundle' => FrameworkBundle::class];
        $queues = [QueuesCommand::class, PhpCli::class, QueuesCollector::class, QueuesInstance::class];
        $declared = static fn(ContainerBuilder $container): array => array_map($container->hasDefinition(...), $queues);

        $default = $this->loadBundle([], bundles: $framework);

        static::assertTrue($default->getParameter('jmonitor.stack.symfony.messenger'));
        static::assertSame([true, true, true, true], $declared($default));
        static::assertTrue($default->getDefinition(QueuesCommand::class)->hasTag('console.command'));
        static::assertSame(
            [ProcessRunner::class, PhpCli::class, '%kernel.project_dir%', '%kernel.environment%', '%kernel.debug%'],
            array_map(static fn(mixed $argument): string => (string) $argument, $default->getDefinition(QueuesCollector::class)->getArguments()),
        );
        static::assertSame([QueuesCollector::class], array_map(strval(...), $default->getDefinition(QueuesInstance::class)->getArguments()));
        $source = $default->getDefinition(LocalStackReader::class)->getArgument(7);
        static::assertInstanceOf(Reference::class, $source);
        static::assertSame(QueuesInstance::class, (string) $source);
        static::assertSame(ContainerInterface::NULL_ON_INVALID_REFERENCE, $source->getInvalidBehavior());

        $off = $this->loadBundle(['stack' => ['symfony' => ['messenger' => false]]], bundles: $framework);

        static::assertFalse($off->getParameter('jmonitor.stack.symfony.messenger'));
        static::assertSame([false, false, false, false], $declared($off));

        $symfonyOff = $this->loadBundle(['stack' => ['symfony' => false]], bundles: $framework);

        static::assertTrue($symfonyOff->getParameter('jmonitor.stack.symfony.messenger'));
        static::assertSame([true, true, true, true], $declared($symfonyOff), 'the count does not depend on the Symfony card');

        $stackOff = $this->loadBundle(['stack' => false], bundles: $framework);

        static::assertSame([false, false, false, false], $declared($stackOff));
    }
}
