<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ActionScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\Space;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Check\Verdict;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\ReadMode;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\DetailInterface;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class ComponentScreen implements BlockScreenInterface, ActionScreenInterface
{
    private const SHOWN_NAME_LENGTH = 64;

    private readonly StackScreenParts $parts;

    /**
     * @param ContainerInterface $services gives StackReaderInterface, StackChecks and StackSummary under their class names
     */
    public function __construct(
        private readonly Component $component,
        private readonly DetailInterface $detail,
        ContainerInterface $services,
        private readonly CardBuilder $cards,
        ClockInterface $clock,
    ) {
        $this->parts = new StackScreenParts($services, $clock);
    }

    public function id(): string
    {
        return $this->component->value;
    }

    public function label(): string
    {
        return $this->component->label();
    }

    public function heading(): string
    {
        return match ($this->component) {
            Component::System => 'The server answering this page, read live',
            Component::Php => 'The PHP runtime of this web server, read live',
            Component::Symfony => 'The Symfony application, read live',
            Component::FrankenPhp => 'The FrankenPHP server answering this page, read live',
            Component::Apache => 'The Apache server answering this page, read live',
            Component::Nginx => 'The Nginx server answering this page, read live',
            Component::Mysql => 'A MySQL or MariaDB server of the application, read live',
            Component::Postgresql => 'A PostgreSQL database of the application, read live',
            Component::Redis => 'A Redis or Valkey server of the application, read live',
        };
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
            $this->parts->reader()->refresh($this->component);
        }
    }

    public function blocks(ScreenRequest $request): array
    {
        $asked = $this->component->isNodeLocal() ? null : $request->instance;
        $state = $this->parts->reader()->component($this->component, $asked, $request->fragment ? ReadMode::Fragment : ReadMode::Page);

        if ($state->error !== null) {
            return [
                Block::subnav($this->subnav(Verdict::Unknown, $state)),
                Block::notice(StackScreenParts::engineFailure($state->error)),
            ];
        }

        $health = $this->parts->health($state);
        $this->parts->summary()->update($this->component, $state, $health);
        $verdict = $health->componentVerdict($this->component);
        $remembered = $this->remembered()[$this->component->value] ?? null;
        $blocks = [Block::subnav($this->subnav($remembered === null ? $verdict : Verdict::worst($verdict, $remembered), $state))];
        $component = $state->component($this->component);
        $instance = $component === null ? null : self::shown($component, $asked);

        if ($component !== null && $instance === null) {
            $blocks[] = Block::notice(new Notice('warn', sprintf('No connection named "%s" is read', self::cut((string) $asked)), 'It may have been renamed or left out of the configuration.'));
        }

        $afterHead = [];

        if ($component !== null && count($component->instances) > 1) {
            $afterHead[] = Block::instances($this->instances($component, $instance, $health));
        }

        if ($state->cache === CacheState::OutOfOrder) {
            $afterHead[] = Block::notice(StackScreenParts::cacheOutOfOrder());
        }

        if ($component === null) {
            return [...$blocks, ...$afterHead, Block::notice(new Notice('info', $this->label() . ' is not part of this stack', $state->notDetected[$this->component->value] ?? 'It is turned off, or was not found on this server.'))];
        }

        if ($instance === null) {
            return [...$blocks, ...$afterHead];
        }

        $reading = $state->cache !== CacheState::OutOfOrder;
        $now = $this->parts->now();
        $card = $this->cards->card($this->component, $instance, $health, null, $reading);
        $findings = $health->of($this->component, $instance->id);
        $sections = $this->detail->sections($instance, $findings, $now, $reading);
        $carded = array_filter($sections, static fn(FigureBox|Notice|Table|DetailRow $section): bool => $section instanceof DetailRow) !== [];
        $head = Block::componentHead(new ComponentHead(
            $card->id,
            $card->name,
            $card->mark->tone,
            $carded ? null : $card->version,
            $this->cards->mentions($this->component, $instance),
            $card->reading,
            $card->readAt,
            self::showsItsVersion($sections) ? null : CardBuilder::address($instance),
        ));
        $blocks = [...$blocks, $card->reading || StackScreenParts::followUp($state) ? $head->withReading() : $head, ...$afterHead];
        $checks = [];

        if ($findings !== []) {
            $checks[] = Block::componentChecks(array_map(static fn(Finding $finding): ComponentCheck => self::check($finding, $now), $findings));
        }

        if ($card->reason !== null && array_filter($findings, static fn(Finding $finding): bool => $finding->cause === $card->reason) === []) {
            $checks[] = Block::notice(new Notice('warn', $this->label() . ' could not be read', $card->reason));
        }

        return [...$blocks, ...self::sections($sections, $card, $checks)];
    }

    private static function check(Finding $finding, int $now): ComponentCheck
    {
        $mark = Marks::severity($finding->severity);

        return new ComponentCheck(
            $finding->id,
            $mark->label,
            $mark->tone,
            $finding->headline,
            $finding->explanation,
            $finding->cause,
            $finding->age === null ? null : Sections::read($now - $finding->age, $now),
        );
    }

    /**
     * The checks, the notices, the rows of cards, then every box in one row, then the tables. A single box says what
     * is still being read, the last one; while the head says so itself, neither card, box nor table is rendered.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     * @param list<Block>                            $checks   the checks of the instance and why it could not be read
     *
     * @return list<Block>
     */
    private static function sections(array $sections, ComponentCard $card, array $checks): array
    {
        $notices = $rows = $boxes = $tables = [];
        $awaited = false;

        foreach ($sections as $section) {
            if ($section instanceof Notice) {
                $notices[] = Block::notice($section);
            } elseif ($section instanceof Table) {
                $tables[] = Block::table($section);
            } elseif ($section instanceof DetailRow) {
                $rows[] = Block::detailRow($section);
            } elseif ($section->reading) {
                $awaited = true;
            } elseif (!$section->isEmpty()) {
                $boxes[] = $section;
            }
        }

        if ($card->reading) {
            return [...$checks, ...$notices];
        }

        if ($awaited) {
            $boxes[] = FigureBox::beingRead(Sections::MORE);
        }

        return [
            ...$checks,
            ...$notices,
            ...$rows,
            ...($boxes === [] ? [] : [Block::figureBoxes($boxes)]),
            ...$tables,
        ];
    }

    /**
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     */
    private static function showsItsVersion(array $sections): bool
    {
        foreach ($sections as $section) {
            foreach ($section instanceof DetailRow ? $section->items : [] as $item) {
                foreach ($item instanceof DetailColumn ? $item->cards : [$item] as $card) {
                    if ($card->key === DetailCard::VERSION) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function shown(ComponentState $component, ?string $id): ?InstanceState
    {
        if ($id === null) {
            return $component->instances[0] ?? null;
        }

        foreach ($component->instances as $instance) {
            if ($instance->id === $id) {
                return $instance;
            }
        }

        return null;
    }

    private static function cut(string $name): string
    {
        return mb_strlen($name) > self::SHOWN_NAME_LENGTH ? mb_substr($name, 0, self::SHOWN_NAME_LENGTH) . '…' : $name;
    }

    /**
     * One row of every instance; for a component grouped by server, one row of the servers, each by its first
     * instance, and one row of the instances of the server shown. A row of a single item is left out.
     */
    private function instances(ComponentState $component, ?InstanceState $shown, StackHealth $health): InstanceNav
    {
        $item = fn(InstanceState $instance, ?string $detail, bool $current): InstanceNavItem => new InstanceNavItem(
            $instance->id ?? $this->component->label(),
            StackScreenParts::path($this->component),
            $instance->id === null ? [] : [ScreenRequest::INSTANCE => $instance->id],
            $current,
            $detail,
            $this->mark($instance, $health),
        );

        if (!$this->component->groupsByServer()) {
            return new InstanceNav([new InstanceNavRow('Connections', array_map(
                static fn(InstanceState $instance): InstanceNavItem => $item($instance, $instance->detail, $instance === $shown),
                $component->instances,
            ))]);
        }

        $servers = [];

        foreach ($component->instances as $instance) {
            $servers[$instance->server === null ? "\0" . $instance->id : $instance->server->key][] = $instance;
        }

        $rows = [];

        if (count($servers) > 1) {
            $rows[] = new InstanceNavRow('Servers', array_map(
                static fn(array $server): InstanceNavItem => $item($server[0], $server[0]->server?->address, in_array($shown, $server, true)),
                array_values($servers),
            ));
        }

        $around = $shown ?? $component->instances[0];
        $databases = $servers[$around->server === null ? "\0" . $around->id : $around->server->key];

        if (count($databases) > 1) {
            $rows[] = new InstanceNavRow('Databases', array_map(
                static fn(InstanceState $instance): InstanceNavItem => $item($instance, $instance->detail, $instance === $shown),
                $databases,
            ));
        }

        return new InstanceNav($rows);
    }

    private function mark(InstanceState $instance, StackHealth $health): ?Mark
    {
        if (($instance->error ?? $instance->snapshot?->error) !== null) {
            return new Mark('warn', 'Unavailable');
        }

        $verdict = $instance->snapshot === null ? Verdict::Healthy : $health->verdict($this->component, $instance->id);

        return $verdict === Verdict::Healthy ? null : Marks::verdict($verdict);
    }

    private function subnav(Verdict $verdict, StackState $state): SubNav
    {
        $last = $this->remembered();
        $items = [StackScreenParts::overview(false)];

        foreach (Component::cases() as $component) {
            if ($component === $this->component) {
                $items[] = StackScreenParts::tab($component, true, $verdict);
            } elseif (in_array($component, $state->available, true)) {
                $items[] = StackScreenParts::tab($component, false, $last[$component->value] ?? Verdict::Healthy);
            }
        }

        return new SubNav(Space::Stack->label(), $items, $state->node);
    }

    /**
     * @return array<string, Verdict> the verdict of each component at the last read of the stack, by its value
     */
    private function remembered(): array
    {
        $last = [];

        foreach ($this->parts->summary()->last()['components'] ?? [] as $component => $verdict) {
            if (Component::tryFrom($component) !== null) {
                $last[$component] = Verdict::from($verdict);
            }
        }

        return $last;
    }
}
