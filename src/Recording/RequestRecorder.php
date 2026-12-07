<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Recording;

use Jmonitor\JmonitorBundle\Flush\Flusher;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class RequestRecorder implements EventSubscriberInterface
{
    private const STARTED_AT = '_jmonitor_started_at';
    public const UNIT = '_jmonitor_unit';
    public const NOT_RECORDED = '_jmonitor';
    public const PROBE_HEADER = 'X-Jmonitor-Probe';
    private const MAX_REQUEST_AGE = 300;
    private const INTERNAL_ROUTE_PREFIXES = ['_wdt', '_profiler', 'jmonitor_'];
    private const STANDARD_METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
    private const RELAY_HEADERS = ['X-Forwarded-For', 'Forwarded', 'X-Real-IP', 'Via', 'X-Forwarded-Proto', 'X-Forwarded-Host', 'CF-Connecting-IP', 'True-Client-IP'];
    private const LOCAL_NETWORKS = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '100.64.0.0/10', '::1/128', 'fc00::/7', 'fe80::/10'];

    private int $handledRequests = 0;
    private bool $failureLogged = false;

    /**
     * @param list<string> $ignoreRoutes fnmatch patterns on the route name
     */
    public function __construct(
        private readonly Recorder $recorder,
        private readonly Flusher $flusher,
        private readonly array $ignoreRoutes = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly bool $enabled = true,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 4096],
            KernelEvents::TERMINATE => [['onTerminate', 1024], ['onTerminateFlush', -1024]],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            if (!$event->isMainRequest()) {
                return;
            }

            if ($this->handledRequests++ > 0) {
                memory_reset_peak_usage();
            }

            $now = microtime(true);
            $request = $event->getRequest();
            $startedAt = $request->server->get('REQUEST_TIME_FLOAT');

            if (!\is_float($startedAt) || $startedAt < $now - self::MAX_REQUEST_AGE || $startedAt > $now) {
                $startedAt = $now;
            }

            $request->attributes->set(self::STARTED_AT, $startedAt);
            $request->attributes->set(self::UNIT, $this->recorder->begin(Entry::TYPE_REQUEST, $startedAt));
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            $now = microtime(true);
            $request = $event->getRequest();
            $token = $request->attributes->get(self::UNIT);
            $startedAt = $request->attributes->get(self::STARTED_AT);

            if (!\is_int($token) || !\is_float($startedAt)) {
                return;
            }

            $route = self::route($request);
            if ($this->isIgnored($request, $route)) {
                $this->recorder->discard($token);

                return;
            }

            $this->recorder->end(
                $token,
                self::method($request) . ' ' . (\is_string($route) ? $route : '(unmatched)'),
                ($now - $startedAt) * 1000,
                ['status' => $event->getResponse()->getStatusCode(), 'memory' => memory_get_peak_usage(true)],
            );
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    public function onTerminateFlush(TerminateEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            $this->flusher->flushIfDue();
        } catch (\Throwable $e) {
            $this->logFailure($e);
        }
    }

    /**
     * The name a localized route was declared under, shared by its locales.
     */
    private static function route(Request $request): mixed
    {
        $route = $request->attributes->get('_route');
        $canonical = $request->attributes->get('_canonical_route');

        return \is_string($route) && \is_string($canonical) && $canonical !== '' ? $canonical : $route;
    }

    private static function method(Request $request): string
    {
        try {
            $method = $request->getMethod();
        } catch (SuspiciousOperationException) {
            return 'OTHER';
        }

        return \in_array($method, self::STANDARD_METHODS, true) ? $method : 'OTHER';
    }

    private function isIgnored(Request $request, mixed $route): bool
    {
        if ($request->attributes->get(self::NOT_RECORDED) === true) {
            return true;
        }

        if (!\is_string($route)) {
            return self::isLocalProbe($request);
        }

        foreach (self::INTERNAL_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        foreach ($this->ignoreRoutes as $pattern) {
            if (fnmatch($pattern, $route)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A status page probe of the stack that fell on the application. Anyone can send the header: the request
     * must also come straight from this machine or its private network, not relayed by a proxy, behind which
     * every visitor has a local address.
     */
    private static function isLocalProbe(Request $request): bool
    {
        if (!$request->headers->has(self::PROBE_HEADER)) {
            return false;
        }

        foreach (self::RELAY_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }

        $client = $request->server->get('REMOTE_ADDR');

        if (!\is_string($client) || $client === '') {
            return false;
        }

        return IpUtils::checkIp($client, self::LOCAL_NETWORKS) || $client === $request->server->get('SERVER_ADDR');
    }

    private function logFailure(\Throwable $e): void
    {
        if ($this->failureLogged) {
            return;
        }

        $this->failureLogged = true;
        $this->logger?->error('JMonitor could not record a request: ' . $e->getMessage(), ['exception' => $e]);
    }
}
