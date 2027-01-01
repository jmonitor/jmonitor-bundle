<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Heading;
use Jmonitor\JmonitorBundle\Dashboard\View\Lanes;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class ScreenBuilder
{
    public function __construct(
        private readonly ?ReaderInterface $reader,
        private readonly bool $recordingEnabled,
        private readonly ClockInterface $clock,
        private readonly ?BufferDirectory $bufferDirectory = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ApplicationChecks $checks = new ApplicationChecks([]),
        private readonly int $retention = Period::SevenDays->value,
    ) {}

    /** @return list<Period> */
    public function periods(): array
    {
        return Period::kept($this->retention);
    }

    public function display(): Display
    {
        return new Display($this->clock->now()->getTimestamp(), $this->reader === null ? null : new DisplayReader($this->reader));
    }

    /**
     * @param ?Display $display  the one of the other screens built for the same response
     * @param bool     $deferred the Overview shows the frames of its digests, read by a later request
     * @param array<string, array{string, 'asc'|'desc'}> $cardSorts the sort chosen for each card of the Overview, by the id of its screen
     * @param list<string> $hidden the series asked hidden in the plots of the screen
     * @param list<string> $whole  the tables of the screen asked whole
     */
    public function create(ScreenInterface $screen, ?string $period, ?string $sort, ?string $direction, bool $storageFailed = false, bool $fragment = false, ?string $instance = null, ?Display $display = null, bool $deferred = false, array $cardSorts = [], array $hidden = [], array $whole = []): Page
    {
        $display ??= $this->display();
        $asked = $period;
        $now = $display->now;
        $reader = $display->reader;
        $storageFailed = $storageFailed || $reader?->failed() === true;

        if ($screen instanceof ComposedScreen) {
            return $this->composedPage($screen, $reader, $this->period($period), $sort, $direction, $storageFailed, new ScreenRequest($now, $fragment, $instance));
        }

        if ($screen instanceof OverviewScreen) {
            return $this->overviewPage($screen, $reader, $this->period($period), $storageFailed, $now, $fragment, $deferred, $cardSorts);
        }

        $blocks = [];
        $sorts = [];
        $sorted = false;
        $raised = null;
        $kept = [];

        if ($screen instanceof StorageScreenInterface) {
            $period = $this->period($period);
            $sorts = $screen->sorts();

            $sorted = $sort !== null && isset($sorts[$sort]);

            if (!$sorted) {
                $sort = (string) array_key_first($sorts);
                $direction = $sorts[$sort];
            } elseif (!\in_array($direction, ['asc', 'desc'], true)) {
                $direction = $sorts[$sort];
            }

            [$blocks, $view] = $this->storageBlocks($screen, $reader, $period, $now, $sort, $direction, $storageFailed, $hidden, $whole);
            $raised = $view?->raised;
            $kept = $view === null ? [] : $view->query;

            if (!$sorted && $view?->sort !== null) {
                $sort = $view->sort;
                $direction = 'desc';
            }
        } else {
            $period = null;
            $sort = '';
            $direction = '';
        }

        if ($screen instanceof BlockScreenInterface) {
            $blocks = [...$this->screenBlocks($screen, new ScreenRequest($now, $fragment, $instance, $this->period($asked), $storageFailed ? null : $reader)), ...$blocks];
        }

        $query = $instance === null ? [] : [ScreenRequest::INSTANCE => $instance];

        if (($screen instanceof DetailScreenInterface || $screen instanceof TabScreenInterface) && $period === null && $asked !== null && $this->period($asked)->label() === $asked) {
            $query = ['period' => $asked] + $query;
        }

        return new Page($screen, $blocks, $period, $sort, $direction, $sorts, $query + $kept, raised: $raised, sorted: $sorted);
    }

    private function period(?string $label): Period
    {
        $period = Period::fromLabel($label ?? '');

        return $period !== null && \in_array($period, $this->periods(), true) ? $period : Period::OneHour;
    }

    /**
     * @param list<string> $hidden
     * @param list<string> $whole
     *
     * @return array{list<Block>, ?ScreenView} the view is null when it could not be read
     */
    private function storageBlocks(StorageScreenInterface $screen, ?DisplayReader $reader, Period $period, int $now, string $sort, string $direction, bool $storageFailed, array $hidden, array $whole): array
    {
        if ($reader === null) {
            return [[Block::unavailable(Block::TABLE, BlockState::NoConnection)], null];
        }

        if ($storageFailed) {
            return [[Block::unavailable(Block::TABLE, BlockState::StorageError)], null];
        }

        try {
            $view = match (true) {
                $screen instanceof ExpandingScreenInterface => $screen->build($reader, $period, $now, $sort, $direction, $hidden, $whole),
                $screen instanceof HidingScreenInterface => $screen->build($reader, $period, $now, $sort, $direction, $hidden),
                default => $screen->build($reader, $period, $now, $sort, $direction),
            };
        } catch (\Throwable $e) {
            $this->logger?->error('JMonitor could not read its data: ' . $e->getMessage(), ['exception' => $e]);

            return [[Block::unavailable(Block::TABLE, BlockState::StorageError)], null];
        }

        if (!$view->isEmpty()) {
            return [self::figures($view), $view];
        }

        $cause = $this->emptyCause();

        if ($cause !== null) {
            return [[Block::unavailable(Block::TABLE, $cause)], $view];
        }

        if ($view->idle) {
            return [self::figures($view), $view];
        }

        if ($view->tiles !== []) {
            return [[Block::tiles($view->tiles)], $view];
        }

        if ($view->emptyState === null) {
            return [[], $view];
        }

        return [[Block::unavailable(Block::TABLE, BlockState::Empty, $view->emptyState['title'], $view->emptyState['text'])], $view];
    }

    /** @param array<string, array{string, 'asc'|'desc'}> $cardSorts */
    private function overviewPage(OverviewScreen $screen, ?DisplayReader $reader, Period $period, bool $storageFailed, int $now, bool $fragment, bool $deferred, array $cardSorts): Page
    {
        $read = null;
        $cause = null;
        $awaited = [];

        if ($reader === null) {
            $cause = BlockState::NoConnection;
        } elseif ($storageFailed) {
            $cause = BlockState::StorageError;
        } else {
            try {
                if ($deferred) {
                    $awaited = $screen->awaited();
                } else {
                    $read = $screen->read($reader, $period, $now, $cardSorts);
                }
            } catch (\Throwable $e) {
                $this->logger?->error('JMonitor could not read its data: ' . $e->getMessage(), ['exception' => $e]);
                $cause = BlockState::StorageError;
            }

            if ($read !== null && $read->isEmpty()) {
                $cause = $this->emptyCause();
            }
        }

        try {
            $stack = $screen->stack($fragment, $cause === BlockState::StorageError ? null : $reader, $period, $now, $deferred);
        } catch (\Throwable $e) {
            $this->logger?->error('JMonitor could not read the stack: ' . $e->getMessage(), ['exception' => $e]);
            $stack = null;
        }

        $drawer = null;
        $version = null;

        try {
            $view = $screen->view($cause === null ? $read : null, $stack, $fragment, $reader !== null);
            $drawer = $view->drawer;
            $version = $view->version;
            $blocks = self::figures($view);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not display the "%s" screen: %s', $screen->id(), $e->getMessage()), ['exception' => $e]);
            $blocks = [Block::unavailable(Block::TABLE, BlockState::Error)];
            $awaited = [];
        }

        $at = ($blocks[0] ?? null)?->type === Block::STACK ? 1 : 0;

        if ($cause !== null) {
            array_splice($blocks, $at, 0, [Block::unavailable(Block::TABLE, $cause)]);
        } elseif ($awaited !== []) {
            array_splice($blocks, $at, 0, [Block::awaitedDigests($awaited)]);
        }

        $absent = $screen->absent();

        if ($absent !== [] && \in_array(($blocks[array_key_last($blocks) ?? 0] ?? null)?->type, [Block::DIGESTS, Block::AWAITED_DIGESTS], true)) {
            $blocks[] = Block::absentDigests($absent);
        }

        return new Page($screen, $blocks, $period, '', '', [], raised: $read?->raised, drawer: $drawer, version: $version);
    }

    private function composedPage(ComposedScreen $screen, ?DisplayReader $reader, Period $period, ?string $sort, ?string $direction, bool $storageFailed, ScreenRequest $request): Page
    {
        $sections = $screen->sections();
        $chosen = self::chosenSort($sections, $sort, $direction);
        $parts = [];

        foreach ($sections as $section) {
            [$sectionSort, $sectionDirection] = $chosen !== null && $chosen[0] === $section->id() ? [$chosen[1], $chosen[2]] : self::defaultSort($section);
            $own = $section instanceof BlockSourceInterface ? $this->ownBlocks($section, $request) : [];
            $parts[] = [$section, $own, $sectionSort, $sectionDirection];
        }

        $views = [];
        $raised = null;
        $cause = null;

        if ($reader === null) {
            $cause = BlockState::NoConnection;
        } elseif ($storageFailed) {
            $cause = BlockState::StorageError;
        } else {
            try {
                $raised = $this->checks->raised($reader, $period, $request->now);

                foreach ($parts as [$section, , $sectionSort, $sectionDirection]) {
                    $views[] = $section->build($reader, $period, $request->now, $sectionSort, $sectionDirection, $raised);
                }
            } catch (\Throwable $e) {
                $this->logger?->error('JMonitor could not read its data: ' . $e->getMessage(), ['exception' => $e]);
                $cause = BlockState::StorageError;
                $views = [];
                $raised = null;
            }

            if ($cause === null && array_filter($views, static fn(ScreenView $view): bool => $view->isEmpty()) !== []) {
                $cause = $this->emptyCause();
            }
        }

        $blocks = [];
        $cards = [];
        $shown = false;
        $counted = false;

        foreach ($parts as $i => [$section, $own, $sectionSort, $sectionDirection]) {
            $view = $views[$i] ?? null;
            $tallies = array_values(array_filter($own, static fn(Block $block): bool => $block->content instanceof Tally));
            $tiles = [];
            $tables = [];

            if ($view !== null && !$view->isEmpty()) {
                $tiles = $view->tiles;
                $tables = $view->tables;

                foreach ($view->detail as $part) {
                    if ($part instanceof DetailCard) {
                        $cards[] = $part;
                    }
                }
            } elseif ($view !== null && $cause === null) {
                $tiles = $view->tiles;
                $counted = $counted || $tiles !== [];
            }

            $content = [...array_values(array_filter($own, static fn(Block $block): bool => !\in_array($block, $tallies, true))), ...self::sectionFigures($tiles, $tables)];
            $shown = $shown || $tables !== [] || \count($own) > 0;

            if ($content === [] && $tallies === []) {
                continue;
            }

            $blocks[] = Block::section(new Section($section->id(), $section->title(), $content, $sectionSort, $sectionDirection, $section->sorts(), $tallies));
        }

        if ($cards !== []) {
            $blocks = [Block::detailRow(new DetailRow($cards)), ...$blocks];
        }

        if ($counted && !$shown) {
            $blocks = [Block::unavailable(Block::TABLE, BlockState::Empty, 'Nothing recorded yet', $screen->heading() . ' shows up here within a few seconds.'), ...$blocks];
        }

        if ($cause !== null) {
            $blocks = [Block::unavailable(Block::TABLE, $cause), ...$blocks];
        }

        return new Page(
            $screen,
            $blocks,
            $period,
            $chosen === null ? '' : $chosen[0] . '.' . $chosen[1],
            $chosen[2] ?? '',
            [],
            $request->instance === null ? [] : [ScreenRequest::INSTANCE => $request->instance],
            raised: $raised,
        );
    }

    /**
     * @param list<SectionInterface> $sections
     *
     * @return array{string, string, 'asc'|'desc'}|null the section, its sort and the direction, when they name an available section and one of its sorts
     */
    private static function chosenSort(array $sections, ?string $sort, ?string $direction): ?array
    {
        $parts = explode('.', $sort ?? '', 2);

        if (\count($parts) !== 2) {
            return null;
        }

        foreach ($sections as $section) {
            if ($section->id() === $parts[0]) {
                $sorts = $section->sorts();

                if (!isset($sorts[$parts[1]])) {
                    return null;
                }

                return [$parts[0], $parts[1], $direction === 'asc' || $direction === 'desc' ? $direction : $sorts[$parts[1]]];
            }
        }

        return null;
    }

    /** @return array{string, 'asc'|'desc'} */
    private static function defaultSort(SectionInterface $section): array
    {
        $sorts = $section->sorts();
        $sort = (string) array_key_first($sorts);

        return [$sort, $sorts[$sort]];
    }

    /** @return list<Block> */
    private function ownBlocks(SectionInterface&BlockSourceInterface $section, ScreenRequest $request): array
    {
        try {
            return $section->blocks($request);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not display the "%s" section: %s', $section->id(), $e->getMessage()), ['exception' => $e]);

            return [Block::unavailable(Block::TABLE, BlockState::Error)];
        }
    }

    /**
     * @param list<Tile>  $tiles
     * @param list<Table> $tables
     *
     * @return list<Block>
     */
    private static function sectionFigures(array $tiles, array $tables): array
    {
        return [...($tiles === [] ? [] : [Block::checks($tiles)]), ...array_map(Block::table(...), $tables)];
    }

    /** @return list<Block> */
    private static function figures(ScreenView $view): array
    {
        $blocks = [];

        if ($view->stack !== null) {
            $blocks[] = Block::stack($view->stack);
        }

        if ($view->digests !== []) {
            $blocks[] = Block::digests($view->digests);
        }

        if ($view->detail !== []) {
            $blocks[] = $view->hasCards() || !$view->totalled ? Block::checks($view->tiles) : Block::tiles($view->tiles);

            foreach ($view->detail as $part) {
                $blocks[] = match (true) {
                    $part instanceof Heading => Block::heading($part),
                    $part instanceof Table => Block::table($part),
                    $part instanceof Lanes => Block::lanes($part),
                    $part instanceof Sheets => Block::sheets($part),
                    $part instanceof DetailCard => Block::detailRow(new DetailRow([$part])),
                    default => Block::detailRow($part),
                };
            }
        } elseif ($view->tiles !== []) {
            $blocks[] = Block::tiles($view->tiles);
        }

        array_push($blocks, ...array_map(Block::table(...), $view->tables));

        return $blocks;
    }

    private function emptyCause(): ?BlockState
    {
        if (!$this->recordingEnabled) {
            return BlockState::RecordingDisabled;
        }

        if ($this->bufferDirectory !== null && $this->bufferDirectory->path() === null) {
            return BlockState::BufferUnavailable;
        }

        return null;
    }

    /** @return list<Block> */
    private function screenBlocks(BlockScreenInterface $screen, ScreenRequest $request): array
    {
        try {
            return $screen->blocks($request);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not display the "%s" screen: %s', $screen->id(), $e->getMessage()), ['exception' => $e]);

            return [Block::unavailable(Block::TABLE, BlockState::Error)];
        }
    }
}
