<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle;

use Jmonitor\JmonitorBundle\DependencyInjection\CachePoolPass;
use Jmonitor\JmonitorBundle\DependencyInjection\ComponentAvailabilityPass;
use Jmonitor\JmonitorBundle\DependencyInjection\EasyAdminTemplatesPass;
use Jmonitor\JmonitorBundle\DependencyInjection\HttpClientPass;
use Jmonitor\JmonitorBundle\DependencyInjection\StackConnectionsPass;
use Jmonitor\JmonitorBundle\DependencyInjection\StackRedisPass;
use Jmonitor\JmonitorBundle\DependencyInjection\StorageConnectionPass;
use Jmonitor\JmonitorBundle\EasyAdmin\Requirements;
use Jmonitor\JmonitorBundle\Stack\Detection\RedisDsns;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class JmonitorBundle extends AbstractBundle
{
    private const OPTION_OF_2X = [
        'jmonitor/jmonitor-bundle',
        '3.0',
        'The "%path%.%node%" option has no effect since 3.0, remove it: see https://github.com/jmonitor/jmonitor-bundle/blob/3.x/UPGRADE-3.0.md',
    ];

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new StorageConnectionPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
        $container->addCompilerPass(new ComponentAvailabilityPass());
        $container->addCompilerPass(new HttpClientPass());
        $container->addCompilerPass(new EasyAdminTemplatesPass());
        $container->addCompilerPass(new StackConnectionsPass());
        $container->addCompilerPass(new StackRedisPass(), PassConfig::TYPE_BEFORE_REMOVING);
        // After the CacheCollectorPass of debug mode: the profiler keeps tracing the pools from inside the wrappers.
        $container->addCompilerPass(new CachePoolPass(), PassConfig::TYPE_BEFORE_REMOVING, -1);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $pools = [];
        foreach ($builder->getExtensionConfig('framework') as $config) {
            foreach ($config['cache']['pools'] ?? [] as $name => $pool) {
                $pools[] = \is_string($name) ? $name : ($pool['name'] ?? null);
            }
        }

        $builder->setParameter(CachePoolPass::DECLARED_POOLS, array_values(array_unique(array_filter($pools, '\is_string'))));
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $environment = $builder->getParameter('kernel.environment');
        $projectDir = $builder->getParameter('kernel.project_dir');
        $permission = $config['dashboard']['permission'];

        if ($permission === '') {
            throw new \LogicException('The "jmonitor.dashboard.permission" option must not be empty.');
        }

        $bundles = $builder->getParameter('kernel.bundles');

        if ($permission !== null && !isset($bundles['SecurityBundle'])) {
            throw new \LogicException('The "jmonitor.dashboard.permission" option requires the SecurityBundle.');
        }

        $easyAdminEnabled = $config['easyadmin']['enabled'];
        $easyAdminPermission = null;

        if ($easyAdminEnabled) {
            Requirements::assertMet($bundles);

            $easyAdminPermission = $config['easyadmin']['permission'];

            if ($easyAdminPermission === '') {
                throw new \LogicException('The "jmonitor.easyadmin.permission" option must not be empty.');
            }

            if ($easyAdminPermission !== null && !isset($bundles['SecurityBundle'])) {
                throw new \LogicException('The "jmonitor.easyadmin.permission" option requires the SecurityBundle.');
            }
        }

        $recordingEnabled = $config['recording']['enabled'] ?? $environment !== 'test';
        $stackEnabled = $config['stack']['enabled'] && isset($bundles['FrameworkBundle']);

        $builder->setParameter('jmonitor.recording.enabled', $recordingEnabled);
        $builder->setParameter('jmonitor.recording.flush_interval', $config['recording']['flush_interval']);
        $builder->setParameter('jmonitor.recording.slow_threshold', $config['recording']['slow_threshold']);
        $builder->setParameter('jmonitor.recording.slow_routes', $config['recording']['slow_routes']);
        $builder->setParameter('jmonitor.recording.ignore_routes', $config['recording']['ignore_routes']);
        $builder->setParameter('jmonitor.recording.buffer_dir', $config['recording']['buffer_dir']);
        $builder->setParameter('jmonitor.recording.sql.enabled', $config['recording']['sql']['enabled']);
        $builder->setParameter('jmonitor.recording.sql.slow_threshold', $config['recording']['sql']['slow_threshold']);
        $builder->setParameter('jmonitor.recording.sql.n_plus_one_threshold', $config['recording']['sql']['n_plus_one_threshold']);
        $builder->setParameter('jmonitor.recording.exceptions', $config['recording']['exceptions']);
        $builder->setParameter('jmonitor.recording.users', $config['recording']['users']);
        $builder->setParameter('jmonitor.recording.http_client', $config['recording']['http_client']);
        $builder->setParameter('jmonitor.recording.cache', $config['recording']['cache']);
        $builder->setParameter('jmonitor.recording.commands.enabled', $config['recording']['commands']['enabled']);
        $builder->setParameter('jmonitor.recording.commands.ignore', $config['recording']['commands']['ignore']);
        $builder->setParameter('jmonitor.recording.messenger', $config['recording']['messenger']);
        $builder->setParameter('jmonitor.recording.scheduler', $config['recording']['scheduler']);
        $builder->setParameter('jmonitor.recording.app_id', substr(hash('xxh128', $projectDir . '|' . $environment), 0, 12));
        $builder->setParameter('jmonitor.storage.connection', $config['storage']['connection']);
        $builder->setParameter('jmonitor.storage.retention', $config['storage']['retention']);
        $builder->setParameter('jmonitor.dashboard.enabled', $config['dashboard']['enabled']);
        $builder->setParameter('jmonitor.dashboard.permission', $permission);
        $builder->setParameter('jmonitor.dashboard.permission_required', $permission !== null);
        $builder->setParameter('jmonitor.easyadmin.enabled', $easyAdminEnabled);
        $builder->setParameter('jmonitor.easyadmin.permission', $easyAdminPermission);
        $builder->setParameter('jmonitor.easyadmin.permission_required', $easyAdminPermission !== null);
        $builder->setParameter('jmonitor.logger', $config['logger'] ?: null);
        $builder->setParameter('jmonitor.ignore_checks', $config['ignore_checks']);
        $builder->setParameter('jmonitor.stack.enabled', $stackEnabled);
        $builder->setParameter('jmonitor.stack.end_of_life', $config['stack']['end_of_life']);
        $builder->setParameter('jmonitor.stack.symfony.flex', $config['stack']['symfony']['flex']);
        $builder->setParameter('jmonitor.stack.symfony.advisories', $config['stack']['symfony']['advisories']);
        $builder->setParameter('jmonitor.stack.symfony.messenger', $config['stack']['symfony']['messenger']);
        $builder->setParameter('jmonitor.stack.exclude_connections', $config['stack']['exclude_connections']);
        $builder->setParameter('jmonitor.stack.components', [
            'system' => ['enabled' => $config['stack']['system']],
            'php' => ['enabled' => $config['stack']['php']],
            'symfony' => ['enabled' => $config['stack']['symfony']['enabled']],
            'frankenphp' => ['enabled' => $config['stack']['frankenphp']['enabled']],
            'apache' => ['enabled' => $config['stack']['apache']['enabled']],
            'nginx' => ['enabled' => $config['stack']['nginx']['enabled']],
            'mysql' => ['enabled' => $config['stack']['mysql']['enabled']],
            'postgresql' => ['enabled' => $config['stack']['postgresql']['enabled']],
            'redis' => ['enabled' => $config['stack']['redis']['enabled']],
        ]);
        $builder->setParameter('jmonitor.stack.frankenphp.endpoint', $config['stack']['frankenphp']['endpoint']);
        $builder->setParameter('jmonitor.stack.apache.endpoint', $config['stack']['apache']['endpoint']);
        $builder->setParameter('jmonitor.stack.nginx.endpoint', $config['stack']['nginx']['endpoint']);
        $builder->setParameter('jmonitor.stack.mysql.connections', $config['stack']['mysql']['connections']);
        $builder->setParameter('jmonitor.stack.postgresql.connections', $config['stack']['postgresql']['connections']);
        $builder->setParameter('jmonitor.stack.postgresql.schema', $config['stack']['postgresql']['schema']);

        $container->import('../config/recording.php');
        $container->import('../config/dashboard.php');

        if ($easyAdminEnabled) {
            $container->import('../config/easyadmin.php');
        }

        if ($stackEnabled) {
            $container->import('../config/stack.php');

            $builder->getDefinition(RedisDsns::class)->replaceArgument(1, array_map(
                static fn(array $connection): mixed => $connection['dsn'],
                $config['stack']['redis']['connections'],
            ));
        }
    }

    /**
     * https://symfony.com/doc/current/components/config/definition.html
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            // Symfony refuses an environment variable left in the configuration that no service uses.
            ->validate()
                ->always(static fn(array $config): array => array_diff_key($config, ['project_api_key' => true, 'http_client' => true, 'collectors' => true]))
            ->end()
            ->children() // jmonitor
                ->scalarNode('logger')->defaultNull()->info('Name of a Psr\Log\LoggerInterface service.')->end()
                ->variableNode('project_api_key')->setDeprecated(...self::OPTION_OF_2X)->end()
                ->variableNode('http_client')->setDeprecated(...self::OPTION_OF_2X)->end()
                ->variableNode('collectors')->setDeprecated(...self::OPTION_OF_2X)->end()
                ->arrayNode('ignore_checks')
                    ->info("Identifiers of the checks to silence, e.g. ['symfony.flex_recipes'], or 'cache.low_hit_rate:<pool>' for one cache pool.")
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                    ->validate()
                        ->ifTrue(static fn(array $ids): bool => array_filter($ids, static fn(mixed $id): bool => !\is_string($id)) !== [])
                        ->thenInvalid('The "ignore_checks" option takes a list of strings.')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn(array $ids): bool => array_filter($ids, static fn(string $id): bool => str_contains($id, ':') && preg_match('/^cache\.low_hit_rate:./', $id) !== 1) !== [])
                        ->thenInvalid('The "ignore_checks" option only takes a name after "cache.low_hit_rate:", the one of a cache pool: %s')
                    ->end()
                ->end()
                ->arrayNode('recording')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultNull()->info('Record HTTP requests, console commands, messages and scheduled tasks. Defaults to true, except in the "test" environment.')->end()
                        ->integerNode('flush_interval')->defaultValue(10)->min(1)->max(300)->info('Seconds between two flushes of the buffer to the storage.')->end()
                        ->integerNode('slow_threshold')->defaultValue(1000)->min(1)->info('Duration in ms from which a request counts as slow.')->end()
                        ->arrayNode('slow_routes')
                            ->normalizeKeys(false)
                            ->useAttributeAsKey('route')
                            ->integerPrototype()->min(1)->end()
                            ->defaultValue([])
                            ->info('Duration in ms from which a request to these routes counts as slow, in place of "slow_threshold", by route name. fnmatch patterns allowed.')
                        ->end()
                        ->arrayNode('ignore_routes')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->info('Route names that are not recorded. fnmatch patterns allowed.')
                        ->end()
                        ->scalarNode('buffer_dir')->defaultNull()->info('Existing directory, writable by every user that runs PHP, in which the recording buffer gets its private subdirectory. Defaults to the system temporary directory, also used while the directory is missing: it is never created.')->end()
                        ->arrayNode('sql')
                            ->canBeDisabled()
                            ->info('Record the SQL queries run through Doctrine DBAL during a recorded request, command, message or task.')
                            ->children()
                                ->integerNode('slow_threshold')->defaultValue(100)->min(1)->info('Duration in ms from which a query counts as slow.')->end()
                                ->integerNode('n_plus_one_threshold')->defaultValue(10)->min(1)->info('Executions of the same SELECT within one request, command, message or task from which it counts as an N+1.')->end()
                            ->end()
                        ->end()
                        ->booleanNode('exceptions')->defaultTrue()->info('Count the exceptions behind the 5xx responses and those thrown by console commands, message handlers and scheduled tasks.')->end()
                        ->booleanNode('users')->defaultTrue()->info('Record the requests of each signed-in user. Requires the SecurityBundle.')->end()
                        ->booleanNode('http_client')->defaultTrue()->info('Record the outgoing calls made through the http_client service and its scoped clients, per host.')->end()
                        ->booleanNode('cache')->defaultTrue()->info('Count the reads, writes and deletes of cache.app and of the pools declared under framework.cache.pools.')->end()
                        ->arrayNode('commands')
                            ->canBeDisabled()
                            ->info('Record the console commands.')
                            ->children()
                                ->arrayNode('ignore')
                                    ->scalarPrototype()->end()
                                    ->defaultValue([])
                                    ->info('Command names that are not recorded, on top of the default ones. fnmatch patterns allowed.')
                                ->end()
                            ->end()
                        ->end()
                        ->booleanNode('messenger')->defaultTrue()->info('Record the messages handled by the Messenger workers, and the messages sent. Requires Messenger.')->end()
                        ->booleanNode('scheduler')->defaultTrue()->info('Record the tasks of the Scheduler run by the Messenger workers. Requires the Scheduler.')->end()
                    ->end()
                ->end()
                ->arrayNode('storage')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('connection')->defaultValue('default')->info('Name of the Doctrine DBAL connection that stores the metrics.')->end()
                        ->integerNode('retention')->defaultValue(604800)->min(3600)->max(604800)->info('Seconds the metrics are kept, 7 days at most.')->end()
                    ->end()
                ->end()
                ->arrayNode('dashboard')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->info('Serve the /jmonitor page.')->end()
                        ->scalarNode('permission')->defaultNull()->info('Role or attribute required to see the /jmonitor page. Requires the SecurityBundle.')->end()
                    ->end()
                ->end()
                ->arrayNode('easyadmin')
                    ->canBeEnabled()
                    ->beforeNormalization()
                        ->ifTrue(static fn(mixed $v): bool => \is_string($v) || (\is_array($v) && \is_string($v['enabled'] ?? null)))
                        ->then(static fn(): never => throw new \LogicException('The "jmonitor.easyadmin" option cannot be read from an environment variable: its routes are fixed when the container is built.'))
                    ->end()
                    ->info('Show the screens inside an EasyAdmin back office. Requires easycorp/easyadmin-bundle.')
                    ->children()
                        ->scalarNode('permission')->defaultNull()->info('Role or attribute required to see the screens in EasyAdmin. Requires the SecurityBundle.')->end()
                    ->end()
                ->end()
                ->arrayNode('stack')
                    ->canBeDisabled()
                    ->info('Read the server, PHP, Symfony, the web server and the databases live on the Stack screen.')
                    ->beforeNormalization()
                        ->ifTrue(static fn(mixed $v): bool => \is_string($v) || (\is_array($v) && \is_string($v['enabled'] ?? null)))
                        ->then(static fn(): never => throw new \LogicException('The "jmonitor.stack" option cannot be read from an environment variable: its services are registered when the container is built.'))
                    ->end()
                    ->validate()
                        ->always(static function (array $stack): array {
                            foreach (['mysql', 'postgresql'] as $component) {
                                foreach (array_keys($stack[$component]['connections']) as $name) {
                                    foreach ($stack['exclude_connections'] as $pattern) {
                                        if (fnmatch($pattern, (string) $name)) {
                                            throw new InvalidConfigurationException(\sprintf('The Doctrine connection "%s" is both listed under "jmonitor.stack.%s.connections" and excluded by "jmonitor.stack.exclude_connections".', $name, $component));
                                        }
                                    }
                                }
                            }

                            return $stack;
                        })
                    ->end()
                    ->children()
                        ->booleanNode('end_of_life')->defaultTrue()->info('Look up support dates on endoflife.date, once a day per product.')->end()
                        ->arrayNode('exclude_connections')
                            ->info('Doctrine connections the Stack screen never reads, as shell patterns (*, ?).')
                            ->beforeNormalization()
                                ->ifString()
                                ->then(static fn(string $pattern): array => [$pattern])
                            ->end()
                            ->scalarPrototype()->cannotBeEmpty()->end()
                            ->defaultValue([])
                            ->validate()
                                ->ifTrue(static fn(array $patterns): bool => array_filter($patterns, static fn(mixed $pattern): bool => !\is_string($pattern)) !== [])
                                ->thenInvalid('The "exclude_connections" option takes a list of shell patterns.')
                            ->end()
                        ->end()
                        ->enumNode('system')->values(['auto', true, false])->defaultValue('auto')->end()
                        ->enumNode('php')->values(['auto', true, false])->defaultValue('auto')->end()
                        ->arrayNode('symfony')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(static fn(mixed $v): bool => \is_string($v) || \is_bool($v))
                                ->then(static fn(string|bool $v): array => ['enabled' => $v])
                            ->end()
                            ->children()
                                ->enumNode('enabled')->values(['auto', true, false])->defaultValue('auto')->end()
                                ->booleanNode('flex')->defaultTrue()->info('Run "composer recipes" once an hour to list outdated recipes.')->end()
                                ->booleanNode('advisories')->defaultTrue()->info('Look up the security advisories of the installed packages once an hour, with "composer audit" or else on packagist.org.')->end()
                                ->booleanNode('messenger')->defaultTrue()->info('Count the messages waiting in each Messenger transport, with a command run in a separate process.')->end()
                            ->end()
                        ->end()
                        ->append(self::webServerNode('frankenphp', 'http://localhost:2019/metrics', 'URL of the Caddy metrics, served by its admin API.'))
                        ->append(self::webServerNode('apache', 'http://localhost/server-status', 'URL of the mod_status page, read in its machine-readable form (?auto).'))
                        ->append(self::webServerNode('nginx', 'http://localhost/nginx_status', 'URL of the stub_status page.'))
                        ->arrayNode('mysql')
                            ->info('Read the MySQL and MariaDB servers of the Doctrine connections.')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(static fn(mixed $v): bool => \is_string($v) || \is_bool($v))
                                ->then(static fn(string|bool $v): array => ['enabled' => $v])
                            ->end()
                            ->children()
                                ->enumNode('enabled')->values(['auto', true, false])->defaultValue('auto')->end()
                                ->append(self::connectionsNode())
                            ->end()
                        ->end()
                        ->arrayNode('postgresql')
                            ->info('Read the PostgreSQL servers of the Doctrine connections.')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(static fn(mixed $v): bool => \is_string($v) || \is_bool($v))
                                ->then(static fn(string|bool $v): array => ['enabled' => $v])
                            ->end()
                            ->children()
                                ->enumNode('enabled')->values(['auto', true, false])->defaultValue('auto')->end()
                                ->append(self::connectionsNode())
                                ->scalarNode('schema')
                                    ->info('Schema whose tables are counted and sized.')
                                    ->defaultValue('public')
                                    ->cannotBeEmpty()
                                    ->validate()
                                        ->ifTrue(static fn(mixed $schema): bool => !\is_string($schema))
                                        ->thenInvalid('The "schema" option takes the name of a schema.')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('redis')
                            ->info('Read the Redis and Valkey servers of the application.')
                            ->addDefaultsIfNotSet()
                            ->beforeNormalization()
                                ->ifTrue(static fn(mixed $v): bool => \is_string($v) || \is_bool($v))
                                ->then(static fn(string|bool $v): array => ['enabled' => $v])
                            ->end()
                            ->children()
                                ->enumNode('enabled')->values(['auto', true, false])->defaultValue('auto')->end()
                                ->arrayNode('connections')
                                    ->info('DSN of the servers to read, each under an id; those of the cache, of the sessions or REDIS_URL when empty.')
                                    ->normalizeKeys(false)
                                    ->useAttributeAsKey('id')
                                    ->beforeNormalization()
                                        ->ifTrue(static fn(mixed $v): bool => \is_array($v) && $v !== [] && array_is_list($v))
                                        ->then(static fn(): never => throw new InvalidConfigurationException('Each Redis connection needs an id.'))
                                    ->end()
                                    ->arrayPrototype()
                                        ->beforeNormalization()
                                            ->ifString()
                                            ->then(static fn(string $dsn): array => ['dsn' => $dsn])
                                        ->end()
                                        ->children()
                                            ->scalarNode('dsn')->isRequired()->cannotBeEmpty()->end()
                                        ->end()
                                        ->validate()
                                            ->ifTrue(static fn(array $connection): bool => !\is_string($connection['dsn']))
                                            ->thenInvalid('The DSN of a Redis connection is a string.')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    private static function connectionsNode(): ArrayNodeDefinition
    {
        $connections = (new ArrayNodeDefinition('connections'))
            ->info('Names of the Doctrine connections to read; all of them when empty.')
            ->normalizeKeys(false)
            ->useAttributeAsKey('name');
        $connections->arrayPrototype()->end();
        $connections->beforeNormalization()
            ->ifTrue(static fn(mixed $v): bool => \is_array($v) && array_is_list($v) && array_filter($v, static fn(mixed $name): bool => !\is_string($name)) === [])
            ->then(static fn(array $names): array => array_fill_keys($names, []))
        ->end();

        return $connections;
    }

    private static function webServerNode(string $name, string $endpoint, string $info): ArrayNodeDefinition
    {
        return (new ArrayNodeDefinition($name))
            ->addDefaultsIfNotSet()
            ->beforeNormalization()
                ->ifTrue(static fn(mixed $v): bool => \is_string($v) || \is_bool($v))
                ->then(static fn(string|bool $v): array => ['enabled' => $v])
            ->end()
            ->children()
                ->enumNode('enabled')->values(['auto', true, false])->defaultValue('auto')->end()
                ->scalarNode('endpoint')->defaultValue($endpoint)->cannotBeEmpty()->info($info)->end()
            ->end();
    }
}
