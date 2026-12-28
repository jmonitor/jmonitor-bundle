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
 *
 * A tag-aware view of a wrapped pool gets its own wrapper and reads the pool behind the first one, so a read
 * through the view counts once and the tag versions it reads do not count. The Cache screen gets the
 * names of the wrapped pools, each with the storage its adapter stands for.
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

        /** @var array<string, string> $inners wrapped service id => id of the service it wraps */
        $inners = [];
        $names = [];
        foreach ($container->findTaggedServiceIds('cache.pool') as $id => $tags) {
            $name = $tags[0]['name'] ?? $id;
            if (!\is_string($name) || !isset($declared[$name]) || $container->getDefinition($id)->isAbstract()) {
                continue;
            }

            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass());
            if (!\is_string($class) || !is_a($class, AdapterInterface::class, true)) {
                continue;
            }

            $pool = self::untraced($container, $id);
            if ($name !== self::APPLICATION_POOL && $pool->getFactory() === self::SYSTEM_FACTORY) {
                continue;
            }
            // Wrapped, a pool that computes early would compute its values online.
            if ($pool->hasMethodCall('setCallbackWrapper')) {
                continue;
            }

            $names[$name] = self::storage($container, $pool);
            $inners[$id] = self::wrap($container, $id, $name);
        }

        foreach ($container->findTaggedServiceIds('cache.taggable') as $id => $tags) {
            $name = $tags[0]['pool'] ?? null;
            if (isset($inners[$id]) || !\is_string($name) || !isset($names[$name])) {
                continue;
            }

            $view = $container->getDefinition($id);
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

        foreach ($arguments as $argument) {
            $behind = self::definition($container, $argument);
            $inner = $behind === null ? null : $container->getParameterBag()->resolveValue($behind->getClass());
            if ($behind !== null && \is_string($inner) && is_a($inner, CacheItemPoolInterface::class, true)) {
                return self::storage($container, $behind);
            }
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
