<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

use Composer\Autoload\ClassLoader;
use Jmonitor\Collector\CollectorInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Translation\Translator;
use Symfony\Polyfill\DeepClone\DeepClone;

final readonly class KernelCollector implements CollectorInterface
{
    /** the settings of php.ini that Symfony recommends a value for */
    private const SETTINGS = [
        'opcache.memory_consumption',
        'opcache.interned_strings_buffer',
        'opcache.max_accelerated_files',
        'opcache.validate_timestamps',
        'opcache.preload',
        'realpath_cache_size',
        'realpath_cache_ttl',
    ];

    public function __construct(
        private KernelInterface $kernel,
    ) {}

    /**
     * @return array{
     *     env: string,
     *     debug: bool,
     *     version: ?string,
     *     bundles: list<string>,
     *     php: array<string, string|bool|null>,
     *     application: array{built_at: ?int, single_file: ?bool, locales: ?list<string>, authoritative: ?bool, deepclone: ?bool},
     * }
     */
    public function collect(): array
    {
        return [
            'env' => $this->kernel->getEnvironment(),
            'debug' => $this->kernel->isDebug(),
            'version' => $this->version(),
            'bundles' => array_keys($this->kernel->getBundles()),
            'php' => self::php(),
            'application' => $this->application(),
        ];
    }

    /**
     * What Symfony recommends of the PHP that runs it.
     *
     * @return array<string, string|bool|null> a setting as php.ini writes it, null when PHP does not know it
     */
    private static function php(): array
    {
        $cli = \PHP_SAPI === 'cli' || \PHP_SAPI === 'phpdbg';
        $php = ['opcache' => extension_loaded('Zend OPcache') && filter_var(ini_get($cli ? 'opcache.enable_cli' : 'opcache.enable'), \FILTER_VALIDATE_BOOL)];

        foreach (self::SETTINGS as $setting) {
            $value = ini_get($setting);
            $php[$setting] = $value === false ? null : $value;
        }

        return $php;
    }

    /**
     * What Symfony recommends of the application as it is deployed.
     *
     * @return array{built_at: ?int, single_file: ?bool, locales: ?list<string>, authoritative: ?bool, deepclone: ?bool}
     */
    private function application(): array
    {
        $container = $this->kernel->getContainer();
        $builtAt = $container->hasParameter('container.build_time') ? $container->getParameter('container.build_time') : null;
        $locales = class_exists(Translator::class) && $container->hasParameter('kernel.enabled_locales') ? $container->getParameter('kernel.enabled_locales') : null;

        return [
            'built_at' => is_int($builtAt) ? $builtAt : null,
            'single_file' => self::singleFile($container),
            'locales' => is_array($locales) ? array_values(array_filter($locales, is_string(...))) : null,
            'authoritative' => self::authoritative(),
            'deepclone' => extension_loaded('deepclone') ? true : (class_exists(DeepClone::class) ? false : null),
        ];
    }

    /**
     * Whether the container was dumped into one file: the factories of its services are then methods of its class,
     * and it loads none from a file of its own. Null for a container that was not dumped into files at all.
     */
    private static function singleFile(ContainerInterface $container): ?bool
    {
        if (!$container instanceof Container || !$container->hasParameter('container.build_hash') || !property_exists(Container::class, 'fileMap')) {
            return null;
        }

        $files = (new \ReflectionProperty(Container::class, 'fileMap'))->getValue($container);

        return is_array($files) ? $files === [] : null;
    }

    /**
     * Whether no autoloader of Composer looks a class up in the files: null without Composer.
     */
    private static function authoritative(): ?bool
    {
        if (!class_exists(ClassLoader::class)) {
            return null;
        }

        $loaders = ClassLoader::getRegisteredLoaders();

        return $loaders === [] ? null : array_filter($loaders, static fn(ClassLoader $loader): bool => !$loader->isClassMapAuthoritative()) === [];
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
