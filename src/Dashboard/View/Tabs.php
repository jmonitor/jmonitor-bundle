<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * The row of tabs under the top bar: the Overview, then what the stack shows that has a page of its own.
 */
final class Tabs
{
    /** The screen whose children are the pages of the tabs. */
    public const ROOT = 'dashboards';

    /** @var list<Tab> the same tabs as the row lays them out: the pinned ones as the browser lists them, then the others */
    public readonly array $row;

    /**
     * @param list<Tab>    $tabs       in the order of the stack, those the row hides included
     * @param bool         $onOverview no tab is displayed, even one the stack does not show
     * @param list<string> $pinned     the ids the browser keeps as tabs, the last one pinned at the end
     */
    public function __construct(
        public readonly array $tabs,
        public readonly bool $onOverview = true,
        array $pinned = [],
    ) {
        $rank = array_flip($pinned);
        $row = $tabs;
        usort($row, static fn(Tab $a, Tab $b): int => ($rank[$a->id] ?? \PHP_INT_MAX) <=> ($rank[$b->id] ?? \PHP_INT_MAX));
        $this->row = $row;
    }

    /**
     * @param list<string> $pinned  the ids the browser keeps as tabs
     * @param ?string      $current the id of the tab displayed, null on the Overview
     */
    public static function of(StackGlance $stack, array $pinned, ?string $current): ?self
    {
        $tabs = [];

        if ($stack->server?->path !== null) {
            $tabs[] = self::tab('system', 'Server', $stack->server->tone, $pinned, $current);
        }

        foreach ($stack->pills as $pill) {
            if ($pill->path !== null) {
                $tabs[] = self::tab($pill->id, $pill->name, $pill->tone, $pinned, $current);
            }
        }

        return $tabs === [] ? null : new self($tabs, $current === null, $pinned);
    }

    /**
     * @param 'ok'|'warn'|'bad'|'unknown' $tone
     * @param list<string>                $pinned
     */
    private static function tab(string $id, string $name, string $tone, array $pinned, ?string $current): Tab
    {
        return new Tab($id, $name, $tone, self::ROOT . '/' . $id, \in_array($id, $pinned, true), $id === $current);
    }
}
