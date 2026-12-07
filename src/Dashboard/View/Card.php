<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/** A card under a head that names it: rows each led by a dot, settings, or versions. */
final class Card
{
    public const LIST = 'list';
    public const SETTINGS = 'settings';
    public const VERSIONS = 'versions';

    /**
     * @param string                          $id      names its title in the page, as "jm-card-<id>"
     * @param 'list'|'settings'|'versions'    $shape
     * @param list<CardRow>|list<CardSetting> $rows
     * @param ?string                         $mention shown at the right of its title
     * @param bool                            $code    its mention is a path or a name of code
     * @param ?Notice                         $notice  shown above its rows
     * @param ?string                         $more    what was left out, as a sentence under its rows
     * @param list<AbsentComponent>           $absent  the components looked for and not found, after its rows
     */
    private function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $shape,
        public readonly array $rows,
        public readonly ?string $mention,
        public readonly bool $code,
        public readonly ?Notice $notice,
        public readonly ?string $more,
        public readonly array $absent = [],
    ) {}

    /**
     * @param list<CardRow>         $rows
     * @param list<AbsentComponent> $absent
     */
    public static function ofRows(string $id, string $title, array $rows, ?string $mention = null, ?Notice $notice = null, ?string $more = null, array $absent = []): self
    {
        return new self($id, $title, self::LIST, $rows, $mention, false, $notice, $more, $absent);
    }

    /**
     * A label in grey, then its value at the right.
     *
     * @param list<CardSetting> $settings
     */
    public static function ofSettings(string $id, string $title, array $settings, ?string $mention = null, bool $code = false): self
    {
        return new self($id, $title, self::SETTINGS, $settings, $mention, $code, null, null);
    }

    /**
     * A name, then its value in bold, and its mark at the right.
     *
     * @param list<CardSetting> $settings
     */
    public static function ofVersions(string $id, string $title, array $settings, ?string $mention = null): self
    {
        return new self($id, $title, self::VERSIONS, $settings, $mention, false, null, null);
    }
}
