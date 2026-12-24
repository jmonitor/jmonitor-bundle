<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Aggregation;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\HotKeys;
use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class HotKeysTest extends TestCase
{
    private string $dir;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-hot-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->clock = new MockClock('@1000');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testHeavyKeysStayAndTheKeptSetDoesNotGrowWithTheNumberOfFlushes(): void
    {
        mt_srand(7);
        $registry = $this->registry();
        $heavy = [];
        for ($i = 0; $i < 10; ++$i) {
            $heavy['heavy-' . $i] = 50.0;
        }
        $union = [];

        for ($call = 1; $call <= 60; ++$call) {
            $weights = $heavy;
            for ($i = 0; $i < 2000; ++$i) {
                $weights['light-' . mt_rand(1, 20_000)] = mt_rand(100, 300) / 100;
            }

            $kept = $registry->select(Family::Query, $weights, 200);

            static::assertLessThanOrEqual(200, \count($kept));
            static::assertLessThanOrEqual(1000, \count($registry->keys(Family::Query)));
            if ($call >= 2) {
                static::assertSame($heavy, array_intersect_key($heavy, $kept), 'call ' . $call);
            }
            $union += $kept;
            $this->clock->sleep(10);
        }

        static::assertLessThanOrEqual(600, \count($union));
    }

    public function testAnIdleKeyIsForgotten(): void
    {
        $registry = $this->registry();
        $registry->select(Family::Query, ['old' => 100.0], 200);
        $this->clock->sleep(10 * 3600);

        $fresh = [];
        for ($i = 0; $i < 1000; ++$i) {
            $fresh['new-' . $i] = 1.0;
        }
        $registry->select(Family::Query, $fresh, 200);

        static::assertNotContains('old', $registry->keys(Family::Query));
    }

    public function testAKeyNotSeenForLongerThanTheFiguresAreKeptIsForgotten(): void
    {
        $registry = new HotKeys(new BufferDirectory($this->dir, 'app'), $this->clock, forgetAfterSeconds: 7 * 86400);
        $registry->select(Family::User, ['alice@example.com' => 100.0, 'bob@example.com' => 1.0], 200);
        $registry->commit();
        $file = $this->dir . '/jmonitor-app-u' . posix_geteuid() . '/hot-keys.json';

        $this->clock->sleep(7 * 86400);
        $registry->select(Family::User, ['bob@example.com' => 1.0], 200);
        static::assertSame(['alice@example.com', 'bob@example.com'], $this->sorted($registry->keys(Family::User)));

        $this->clock->sleep(1);
        $registry->select(Family::User, ['bob@example.com' => 1.0], 200);
        $registry->commit();

        static::assertSame(['bob@example.com'], $registry->keys(Family::User));
        static::assertStringNotContainsString('alice', (string) file_get_contents($file));
        static::assertSame(['bob@example.com'], $this->registry()->keys(Family::User));
    }

    public function testAFlushThatSeesNoKeyOfAFamilyStillForgetsItsOldOnes(): void
    {
        $registry = $this->registry();
        $registry->select(Family::User, ['alice@example.com' => 100.0], 200);
        $this->clock->sleep(7 * 86400 + 1);

        static::assertSame([], $registry->select(Family::User, [], 200));
        static::assertSame([], $registry->keys(Family::User));
    }

    public function testForgettingDeletesTheRegisterWithWhatWasReadOfIt(): void
    {
        $registry = $this->registry();
        $registry->select(Family::User, ['alice@example.com' => 100.0], 200);
        $registry->commit();
        $directory = $this->dir . '/jmonitor-app-u' . posix_geteuid();
        file_put_contents($directory . '/hot-keys.json.tmp', '{"alice@example.com"');

        $registry->forget();

        static::assertSame([], glob($directory . '/hot-keys*'));
        static::assertSame([], $registry->keys(Family::User));
        static::assertSame([], $this->registry()->keys(Family::User));
    }

    public function testFamiliesDoNotShareTheirCounters(): void
    {
        $registry = $this->registry();
        $registry->select(Family::Query, ['shared' => 100.0, 'query-only' => 1.0], 200);

        static::assertSame(['only' => true], $registry->select(Family::NPlusOne, ['shared' => 1.0, 'only' => 5.0], 1));
        static::assertSame(['query-only', 'shared'], $this->sorted($registry->keys(Family::Query)));
        static::assertSame(['only', 'shared'], $this->sorted($registry->keys(Family::NPlusOne)));
    }

    public function testTheRegistrySurvivesOnlyWhenCommitted(): void
    {
        $this->registry()->select(Family::Query, ['lost' => 10.0], 200);

        static::assertSame([], $this->registry()->keys(Family::Query));

        $registry = $this->registry();
        $registry->select(Family::Query, ['kept' => 10.0, 'other' => 1.0], 1);
        $registry->commit();

        $reloaded = $this->registry();
        static::assertSame(['kept', 'other'], $this->sorted($reloaded->keys(Family::Query)));
        static::assertSame(['kept' => true], $reloaded->select(Family::Query, ['kept' => 1.0, 'other' => 1.0], 1));
    }

    public function testKeysTheRegistryHoldsAsNumbersStayStrings(): void
    {
        $registry = $this->registry();
        $registry->select(Family::Query, ['123' => 10.0], 200);
        $registry->commit();

        static::assertSame(['123'], $this->registry()->keys(Family::Query));
    }

    public function testResetDiscardsWhatWasNotCommitted(): void
    {
        $registry = $this->registry();
        $registry->select(Family::Query, ['committed' => 10.0], 200);
        $registry->commit();
        $registry->select(Family::Query, ['committed' => 10.0, 'pending' => 10.0], 200);

        $registry->reset();

        static::assertSame(['committed'], $registry->keys(Family::Query));
        static::assertSame(['committed' => true], $registry->select(Family::Query, ['committed' => 0.0], 200));
    }

    public function testACorruptFileStartsAnEmptyRegistry(): void
    {
        foreach (['{oops', '[]', '{"version":99,"families":[]}', '{"version":2,"families":{"query":{"at":"x","keys":7}}}', '{"version":1,"families":{"query":{"at":1000,"keys":[["old",1.0,true]]}}}', '{"version":2,"families":{"query":{"at":1000,"keys":[["old",1.0,true]]}}}'] as $content) {
            $directory = new BufferDirectory($this->dir, 'app');
            file_put_contents($directory->path() . '/hot-keys.json', $content);
            $registry = new HotKeys($directory, $this->clock);

            static::assertSame(['a' => true], $registry->select(Family::Query, ['a' => 1.0], 200), $content);
            static::assertSame(['a'], $registry->keys(Family::Query));
        }
    }

    public function testAnUnusableDirectoryDoesNotFail(): void
    {
        touch($this->dir . '/file');
        $directory = new BufferDirectory($this->dir . '/file', 'app');
        static::assertNull($directory->path());
        $registry = new HotKeys($directory, $this->clock);

        static::assertSame(['a' => true], $registry->select(Family::Query, ['a' => 1.0], 200));
        $registry->commit();

        static::assertSame(['a'], $registry->keys(Family::Query));
    }

    public function testTiesAreBrokenAlphabetically(): void
    {
        static::assertSame(['a' => true, 'b' => true], $this->registry()->select(Family::Query, ['c' => 1.0, 'b' => 1.0, 'a' => 1.0], 2));
    }

    public function testTheFileIsPrivateAndLeavesNoTemporaryFile(): void
    {
        $registry = $this->registry();
        $registry->select(Family::Query, ['a' => 1.0], 200);
        $registry->commit();

        $files = glob($this->dir . '/*/hot-keys.json') ?: [];
        static::assertCount(1, $files);
        static::assertSame(0, fileperms($files[0]) & 0o077);
        static::assertSame(['hot-keys.json'], array_map('basename', glob(\dirname($files[0]) . '/*') ?: []));
    }

    public function testAKeyThatIsNotValidUtf8NeverEntersTheRegister(): void
    {
        $registry = $this->registry();

        static::assertSame(['ok' => true], $registry->select(Family::Query, ["a\xFFb" => 5.0, 'ok' => 1.0], 10));
        $registry->commit();

        static::assertCount(1, glob($this->dir . '/*/hot-keys.json') ?: []);
        static::assertSame(['ok'], $this->registry()->keys(Family::Query));
    }

    public function testAnAbandonedTemporaryFileIsOverwritten(): void
    {
        $directory = new BufferDirectory($this->dir, 'app');
        file_put_contents($directory->path() . '/hot-keys.json.tmp', 'garbage');
        $registry = new HotKeys($directory, $this->clock);

        $registry->select(Family::Query, ['a' => 1.0], 200);
        $registry->commit();

        static::assertSame(['a'], $this->registry()->keys(Family::Query));
        static::assertSame(['hot-keys.json'], array_map('basename', glob($directory->path() . '/*') ?: []));
    }

    public function testAWriteThatFailsIsReported(): void
    {
        $directory = new BufferDirectory($this->dir, 'app');
        $path = (string) $directory->path();
        $registry = new HotKeys($directory, $this->clock);
        $registry->select(Family::Query, ['a' => 1.0], 200);
        chmod($path, 0o500);

        try {
            $this->expectException(\RuntimeException::class);
            $registry->commit();
        } finally {
            chmod($path, 0o700);
        }
    }

    private function registry(): HotKeys
    {
        return new HotKeys(new BufferDirectory($this->dir, 'app'), $this->clock);
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
