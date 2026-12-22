<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Collector;

use Jmonitor\JmonitorBundle\Stack\Collector\KernelCollector;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

final class KernelCollectorTest extends TestCase
{
    public function testItDescribesTheKernel(): void
    {
        $kernel = new TestKernel('test', true, withDoctrine: false, withHttpClient: false);
        $kernel->boot();

        try {
            $collector = new KernelCollector($kernel);
            $data = $collector->collect();
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($kernel->getVarDir());
        }

        self::assertSame('symfony', $collector->getName());
        self::assertSame(['env', 'debug', 'version', 'bundles', 'php', 'application'], array_keys($data));
        self::assertSame('test', $data['env']);
        self::assertTrue($data['debug']);
        self::assertSame(Kernel::VERSION, $data['version']);
        self::assertContains('FrameworkBundle', $data['bundles']);
        self::assertContains('JmonitorBundle', $data['bundles']);
        self::assertTrue(array_is_list($data['bundles']));
        self::assertSame(ini_get('realpath_cache_size'), $data['php']['realpath_cache_size']);
        self::assertSame(ini_get('realpath_cache_ttl'), $data['php']['realpath_cache_ttl']);
        self::assertIsBool($data['php']['opcache']);
        self::assertSame(
            ['opcache', 'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.validate_timestamps', 'opcache.preload', 'realpath_cache_size', 'realpath_cache_ttl'],
            array_keys($data['php']),
            'what the performance page of Symfony gives a value for',
        );

        foreach (array_diff_key($data['php'], ['opcache' => true]) as $name => $value) {
            self::assertSame(ini_get($name) === false ? null : ini_get($name), $value, $name);
        }
    }

    public function testItDescribesHowTheApplicationIsBuilt(): void
    {
        $before = time();
        $kernel = new TestKernel('test', true, withDoctrine: false, withHttpClient: false);
        $kernel->boot();

        try {
            $application = (new KernelCollector($kernel))->collect()['application'];
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($kernel->getVarDir());
        }

        self::assertSame(['built_at', 'single_file', 'locales', 'authoritative', 'deepclone'], array_keys($application));
        self::assertIsInt($application['built_at']);
        self::assertLessThanOrEqual(time(), $application['built_at']);
        self::assertGreaterThan($before - 86_400 * 365 * 10, $application['built_at'], 'a time, not a counter');
        self::assertFalse($application['single_file'], 'the container of the tests keeps a file per service');
        self::assertFalse($application['authoritative'], 'the autoloader of a development install still looks on the disk');
        self::assertSame(\extension_loaded('deepclone'), $application['deepclone'] === true);

        if ($application['locales'] !== null) {
            self::assertTrue(array_is_list($application['locales']));
        }
    }
}
