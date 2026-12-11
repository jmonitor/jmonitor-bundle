<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;

/**
 * The blocks of a screen of the application, laid out as its detail: what it found and its figures aside, its tables in the main column.
 *
 * @phpstan-type Check array{line: CheckLine, sort: ?string, anchor: ?string}
 * @phpstan-type Totals array{id: string, title: string, tiles: non-empty-list<Tile>}
 */
final class Modal
{
    /**
     * @param list<Check>  $checks  the raised checks, each with the sort and the anchor of the table that lists what raised it
     * @param list<Totals> $totals  the figures, one group per section
     * @param list<Block>  $tallies
     * @param list<Block>  $main    the tables, the sections reduced to theirs, and whatever stands in their place
     * @param bool         $wide    whether one of its tables needs the whole width
     */
    private function __construct(
        public readonly array $checks,
        public readonly array $totals,
        public readonly array $tallies,
        public readonly array $main,
        public readonly bool $wide,
    ) {}

    public static function of(Page $page): self
    {
        $checks = [];
        $totals = [];
        $tallies = [];
        $main = [];
        $wide = false;
        $first = null;

        foreach ($page->body() as $block) {
            if ($first === null && $block->content instanceof Table) {
                $first = $block->content->id;
            }
        }

        foreach ($page->body() as $block) {
            $section = $block->content instanceof Section ? $block->content : null;

            if ($section === null) {
                if (self::isTiles($block)) {
                    foreach ($block->content as $tile) {
                        if ($tile->check !== null) {
                            $table = $tile->table === null ? ($tile->sort === null ? null : $first) : ($page->showsTable($tile->table) ? $tile->table : null);
                            $checks[] = ['line' => $tile->check, 'sort' => $tile->sort, 'anchor' => $table === null ? null : 'jm-' . $table . '-wrap'];
                        }
                    }

                    if ($block->content !== []) {
                        $totals[] = ['id' => 'totals', 'title' => 'Totals', 'tiles' => $block->content];
                    }

                    continue;
                }

                $wide = $wide || ($block->content instanceof Table && $block->content->wide);
                $main[] = $block;

                continue;
            }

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

                $totals[] = ['id' => $section->id, 'title' => $section->title, 'tiles' => $inner->content];
            }

            array_push($tallies, ...$section->tallies);

            if ($kept !== []) {
                $main[] = Block::section(new Section($section->id, $section->title, $kept, $section->sort, $section->direction, $section->sorts));
            }
        }

        return new self($checks, $totals, $tallies, $main, $wide);
    }

    /** @return 'ok'|'warn'|'bad' the tone of the worst check it tells */
    public function tone(): string
    {
        return Tile::worstTone(array_column($this->checks, 'line'));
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
        return $block->type === Block::TILES && $block->state === BlockState::Ready;
    }
}
