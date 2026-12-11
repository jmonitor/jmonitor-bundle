<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** What the button of the toolbar opens beside the page: the versions of the packages and the settings of the bundle. */
final class Drawer
{
    /**
     * @param list<CardSetting> $versions
     * @param list<CardSetting> $settings each with the key that sets it as its hint
     */
    public function __construct(
        public readonly array $versions,
        public readonly array $settings,
    ) {}
}
