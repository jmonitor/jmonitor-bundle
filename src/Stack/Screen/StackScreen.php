<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ActionScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\NavBadge;
use Jmonitor\JmonitorBundle\Dashboard\NavBadgeScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ParentScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\Space;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Check\Verdict;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\ReadMode;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\DetailInterface;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class StackScreen implements BlockScreenInterface, ActionScreenInterface, ParentScreenInterface, NavBadgeScreenInterface
{
    private const NO_WEB_SERVER = 'FrankenPHP, Apache and Nginx were not found serving this page';

    private readonly StackScreenParts $parts;

    /**
     * @param ContainerInterface $services gives StackReaderInterface, StackChecks and StackSummary under their class names
     * @param ContainerInterface $details  gives the DetailInterface of each component under its value
     */
    public function __construct(
        private readonly ContainerInterface $services,
        private readonly CardBuilder $cards,
        private readonly ClockInterface $clock,
        private readonly ContainerInterface $details,
    ) {
        $this->parts = new StackScreenParts($services, $clock);
    }

    public function id(): string
    {
        return StackScreenParts::path();
    }

    public function label(): string
    {
        return 'Stack';
    }

    public function heading(): string
    {
        return 'What runs the application, read live';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function space(): Space
    {
        return Space::Stack;
    }

    public function actions(): array
    {
        return ['refresh' => StackScreenParts::READ_AGAIN];
    }

    public function run(string $action): void
    {
        if ($action === 'refresh') {
            $this->parts->reader()->refresh();
        }
    }

    public function child(string $id): ?ScreenInterface
    {
        $component = Component::tryFrom($id);

        if ($component === null || !$this->details->has($component->value)) {
            return null;
        }

        $detail = $this->details->get($component->value);

        return new ComponentScreen(
            $component,
            $detail instanceof DetailInterface ? $detail : throw new \LogicException('No detail of ' . $component->label() . '.'),
            $this->services,
            $this->cards,
            $this->clock,
        );
    }

    public function blocks(ScreenRequest $request): array
    {
        $state = $this->parts->reader()->overview($request->fragment ? ReadMode::Fragment : ReadMode::Page);

        if ($state->error !== null) {
            return [
                Block::subnav(new SubNav(Space::Stack->label(), [StackScreenParts::overview(true)], $state->node)),
                Block::notice(StackScreenParts::engineFailure($state->error)),
            ];
        }

        $health = $this->parts->health($state);
        $summary = $this->parts->summary();

        if (!$state->isReading() || $summary->last() === null) {
            $summary->remember($state, $health);
        }

        $blocks = [Block::subnav(self::subnav($state, $health))];

        if ($state->cache === CacheState::OutOfOrder) {
            $blocks[] = Block::notice(StackScreenParts::cacheOutOfOrder());
        }

        if ($state->components === []) {
            $blocks[] = Block::notice(new Notice('info', 'No component is read', 'Every component of the stack is turned off or was not found.'));
            $absent = self::notDetected($state);

            return $absent === [] ? $blocks : [...$blocks, Block::componentTiles(new ComponentTiles([], absent: $absent))];
        }

        $tiles = Block::componentTiles($this->tiles($state, $health));
        $blocks[] = StackScreenParts::followUp($state) ? $tiles->withReading() : $tiles;

        return $blocks;
    }

    public function navBadge(): ?NavBadge
    {
        $last = $this->parts->summary()->last();

        if ($last === null) {
            return null;
        }

        return NavBadge::of($last['critical'], $last['warning'], 'at the last read of the stack, ' . Format::ago($last['at'], $this->parts->now()));
    }

    private static function subnav(StackState $state, StackHealth $health): SubNav
    {
        $items = [StackScreenParts::overview(true)];

        foreach ($state->components as $component) {
            $items[] = StackScreenParts::tab($component->component, false, $health->componentVerdict($component->component));
        }

        return new SubNav(Space::Stack->label(), $items, $state->node);
    }

    private function tiles(StackState $state, StackHealth $health): ComponentTiles
    {
        $tiles = [];

        foreach ($state->components as $component) {
            foreach ($component->instances as $instance) {
                if ($instance->snapshot !== null) {
                    $tiles[] = self::tile(
                        $this->cards->card($component->component, $instance, $health, StackScreenParts::path($component->component), $state->cache !== CacheState::OutOfOrder),
                        $component->component,
                        $health->of($component->component, $instance->id),
                    );
                }
            }
        }

        return new ComponentTiles($tiles, StackScreenParts::more($state), self::notDetected($state));
    }

    /**
     * @param list<Finding> $findings those of the instance of the card
     */
    private static function tile(ComponentCard $card, Component $component, array $findings): ComponentTile
    {
        $failure = $component->value . '.failed';
        $lines = [];
        $failed = null;

        foreach ($findings as $finding) {
            if ($finding->id === $failure) {
                $failed = $finding;
            }

            if ($finding->severity !== Severity::Info) {
                $mark = Marks::severity($finding->severity);
                $lines[] = new ComponentLine($finding->id, $mark->label, $mark->tone, $finding->headline, $finding->cause);
            }
        }

        if ($card->reason !== null && ($failed === null || $failed->severity === Severity::Info)) {
            $lines[] = new ComponentLine(
                $failure,
                Verdict::Unknown->label(),
                'unknown',
                $failed === null ? $component->label() . ' could not be read' : $failed->headline,
                $failed === null ? $card->reason : $failed->cause,
            );
        }

        return new ComponentTile(
            $card->id,
            $card->name,
            $card->mark->tone,
            $card->reason !== null || $card->reading ? [] : $card->vitals,
            $lines,
            $card->version,
            $card->path,
            $card->query,
            $card->note,
            $card->reading,
            $card->readAt,
        );
    }

    /**
     * @return list<AbsentComponent>
     */
    private static function notDetected(StackState $state): array
    {
        $served = array_filter($state->components, static fn(ComponentState $component): bool => $component->component->isWebServer()) !== [];
        $turnedOff = array_filter(Component::cases(), static fn(Component $component): bool => $component->isWebServer() && !isset($state->notDetected[$component->value]));
        $noneFound = !$served && $turnedOff === [];
        $absent = [];

        foreach ($state->notDetected as $value => $reason) {
            $component = Component::tryFrom($value);

            if ($component?->isWebServer() !== true) {
                $absent[] = new AbsentComponent($component?->label() ?? $value, $reason);
            } elseif ($noneFound) {
                $absent['web server'] = new AbsentComponent('Web server', self::NO_WEB_SERVER);
            } elseif (!$served) {
                $absent[] = new AbsentComponent($component->label(), $reason);
            }
        }

        return array_values($absent);
    }
}
