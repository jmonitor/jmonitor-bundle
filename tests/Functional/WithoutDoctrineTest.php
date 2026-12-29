<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRegistry;
use Jmonitor\JmonitorBundle\Tests\Fixtures\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Run alone by the CI with the Doctrine packages uninstalled: nothing here loads one of their classes.
 */
final class WithoutDoctrineTest extends WebTestCase
{
    private string $bufferDir;

    /** @var list<string> */
    private static array $varDirs = [];

    protected function setUp(): void
    {
        $this->bufferDir = sys_get_temp_dir() . '/jmonitor-without-doctrine-' . bin2hex(random_bytes(6));
        mkdir($this->bufferDir);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        (new Filesystem())->remove([$this->bufferDir, ...self::$varDirs]);
        self::$varDirs = [];
    }

    public function testTheApplicationAnswers(): void
    {
        $client = static::createClient($this->recording());

        $client->request('GET', '/hello/world');

        static::assertResponseIsSuccessful();
    }

    public function testTheOverviewAnswersWithItsFragments(): void
    {
        $client = static::createClient($this->recording());

        foreach (['/jmonitor/', '/jmonitor/_fragment?cards=1', '/jmonitor/_fragment'] as $path) {
            $client->request('GET', $path);

            static::assertResponseIsSuccessful($path);
        }
    }

    public function testEveryScreenAnswers(): void
    {
        $client = static::createClient($this->recording());
        $registry = static::getContainer()->get(ScreenRegistry::class);
        static::assertInstanceOf(ScreenRegistry::class, $registry);
        $paths = array_map(static fn(ScreenInterface $screen): string => '/jmonitor/' . $screen->id(), $registry->available());

        static::assertNotSame([], $paths);
        foreach ($paths as $path) {
            $client->request('GET', $path);

            static::assertResponseIsSuccessful($path);
        }
    }

    public function testEveryDetailOfTheStackAnswers(): void
    {
        $client = static::createClient($this->recording());
        $paths = $client->request('GET', '/jmonitor/_fragment')->filter('.jm-stack a[data-jm-modal]')->each(static fn(Crawler $link): string => (string) $link->attr('href'));

        static::assertNotSame([], $paths);
        foreach ($paths as $path) {
            $client->request('GET', $path);

            static::assertResponseIsSuccessful($path);
        }
    }

    public function testTheConsoleListsItsCommands(): void
    {
        $application = new Application(static::bootKernel($this->recording()));
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);

        static::assertSame(0, $console->run(['command' => 'list']), $console->getDisplay());
    }

    protected static function createKernel(array $options = []): KernelInterface
    {
        $kernel = new TestKernel('test', true, $options['jmonitor'] ?? [], withDoctrine: false);
        self::$varDirs[] = $kernel->getVarDir();

        return $kernel;
    }

    /**
     * @return array{jmonitor: array<string, mixed>}
     */
    private function recording(): array
    {
        return ['jmonitor' => ['recording' => ['enabled' => true, 'buffer_dir' => $this->bufferDir]]];
    }
}
