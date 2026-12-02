<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Block
{
    public const CARDS = 'cards';
    public const TILES = 'tiles';
    public const TABLE = 'table';
    public const SUBNAV = 'subnav';
    public const NOTICE = 'notice';
    public const CHECKS = 'checks';
    public const COMPONENTS = 'components';
    public const COMPONENT_TILES = 'component_tiles';
    public const COMPONENT_HEAD = 'component_head';
    public const COMPONENT_CHECKS = 'component_checks';
    public const FIGURE_BOXES = 'figure_boxes';
    public const GAUGES = 'gauges';
    public const FACTS = 'facts';
    public const INSTANCES = 'instances';
    public const SECTION = 'section';
    public const LEAD = 'lead';
    public const GUIDE = 'guide';
    public const MAP = 'map';
    public const PLACES = 'places';
    public const STATUS = 'status';
    public const ALERTS = 'alerts';
    public const TALLY = 'tally';

    private function __construct(
        public readonly string $type,
        public readonly BlockState $state,
        public readonly mixed $content,
        public readonly string $title = '',
        public readonly string $text = '',
        public readonly bool $reading = false,
    ) {}

    /** @param list<Card> $cards */
    public static function cards(array $cards): self
    {
        return new self(self::CARDS, BlockState::Ready, $cards);
    }

    /** @param list<Tile> $tiles */
    public static function tiles(array $tiles): self
    {
        return new self(self::TILES, BlockState::Ready, $tiles);
    }

    public static function table(Table $table): self
    {
        return new self(self::TABLE, BlockState::Ready, $table);
    }

    public static function subnav(SubNav $subnav): self
    {
        return new self(self::SUBNAV, BlockState::Ready, $subnav);
    }

    public static function notice(Notice $notice): self
    {
        return new self(self::NOTICE, BlockState::Ready, $notice);
    }

    public static function checks(CheckList $checks): self
    {
        return new self(self::CHECKS, BlockState::Ready, $checks);
    }

    public static function components(ComponentCards $components): self
    {
        return new self(self::COMPONENTS, BlockState::Ready, $components);
    }

    public static function componentTiles(ComponentTiles $tiles): self
    {
        return new self(self::COMPONENT_TILES, BlockState::Ready, $tiles);
    }

    public static function componentHead(ComponentHead $head): self
    {
        return new self(self::COMPONENT_HEAD, BlockState::Ready, $head);
    }

    /** @param list<ComponentCheck> $checks */
    public static function componentChecks(array $checks): self
    {
        return new self(self::COMPONENT_CHECKS, BlockState::Ready, $checks);
    }

    /** @param list<FigureBox> $boxes */
    public static function figureBoxes(array $boxes): self
    {
        $reading = array_filter($boxes, static fn(FigureBox $box): bool => $box->reading) !== [];

        return new self(self::FIGURE_BOXES, BlockState::Ready, $boxes, reading: $reading);
    }

    public static function gauges(Gauges $gauges): self
    {
        return new self(self::GAUGES, BlockState::Ready, $gauges);
    }

    public static function facts(Facts $facts): self
    {
        return new self(self::FACTS, BlockState::Ready, $facts);
    }

    public static function instances(InstanceNav $nav): self
    {
        return new self(self::INSTANCES, BlockState::Ready, $nav);
    }

    public static function lead(Lead $lead): self
    {
        return new self(self::LEAD, BlockState::Ready, $lead);
    }

    public static function guide(Guide $guide): self
    {
        return new self(self::GUIDE, BlockState::Ready, $guide);
    }

    public static function map(Map $map): self
    {
        return new self(self::MAP, BlockState::Ready, $map);
    }

    public static function places(Places $places): self
    {
        return new self(self::PLACES, BlockState::Ready, $places);
    }

    public static function status(Status $status): self
    {
        return new self(self::STATUS, BlockState::Ready, $status);
    }

    public static function alerts(Alerts $alerts): self
    {
        return new self(self::ALERTS, BlockState::Ready, $alerts);
    }

    public static function tally(Tally $tally): self
    {
        return new self(self::TALLY, BlockState::Ready, $tally);
    }

    public static function section(Section $section): self
    {
        $reading = array_filter([...$section->blocks, ...$section->tallies], static fn(self $block): bool => $block->reading) !== [];

        return new self(self::SECTION, BlockState::Ready, $section, reading: $reading);
    }

    public static function unavailable(string $type, BlockState $state, string $title = '', string $text = ''): self
    {
        if ($state === BlockState::Ready) {
            throw new \LogicException('An unavailable block cannot be ready.');
        }

        return new self($type, $state, null, $title, $text, $state === BlockState::Reading);
    }

    public function withReading(): self
    {
        return new self($this->type, $this->state, $this->content, $this->title, $this->text, true);
    }
}
