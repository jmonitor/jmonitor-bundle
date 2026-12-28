<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\DependencyInjection;

use Jmonitor\JmonitorBundle\Dashboard\Screen\CacheScreen;
use Jmonitor\JmonitorBundle\Recording\Cache\RecordingAdapter;
use Jmonitor\JmonitorBundle\Recording\Cache\RecordingTagAwareAdapter;
use Jmonitor\JmonitorBundle\Recording\Recorder;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\CouchbaseCollectionAdapter;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Cache\Adapter\PhpArrayAdapter;
use Symfony\Component\Cache\Adapter\PhpFilesAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\Psr16Adapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\RedisTagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wraps cache.app and the pools the application declares, each service keeping its id, tags and visibility.
 * A pool decorated by an adapter is wrapped around its decorator, under the name of the pool.
 *
 * A tag-aware view of a wrapped pool gets its own wrapper and reads the pool behind the first one, so a read
 * through the view counts once and the tag versions it reads do not count; so does a view behind a decorator.
 * The Cache screen gets the names of the wrapped pools, each with the storage its adapter stands for.
 */
final class CachePoolPass implements CompilerPassInterface
{
    public const DECLARED_POOLS = '.jmonitor.recording.cache.declared_pools';

    private const APPLICATION_POOL = 'cache.app';
    private const SYSTEM_FACTORY = [AbstractAdapter::class, 'createSystemCache'];
    private const SYSTEM_STORAGE = 'PHP files';
    private const STORAGES = [
        ApcuAdapter::class => 'APCu',
        ArrayAdapter::class => 'Array',
        CouchbaseCollectionAdapter::class => 'Couchbase',
        DoctrineDbalAdapter::class => 'Doctrine DBAL',
        FilesystemAdapter::class => 'Filesystem',
        FilesystemTagAwareAdapter::class => 'Filesystem',
        MemcachedAdapter::class => 'Memcached',
        NullAdapter::class => 'Null',
        PdoAdapter::class => 'PDO',
        PhpArrayAdapter::class => 'PHP array',
        PhpFilesAdapter::class => self::SYSTEM_STORAGE,
        ProxyAdapter::class => 'PSR-6',
        Psr16Adapter::class => 'PSR-16',
        RedisAdapter::class => 'Redis',
        RedisTagAwareAdapter::class => 'Redis',
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(Recorder::class) || $container->getParameter('jmonitor.recording.cache') === false) {
            return;
        }

        $declared = $container->hasParameter(self::DECLARED_POOLS) ? (array) $container->getParameter(self::DECLARED_POOLS) : [];
        $declared = array_flip([self::APPLICATION_POOL, ...array_filter($declared, '\is_string')]);
        $decorated = self::decorated($container, array_keys($declared));

        /** @var array<string, string> $inners wrapped service id => id of the service it wraps */
        $inners = [];
        $names = [];
        /** @var array<string, string> $wrapped name of a pool => id of its wrapped service */
        $wrapped = [];
        foreach ($container->findTaggedServiceIds('cache.pool') as $id => $tags) {
            $name = $tags[0]['name'] ?? (isset($declared[$id]) ? $id : $decorated[$id] ?? $id);
            if (!\is_string($name) || !isset($declared[$name]) || $container->getDefinition($id)->isAbstract()) {
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass());
            if (!\is_string($class) || !is_a($class, AdapterInterface::class, true)) {
                continue;
            }

            $pool = self::untraced($container, $id);
            if (self::isLeftAlone($container, $pool, $name)) {
                continue;
            }

            $names[$name] = self::storage($container, $pool);
            $wrapped[$name] = $id;
            $inners[$id] = self::wrap($container, $id, $name);
        }

        foreach ($container->findTaggedServiceIds('cache.taggable') as $id => $tags) {
            $name = $tags[0]['pool'] ?? null;
            if (isset($inners[$id]) || !\is_string($name) || !isset($names[$name])) {
                continue;
            }

            $view = $container->getDefinition($id);
            for ($behind = $view; $behind !== null; $behind = self::received($container, $behind)) {
                if (\in_array($wrapped[$name], array_map('strval', array_filter($behind->getArguments(), static fn(mixed $argument): bool => $argument instanceof Reference)), true)) {
                    $view = $behind;
                    break;
                }
            }
            $view->setArguments(self::bypass($view->getArguments(), $inners));
            self::wrap($container, $id, $name);
        }

        if ($container->hasDefinition(CacheScreen::class)) {
            $container->getDefinition(CacheScreen::class)->replaceArgument(2, $names);
        }

        if ($container->hasDefinition('data_collector.cache')) {
            $collector = $container->getDefinition('data_collector.cache');
            $calls = [];
            foreach ($collector->getMethodCalls() as $call) {
                $call[1] = self::bypass($call[1], $inners);
                $calls[] = $call;
            }
            $collector->setMethodCalls($calls);
        }
    }

    /** @return string the id the wrapped definition moves to */
    private static function wrap(ContainerBuilder $container, string $id, string $name): string
    {
        $definition = $container->getDefinition($id);
        $innerId = $id . '.jmonitor_inner';
        $class = $container->getParameterBag()->resolveValue($definition->getClass());

        $wrapper = new Definition(
            \is_string($class) && is_a($class, TagAwareAdapterInterface::class, true) ? RecordingTagAwareAdapter::class : RecordingAdapter::class,
            [new Reference($innerId), new Reference(Recorder::class), $name],
        );
        $wrapper->setTags($definition->getTags());
        $wrapper->setPublic($definition->isPublic());

        $definition->setTags([]);
        $definition->setPublic(false);
        $container->setDefinition($innerId, $definition);
        $container->setDefinition($id, $wrapper);

        return $innerId;
    }

    /** The definition of the pool itself, under any TraceableAdapter around it. */
    private static function untraced(ContainerBuilder $container, string $id): Definition
    {
        $definition = $container->findDefinition($id);
        while (is_a((string) $definition->getClass(), TraceableAdapter::class, true)
            && ($inner = $definition->getArguments()[0] ?? null) instanceof Reference
        ) {
            $definition = $container->findDefinition((string) $inner);
        }

        return $definition;
    }

    /**
     * The service each name leads to when it is an alias, which is what decorating a pool leaves of its name.
     *
     * @param list<string> $names
     *
     * @return array<string, string> service id => name
     */
    private static function decorated(ContainerBuilder $container, array $names): array
    {
        $decorated = [];
        foreach ($names as $name) {
            $id = $name;
            $seen = [];
            while ($container->hasAlias($id) && !isset($seen[$id])) {
                $seen[$id] = true;
                $id = (string) $container->getAlias($id);
            }

            if ($id !== $name) {
                $decorated[$id] = $name;
            }
        }

        return $decorated;
    }

    /**
     * A pool built on the system adapter, cache.app apart, or one that computes early, which a wrapper would make
     * compute its values online: the pool itself or one it receives.
     */
    private static function isLeftAlone(ContainerBuilder $container, Definition $pool, string $name): bool
    {
        for ($behind = $pool; $behind !== null; $behind = self::received($container, $behind)) {
            if ($name !== self::APPLICATION_POOL && $behind->getFactory() === self::SYSTEM_FACTORY) {
                return true;
            }
            if ($behind->hasMethodCall('setCallbackWrapper')) {
                return true;
            }
        }

        return false;
    }

    /** The first pool among the arguments of an adapter that stands for no storage of its own. */
    private static function received(ContainerBuilder $container, Definition $pool): ?Definition
    {
        $own = $container->getParameterBag()->resolveValue($pool->getClass());
        foreach (array_keys(self::STORAGES) as $adapter) {
            if (\is_string($own) && is_a($own, $adapter, true)) {
                return null;
            }
        }

        foreach ($pool->getArguments() as $argument) {
            $behind = self::definition($container, $argument);
            $class = $behind === null ? null : $container->getParameterBag()->resolveValue($behind->getClass());
            if ($behind !== null && \is_string($class) && is_a($class, CacheItemPoolInterface::class, true)) {
                return $behind;
            }
        }

        return null;
    }

    /**
     * Where a pool keeps its items, by the class of its adapter: each one of a chain and, for an adapter Symfony does
     * not ship, the pool it receives, else the name of its class.
     */
    private static function storage(ContainerBuilder $container, Definition $pool): string
    {
        if ($pool->getFactory() === self::SYSTEM_FACTORY) {
            return self::SYSTEM_STORAGE;
        }

        $class = $container->getParameterBag()->resolveValue($pool->getClass());
        $class = \is_string($class) ? $class : '';
        $arguments = $pool->getArguments();

        if (is_a($class, ChainAdapter::class, true) && \is_array($arguments[0] ?? null)) {
            $chained = array_filter(array_map(static fn(mixed $adapter): ?Definition => self::definition($container, $adapter), $arguments[0]));

            return implode(' + ', array_unique(array_map(static fn(Definition $adapter): string => self::storage($container, $adapter), $chained)));
        }

        foreach (self::STORAGES as $adapter => $storage) {
            if (is_a($class, $adapter, true)) {
                return $storage;
            }
        }

        if (($behind = self::received($container, $pool)) !== null) {
            return self::storage($container, $behind);
        }

        if (!class_exists($class) || (new \ReflectionClass($class))->isAbstract()) {
            return '';
        }

        $name = substr((string) strrchr('\\' . $class, '\\'), 1);

        return preg_replace('/(?<=.)Adapter$/', '', $name) ?? $name;
    }

    private static function definition(ContainerBuilder $container, mixed $argument): ?Definition
    {
        if ($argument instanceof Reference) {
            $id = (string) $argument;

            return $container->hasDefinition($id) || $container->hasAlias($id) ? self::untraced($container, $id) : null;
        }

        return $argument instanceof Definition ? $argument : null;
    }

    /**
     * @param array<mixed>          $arguments
     * @param array<string, string> $inners
     *
     * @return array<mixed>
     */
    private static function bypass(array $arguments, array $inners): array
    {
        foreach ($arguments as $index => $argument) {
            if ($argument instanceof Reference && isset($inners[(string) $argument])) {
                $arguments[$index] = new Reference($inners[(string) $argument], $argument->getInvalidBehavior());
            }
        }

        return $arguments;
    }
}
