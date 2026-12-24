<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\DependencyInjection;

use Jmonitor\JmonitorBundle\Command\SetupCommand;
use Jmonitor\JmonitorBundle\Dashboard\Screen\QueriesScreen;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Jmonitor\JmonitorBundle\Flush\LabelSync;
use Jmonitor\JmonitorBundle\Recording\CommandRecorder;
use Jmonitor\JmonitorBundle\Recording\ExceptionRecorder;
use Jmonitor\JmonitorBundle\Recording\HttpClient\CallRecorder;
use Jmonitor\JmonitorBundle\Recording\MessengerRecorder;
use Jmonitor\JmonitorBundle\Recording\Recorder;
use Jmonitor\JmonitorBundle\Recording\RequestRecorder;
use Jmonitor\JmonitorBundle\Recording\Sql\Dbal\Middleware;
use Jmonitor\JmonitorBundle\Recording\UserRecorder;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalReader;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalStorage;
use Jmonitor\JmonitorBundle\Storage\Dbal\DbalTables;
use Jmonitor\JmonitorBundle\Storage\Dbal\SchemaAssetFilter;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Jmonitor\JmonitorBundle\Storage\StorageTablesInterface;
use Jmonitor\JmonitorBundle\Storage\StorageInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class StorageConnectionPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('jmonitor.storage.connection')) {
            return;
        }

        if ($container->has(sprintf('doctrine.dbal.%s_connection', $container->getParameter('jmonitor.storage.connection')))) {
            return;
        }

        foreach ([RequestRecorder::class, CommandRecorder::class, MessengerRecorder::class, Flusher::class, DbalStorage::class, DbalReader::class, DbalTables::class, SchemaAssetFilter::class, SetupCommand::class, Middleware::class, LabelSync::class] as $id) {
            $container->removeDefinition($id);
        }

        // Nothing opens a unit any more: what only adds to one goes too, and with the recorder the wrappers
        // of the cache pools and of the HTTP clients, which HttpClientPass and CachePoolPass only set around it.
        foreach ([Recorder::class, ExceptionRecorder::class, UserRecorder::class, CallRecorder::class] as $id) {
            $container->removeDefinition($id);
        }

        foreach ([StorageInterface::class, ReaderInterface::class, StorageTablesInterface::class] as $alias) {
            $container->removeAlias($alias);
        }

        if ($container->hasDefinition(QueriesScreen::class)) {
            $container->getDefinition(QueriesScreen::class)->replaceArgument(0, false);
        }
    }
}
