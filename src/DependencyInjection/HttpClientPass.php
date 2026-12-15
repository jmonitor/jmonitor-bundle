<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\DependencyInjection;

use Jmonitor\JmonitorBundle\Dashboard\Screen\HttpScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentDigest;
use Jmonitor\JmonitorBundle\Recording\HttpClient\CallRecorder;
use Jmonitor\JmonitorBundle\Recording\HttpClient\RecordingHttpClient;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class HttpClientPass implements CompilerPassInterface
{
    /** The lowest priority wraps outermost: a call retried by the application is measured once, retries included. */
    private const DECORATION_PRIORITY = -1024;

    public function process(ContainerBuilder $container): void
    {
        $clients = array_keys($container->findTaggedServiceIds('http_client.client'));

        if ($clients === []) {
            $container->removeDefinition(HttpScreen::class);
            $container->removeDefinition(CallRecorder::class);

            $overview = $container->getDefinition(OverviewScreen::class);
            $overview->replaceArgument(6, [
                new Definition(AbsentDigest::class, ['HTTP calls', 'HTTP client not enabled', '%jmonitor.recording.http_client%']),
                ...$overview->getArgument(6),
            ]);

            return;
        }

        if (!$container->hasDefinition(CallRecorder::class)) {
            return;
        }

        foreach ($clients as $id) {
            $container->register('.jmonitor.recording.' . $id, RecordingHttpClient::class)
                ->setDecoratedService($id, null, self::DECORATION_PRIORITY)
                ->setArguments([new Reference('.inner'), new Reference(CallRecorder::class)]);
        }
    }
}
