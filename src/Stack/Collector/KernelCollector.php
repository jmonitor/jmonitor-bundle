<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

use Jmonitor\Collector\CollectorInterface;
use Symfony\Component\HttpKernel\KernelInterface;

final readonly class KernelCollector implements CollectorInterface
{
    public function __construct(
        private KernelInterface $kernel,
    ) {}

    /**
     * @return array{env: string, debug: bool, version: ?string, bundles: list<string>, php: array{opcache: bool, apcu: bool, realpath_cache_size: string|false, realpath_cache_ttl: string|false}}
     */
    public function collect(): array
    {
        return [
            'env' => $this->kernel->getEnvironment(),
            'debug' => $this->kernel->isDebug(),
            'version' => $this->version(),
            'bundles' => array_keys($this->kernel->getBundles()),
            'php' => self::php(),
        ];
    }

    /**
     * What Symfony recommends of the PHP that runs it.
     *
     * @return array{opcache: bool, apcu: bool, realpath_cache_size: string|false, realpath_cache_ttl: string|false}
     */
    private static function php(): array
    {
        $cli = \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg';

        return [
            'opcache' => extension_loaded('Zend OPcache') && filter_var(ini_get($cli ? 'opcache.enable_cli' : 'opcache.enable'), \FILTER_VALIDATE_BOOL),
            'apcu' => function_exists('apcu_enabled') && apcu_enabled(),
            'realpath_cache_size' => ini_get('realpath_cache_size'),
            'realpath_cache_ttl' => ini_get('realpath_cache_ttl'),
        ];
    }

    public function getVersion(): int
    {
        return 1;
    }

    public function getName(): string
    {
        return 'symfony';
    }

    private function version(): ?string
    {
        $constant = $this->kernel::class . '::VERSION';

        return defined($constant) && is_string(constant($constant)) ? constant($constant) : null;
    }
}
