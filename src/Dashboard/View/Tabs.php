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

    /**
     * @param list<Tab> $tabs in the order of the stack, those the row hides included
     */
    public function __construct(
        public readonly array $tabs,
    ) {}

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

        return $tabs === [] ? null : new self($tabs);
    }

    public function onOverview(): bool
    {
        foreach ($this->tabs as $tab) {
            if ($tab->current) {
                return false;
            }
        }

        return true;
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
