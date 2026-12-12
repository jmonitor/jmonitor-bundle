<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Detection\Server;
use Jmonitor\JmonitorBundle\Stack\Read\StackReaderInterface;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\CardBuilder;
use Jmonitor\JmonitorBundle\Stack\Screen\ComponentScreen;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\NginxDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\PhpDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\SymfonyDetail;
use Jmonitor\JmonitorBundle\Stack\Screen\StackScreen;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\FakeStackReader;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class StackScreenTest extends TestCase
{
    private MockClock $clock;

    /** @var list<string> the services asked to the locator of the screen */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->clock = new MockClock('@' . Snapshots::NOW);
    }

    public function testTheScreenIsTheStack(): void
    {
        $screen = $this->screen(new FakeStackReader(self::healthy()));

        self::assertSame('stack', $screen->id());
        self::assertSame('Stack', $screen->label());
        self::assertSame('What runs the application, read live', $screen->heading());
        self::assertTrue($screen->isAvailable());
        self::assertSame([], $this->asked);
    }

    public function testAWebServerHasItsDetailOnceWired(): void
    {
        $screen = $this->screen(new FakeStackReader(self::healthy()), [
            'nginx' => fn(): NginxDetail => new NginxDetail(new StackChecks([], false, $this->clock)),
        ]);

        $child = $screen->child('nginx');

        self::assertInstanceOf(ComponentScreen::class, $child);
        self::assertSame('Nginx', $child->label());
        self::assertNull($screen->child('apache'));
    }

    public function testEachComponentHasItsDetailAsASubScreen(): void
    {
        $reader = new FakeStackReader(self::healthy());
        $screen = $this->screen($reader);

        foreach (['system' => 'Server', 'php' => 'PHP', 'symfony' => 'Symfony'] as $id => $label) {
            $child = $screen->child($id);

            self::assertInstanceOf(ComponentScreen::class, $child);
            self::assertSame($id, $child->id());
            self::assertSame($label, $child->label());
        }

        foreach (['mysql', 'overview', 'stack', 'php-fpm'] as $id) {
            self::assertNull($screen->child($id), $id);
        }

        self::assertSame([], $reader->calls);
        self::assertSame([], $this->asked);
    }

    /**
     * Server, PHP and Symfony read; only an Info check on PHP-FPM.
     */
    private static function healthy(): StackState
    {
        return self::withNode(Snapshots::stack(
            Snapshots::of(Component::System, ['system' => Snapshots::system()]),
            Snapshots::of(Component::Php, ['php' => Snapshots::php()]),
            Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]),
        ));
    }

    private static function withNode(StackState $state): StackState
    {
        return new StackState('web-1', $state->readAt, $state->cache, $state->components, $state->notDetected, $state->error);
    }

    /**
     * @param array<string, \Closure(): object> $details added to those of Server, PHP and Symfony
     * @param list<string>                      $ignored
     */
    private function screen(StackReaderInterface $reader, array $details = [], array $ignored = []): StackScreen
    {
        $services = [
            StackReaderInterface::class => static fn(): StackReaderInterface => $reader,
            StackChecks::class => fn(): StackChecks => new StackChecks($ignored, false, $this->clock),
        ];

        return new StackScreen(new ServiceLocator(array_map(fn(\Closure $factory): \Closure => function () use ($factory): object {
            $service = $factory();
            $this->asked[] = $service instanceof StackReaderInterface ? StackReaderInterface::class : $service::class;

            return $service;
        }, $services)), new CardBuilder($this->clock), $this->clock, new ServiceLocator([
            'system' => fn(): ServerDetail => new ServerDetail(new StackChecks($ignored, false, $this->clock)),
            'php' => fn(): PhpDetail => new PhpDetail(new StackChecks($ignored, false, $this->clock)),
            'symfony' => fn(): SymfonyDetail => new SymfonyDetail(new StackChecks($ignored, false, $this->clock)),
            ...$details,
        ]));
    }
}
