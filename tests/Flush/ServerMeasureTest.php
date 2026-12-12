<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Flush;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Flush\ServerMeasure;
use Jmonitor\JmonitorBundle\Stack\Collector\ProcSystemAdapter;
use Jmonitor\JmonitorBundle\Stack\WebNode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ServerMeasureTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../Stack/Fixtures/proc';

    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            (new Filesystem())->remove($this->dir);
        }
    }

    public function testItMeasuresTheMemoryAndTheLoadAgainstTheCores(): void
    {
        $values = $this->measure('bare')->take();

        static::assertSame(50.0, $values[Metric::SYSTEM_MEMORY]);
        if (\PHP_OS_FAMILY === 'Linux') {
            static::assertEqualsWithDelta(sys_getloadavg()[0] / 4 * 100, $values[Metric::SYSTEM_CPU], 5.0);
        }
    }

    public function testTheMemoryIsTheOneOfTheCgroupUnderItsLimit(): void
    {
        $values = $this->measure('cgroup-v2')->take();

        static::assertSame(39.0625, $values[Metric::SYSTEM_MEMORY]);
    }

    public function testTheDiskIsTheShareUsedOfItsFileSystem(): void
    {
        $dir = self::FIXTURES . '/bare';
        $disk = sys_get_temp_dir();
        $values = (new ServerMeasure(new WebNode('web1'), true, new ProcSystemAdapter($dir . '/proc', $dir . '/cgroup'), 'Linux', $disk))->take();
        $total = (float) disk_total_space($disk);

        static::assertEqualsWithDelta(($total - (float) disk_free_space($disk)) / $total * 100, $values[Metric::SYSTEM_DISK], 0.5);
    }

    public function testEachMeasureIsReadAgain(): void
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-server-measure-' . bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->mirror(self::FIXTURES . '/bare', $this->dir);
        $measure = new ServerMeasure(new WebNode('web1'), true, new ProcSystemAdapter($this->dir . '/proc', $this->dir . '/cgroup'), 'Linux');

        static::assertSame(50.0, $measure->take()[Metric::SYSTEM_MEMORY]);

        $filesystem->dumpFile($this->dir . '/proc/meminfo', "MemTotal: 8388608 kB\nMemAvailable: 2097152 kB\n");

        static::assertSame(75.0, $measure->take()[Metric::SYSTEM_MEMORY]);
    }

    public function testNothingIsMeasuredWhenRecordingIsOffOrOutsideLinux(): void
    {
        $adapter = new ProcSystemAdapter(self::FIXTURES . '/bare/proc', self::FIXTURES . '/bare/cgroup');

        static::assertSame([], (new ServerMeasure(new WebNode('web1'), false, $adapter, 'Linux'))->take());
        static::assertSame([], (new ServerMeasure(new WebNode('web1'), true, $adapter, 'Darwin'))->take());
    }

    public function testWhatCannotBeReadIsLeftOut(): void
    {
        $missing = sys_get_temp_dir() . '/jmonitor-missing-' . bin2hex(random_bytes(4));
        $values = (new ServerMeasure(new WebNode('web1'), true, new ProcSystemAdapter($missing, $missing), 'Linux', $missing))->take();

        static::assertSame([], $values);
    }

    public function testTheKeyIsTheNameOfTheWebServer(): void
    {
        static::assertSame('web1', $this->measure('bare')->key());
        static::assertSame('', (new ServerMeasure(new WebNode('')))->key());
    }

    private function measure(string $fixture): ServerMeasure
    {
        $dir = self::FIXTURES . '/' . $fixture;

        return new ServerMeasure(new WebNode('web1'), true, new ProcSystemAdapter($dir . '/proc', $dir . '/cgroup'), 'Linux');
    }
}
