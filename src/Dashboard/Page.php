<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\View\Alerts;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\Drawer;
use Jmonitor\JmonitorBundle\Dashboard\View\Section;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tabs;
use Jmonitor\JmonitorBundle\Dashboard\View\Version;

final class Page
{
    /**
     * @param list<Block>                 $blocks
     * @param array<string, 'asc'|'desc'> $sorts
     * @param array<string, string>       $query  what a link to this page, its fragment or the rest of it carries
     * @param bool                        $sorted whether its sort was asked for, and not the default one
     */
    public function __construct(
        public readonly ScreenInterface $screen,
        public readonly array $blocks,
        public readonly ?Period $period,
        public readonly string $sort,
        public readonly string $direction,
        public readonly array $sorts,
        public readonly array $query = [],
        public readonly ?RaisedChecks $raised = null,
        public readonly ?Drawer $drawer = null,
        public readonly bool $sorted = true,
        public readonly ?Version $version = null,
    ) {}

    /** @return array<string, string> what a link that keeps its sort carries: a default sort is chosen again at each display */
    public function sortQuery(): array
    {
        return $this->sorted && $this->sort !== '' ? ['sort' => $this->sort, 'dir' => $this->direction] : [];
    }

    /** The checks raised on its cards and on the stack, null when none is or while its cards are awaited */
    public function alerts(): ?Alerts
    {
        $alerts = [];

        foreach ($this->blocks as $block) {
            if ($block->type === Block::AWAITED_DIGESTS) {
                return null;
            }

            if ($block->content instanceof StackGlance) {
                array_push($alerts, ...$block->content->alerts);
            } elseif ($block->type === Block::DIGESTS && $block->state === BlockState::Ready) {
                /** @var list<Digest> $digests */
                $digests = $block->content;

                foreach ($digests as $digest) {
                    array_push($alerts, ...$digest->alerts);
                }
            }
        }

        return Alerts::of($alerts);
    }

    /**
     * The row of tabs its stack gives, null when it shows no stack or none of its components has a page
     *
     * @param list<string> $pinned  the ids the browser keeps as tabs
     * @param ?string      $current the id of the tab displayed, null on this page
     */
    public function tabs(array $pinned, ?string $current = null): ?Tabs
    {
        foreach ($this->blocks as $block) {
            if ($block->content instanceof StackGlance) {
                return Tabs::of($block->content, $pinned, $current);
            }
        }

        return null;
    }

    public function state(): string
    {
        $states = array_unique(self::states($this->blocks));

        return match (\count($states)) {
            0 => 'ready',
            1 => reset($states),
            default => 'mixed',
        };
    }

    /**
     * @param list<Block> $blocks
     *
     * @return list<string>
     */
    private static function states(array $blocks): array
    {
        $states = [];

        foreach ($blocks as $block) {
            if (!$block->content instanceof Section) {
                $states[] = $block->state->value;

                continue;
            }

            $states = [...$states, ...self::states($block->content->blocks)];
        }

        return $states;
    }

    public function isReading(): bool
    {
        foreach ($this->blocks as $block) {
            if ($block->reading) {
                return true;
            }
        }

        return false;
    }

    public function showsTable(string $id): bool
    {
        foreach ($this->blocks as $block) {
            foreach ($block->content instanceof Section ? $block->content->blocks : [$block] as $inner) {
                if (($inner->content instanceof Table || $inner->content instanceof Sheets) && $inner->content->id === $id) {
                    return true;
                }
            }
        }

        return false;
    }

    public function directionFor(string $sort): string
    {
        if ($sort !== $this->sort) {
            return $this->sorts[$sort] ?? 'desc';
        }

        return $this->direction === 'asc' ? 'desc' : 'asc';
    }
}
