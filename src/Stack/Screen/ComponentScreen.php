<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ActionScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\DetailScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\RecentMemory;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\ServerCurves;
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
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Check\Verdict;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\ReadMode;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\DetailInterface;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class ComponentScreen implements BlockScreenInterface, ActionScreenInterface, DetailScreenInterface
{
    private const SHOWN_NAME_LENGTH = 64;

    private readonly StackScreenParts $parts;

    /**
     * @param ContainerInterface $services gives StackReaderInterface and StackChecks under their class names
     * @param ?string            $path     the address its links lead to, when it is not shown at its own
     */
    public function __construct(
        private readonly Component $component,
        private readonly DetailInterface $detail,
        ContainerInterface $services,
        private readonly CardBuilder $cards,
        ClockInterface $clock,
        private readonly ?string $path = null,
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

    public function readsPeriod(): bool
    {
        return $this->detail instanceof ServerDetail;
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
        $bare = Block::componentHead(new ComponentHead($this->component->value, $this->label(), 'unknown', node: $state->node));

        if ($state->error !== null) {
            return [$bare, Block::notice(StackScreenParts::engineFailure($state->error))];
        }

        $health = $this->parts->health($state, $request->reader === null ? null : new RecentMemory($request->reader, $request->now));
        $component = $state->component($this->component);
        $instance = $component === null ? null : self::shown($component, $asked);
        $blocks = [];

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
            return [$bare, ...$afterHead, Block::notice(new Notice('info', $this->label() . ' is not part of this stack', $state->notDetected[$this->component->value] ?? 'It is turned off, or was not found on this server.'))];
        }

        if ($instance === null) {
            return [...$blocks, $bare, ...$afterHead];
        }

        $reading = $state->cache !== CacheState::OutOfOrder;
        $now = $this->parts->now();
        $card = $this->cards->card($this->component, $instance, $health, null, $reading);
        $findings = $health->of($this->component, $instance->id);
        $sections = $this->detail($request, $state->node)->sections($instance, $findings, $now, $reading);
        $carded = array_filter($sections, static fn(FigureBox|Notice|Table|DetailRow $section): bool => $section instanceof DetailRow) !== [];
        $mentions = $this->cards->mentions($this->component, $instance);
        $tone = StackScreenParts::tone($this->component, $card, $findings)[0];
        $head = Block::componentHead(new ComponentHead(
            $card->id,
            $card->name,
            $tone,
            $carded ? null : $card->version,
            $mentions === [] && $card->readAt !== null ? [Sections::read($card->readAt, $now)] : $mentions,
            $card->reading,
            $card->readAt,
            self::showsItsVersion($sections) ? null : CardBuilder::address($instance),
            $state->node,
        ));
        $blocks = [...$blocks, $card->reading || StackScreenParts::followUp($state) ? $head->withReading() : $head, ...$afterHead];
        $checks = [];

        if ($findings !== []) {
            $checks[] = Block::componentChecks(array_map(static fn(Finding $finding): ComponentCheck => self::check($finding, $now), $findings));
        } elseif ($tone === 'ok' && $card->reason === null && !$card->reading && $state->cache !== CacheState::OutOfOrder) {
            // Nothing is raised: the card says so, unless a value the checks wait for is still being read.
            $checks[] = StackScreenParts::followUp($state) ? Block::componentChecks([])->withReading() : Block::componentChecks([]);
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
     * The checks, the notices, then the rows of cards and the tables in the order they come, a table standing under
     * the card it details; one box says what is still being read, after the last row of cards. While the head says
     * so itself, neither card, box nor table is rendered.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     * @param list<Block>                            $checks   the checks of the instance and why it could not be read
     *
     * @return list<Block>
     */
    private static function sections(array $sections, ComponentCard $card, array $checks): array
    {
        $notices = $body = [];
        $awaited = false;
        $afterRows = 0;

        foreach ($sections as $section) {
            if ($section instanceof Notice) {
                $notices[] = Block::notice($section);
            } elseif ($section instanceof Table) {
                $body[] = Block::table($section);
            } elseif ($section instanceof DetailRow) {
                $body[] = Block::detailRow($section);
                $afterRows = count($body);
            } else {
                $awaited = true;
            }
        }

        if ($card->reading) {
            return [...$checks, ...$notices];
        }

        if ($awaited) {
            array_splice($body, $afterRows, 0, [Block::figureBoxes([FigureBox::beingRead(Sections::MORE)])]);
        }

        return [...$checks, ...$notices, ...$body];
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
            $this->path ?? StackScreenParts::path($this->component),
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

    private function detail(ScreenRequest $request, ?string $node): DetailInterface
    {
        if (!$this->detail instanceof ServerDetail || $request->reader === null) {
            return $this->detail;
        }

        try {
            return $this->detail->withCurves(ServerCurves::read($request->reader, $request->period, $request->now, $node));
        } catch (\Throwable) {
            return $this->detail;
        }
    }
}
