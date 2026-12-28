<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\Lanes;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;

/**
 * The blocks of a screen laid out as its detail: what it found and its figures aside, its tables and its cards in the main column.
 * A screen of sections has nothing aside: its checks stand in the first row of its main column, and a section tells no totals.
 *
 * @phpstan-type Check array{line: CheckLine, sort: ?string, anchor: ?string}
 * @phpstan-type Totals array{id: string, title: string, tiles: non-empty-list<Tile>}
 */
final class Modal
{
    /**
     * @param list<Check>  $checks  the raised checks, each with the sort and the anchor of the table that lists what raised it
     * @param list<Totals> $totals  the figures, but those a screen tells in its cards
     * @param list<Block>  $main    the tables, the sections reduced to theirs, and whatever stands in their place
     * @param bool         $wide    whether one of its tables, its lanes or its sheets need the whole width
     * @param ?ComponentHead        $head      of a component of the stack, told by the head of the modal
     * @param ?InstanceNav          $instances the instances of that component, under the head
     * @param list<ComponentCheck>  $findings  the checks of that component, each with its explanation
     * @param list<DetailCard>      $cards     the cards of that component that stand aside
     * @param bool                  $checked   whether that component told its checks, were it that none is raised
     * @param bool                  $checking  whether those checks still wait for a value being read
     * @param bool                  $led       whether its checks stand in the first row of its main column
     * @param ?Block                $beside    the row of cards those checks stand beside
     */
    private function __construct(
        public readonly array $checks,
        public readonly array $totals,
        public readonly array $main,
        public readonly bool $wide,
        public readonly ?ComponentHead $head = null,
        public readonly ?InstanceNav $instances = null,
        public readonly array $findings = [],
        public readonly array $cards = [],
        public readonly bool $checked = false,
        public readonly bool $checking = false,
        public readonly bool $led = false,
        public readonly ?Block $beside = null,
    ) {}

    public static function of(Page $page): self
    {
        $checks = [];
        $totals = [];
        $main = [];
        $composed = false;
        $wide = false;
        $first = null;
        $head = null;
        $instances = null;
        $findings = [];
        $cards = [];
        $checked = false;
        $checking = false;

        foreach ($page->blocks as $block) {
            if ($first === null && $block->content instanceof Table) {
                $first = $block->content->id;
            }
        }

        foreach ($page->blocks as $block) {
            $section = $block->content instanceof Section ? $block->content : null;

            if ($section === null) {
                if ($block->content instanceof ComponentHead) {
                    $head = $block->content;

                    continue;
                }

                if ($block->content instanceof InstanceNav) {
                    $instances = $block->content;

                    continue;
                }

                if ($block->type === Block::COMPONENT_CHECKS && $block->state === BlockState::Ready) {
                    /** @var list<ComponentCheck> $content */
                    $content = $block->content;
                    array_push($findings, ...$content);
                    $checked = true;
                    $checking = $checking || $block->reading;

                    continue;
                }

                if ($block->content instanceof DetailRow) {
                    [$row, $aside] = self::split($block->content);
                    array_push($cards, ...$aside);

                    if ($row !== null) {
                        $main[] = $aside === [] ? $block : ($block->reading ? Block::detailRow($row)->withReading() : Block::detailRow($row));
                    }

                    continue;
                }

                if (self::isTiles($block)) {
                    foreach ($block->content as $tile) {
                        if ($tile->check !== null) {
                            $table = $tile->table === null ? ($tile->sort === null ? null : $first) : ($page->showsTable($tile->table) ? $tile->table : null);
                            $checks[] = ['line' => $tile->check, 'sort' => $tile->sort, 'anchor' => $table === null ? null : 'jm-' . $table . '-wrap'];
                        }
                    }

                    if ($block->content !== [] && $block->type === Block::TILES) {
                        $totals[] = ['id' => 'totals', 'title' => 'Totals', 'tiles' => $block->content];
                    }

                    continue;
                }

                $wide = $wide || ($block->content instanceof Table && $block->content->wide) || $block->content instanceof Lanes || $block->content instanceof Sheets;
                $main[] = $block;

                continue;
            }

            $composed = true;
            $kept = [];
            $tabled = false;

            foreach ($section->blocks as $inner) {
                if (!self::isTiles($inner)) {
                    $kept[] = $inner;
                    $tabled = $tabled || $inner->content instanceof Table;
                    $wide = $wide || ($inner->content instanceof Table && $inner->content->wide);
                }
            }

            foreach ($section->blocks as $inner) {
                if (!self::isTiles($inner) || $inner->content === []) {
                    continue;
                }

                foreach ($inner->content as $tile) {
                    if ($tile->check !== null) {
                        $checks[] = ['line' => $tile->check, 'sort' => $tile->sort, 'anchor' => $tabled ? 'jm-' . $section->id : null];
                    }
                }
            }

            if ($kept !== [] || $section->tallies !== []) {
                $main[] = Block::section(new Section($section->id, $section->title, $kept, $section->sort, $section->direction, $section->sorts, $section->tallies));
            }
        }

        $led = $composed && $checks !== [];
        $beside = null;

        if ($led && ($main[0] ?? null)?->content instanceof DetailRow) {
            $beside = array_shift($main);
        }

        return new self($checks, $totals, $main, $wide || $head !== null, $head, $instances, $findings, $cards, $checked, $checking, $led, $beside);
    }

    /** @return 'ok'|'warn'|'bad'|'unknown' the tone of the worst check it tells, or the one of its component */
    public function tone(): string
    {
        return $this->head === null ? Tile::worstTone(array_column($this->checks, 'line')) : $this->head->verdict;
    }

    public function hasAside(): bool
    {
        return ($this->checks !== [] && !$this->led) || $this->totals !== [] || $this->checked || $this->cards !== [];
    }

    /**
     * @return array{?DetailRow, list<DetailCard>} the row without the cards that stand aside, null when none is left, and those cards
     */
    private static function split(DetailRow $row): array
    {
        $kept = [];
        $aside = [];

        foreach ($row->items as $item) {
            if ($item instanceof DetailCard) {
                if ($item->aside) {
                    $aside[] = $item;
                } else {
                    $kept[] = $item;
                }

                continue;
            }

            $stacked = [];

            foreach ($item->cards as $card) {
                if ($card->aside) {
                    $aside[] = $card;
                } else {
                    $stacked[] = $card;
                }
            }

            if ($stacked !== []) {
                $kept[] = \count($stacked) === \count($item->cards) ? $item : new DetailColumn($stacked, $item->weight);
            }
        }

        return [$kept === [] ? null : ($aside === [] ? $row : new DetailRow($kept)), $aside];
    }

    /** @return array<'bad'|'warn', int> how many checks it tells, by tone, the worst first */
    public function counts(): array
    {
        $counts = ['bad' => 0, 'warn' => 0];

        foreach ($this->checks as $check) {
            ++$counts[$check['line']->tone];
        }

        return array_filter($counts);
    }

    /** @phpstan-assert-if-true list<Tile> $block->content */
    private static function isTiles(Block $block): bool
    {
        return \in_array($block->type, [Block::TILES, Block::CHECKS], true) && $block->state === BlockState::Ready;
    }
}
