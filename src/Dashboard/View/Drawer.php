<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** What the button of the toolbar opens beside the page: the settings of the bundle. */
final class Drawer
{
    /**
     * @param list<CardSetting> $settings each with the key that sets it as its hint
     */
    public function __construct(
        public readonly array $settings,
    ) {}
}
