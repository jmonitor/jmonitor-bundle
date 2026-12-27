<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class Block
{
    public const TILES = 'tiles';
    public const CHECKS = 'checks';
    public const HEADING = 'heading';
    public const TABLE = 'table';
    public const LANES = 'lanes';
    public const SHEETS = 'sheets';
    public const NOTICE = 'notice';
    public const COMPONENT_HEAD = 'component_head';
    public const COMPONENT_CHECKS = 'component_checks';
    public const FIGURE_BOXES = 'figure_boxes';
    public const DETAIL_ROW = 'detail_row';
    public const INSTANCES = 'instances';
    public const SECTION = 'section';
    public const TALLY = 'tally';
    public const DIGESTS = 'digests';
    public const AWAITED_DIGESTS = 'awaited_digests';
    public const ABSENT_DIGESTS = 'absent_digests';
    public const STACK = 'stack';

    private function __construct(
        public readonly string $type,
        public readonly BlockState $state,
        public readonly mixed $content,
        public readonly string $title = '',
        public readonly string $text = '',
        public readonly bool $reading = false,
    ) {}

    /** @param list<Tile> $tiles */
    public static function tiles(array $tiles): self
    {
        return new self(self::TILES, BlockState::Ready, $tiles);
    }

    /** @param list<Tile> $tiles the figures of a screen that tells them in its cards: only the checks they raise are listed */
    public static function checks(array $tiles): self
    {
        return new self(self::CHECKS, BlockState::Ready, $tiles);
    }

    public static function heading(Heading $heading): self
    {
        return new self(self::HEADING, BlockState::Ready, $heading);
    }

    public static function table(Table $table): self
    {
        return new self(self::TABLE, BlockState::Ready, $table);
    }

    public static function lanes(Lanes $lanes): self
    {
        return new self(self::LANES, BlockState::Ready, $lanes);
    }

    public static function sheets(Sheets $sheets): self
    {
        return new self(self::SHEETS, BlockState::Ready, $sheets);
    }

    public static function notice(Notice $notice): self
    {
        return new self(self::NOTICE, BlockState::Ready, $notice);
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

    /** @param non-empty-list<FigureBox> $boxes */
    public static function figureBoxes(array $boxes): self
    {
        return new self(self::FIGURE_BOXES, BlockState::Ready, $boxes, reading: true);
    }

    public static function detailRow(DetailRow $row): self
    {
        return new self(self::DETAIL_ROW, BlockState::Ready, $row);
    }

    public static function instances(InstanceNav $nav): self
    {
        return new self(self::INSTANCES, BlockState::Ready, $nav);
    }

    public static function tally(Tally $tally): self
    {
        return new self(self::TALLY, BlockState::Ready, $tally);
    }

    /** @param non-empty-list<Digest> $digests */
    public static function digests(array $digests): self
    {
        return new self(self::DIGESTS, BlockState::Ready, $digests);
    }

    /** @param non-empty-list<AwaitedDigest> $digests */
    public static function awaitedDigests(array $digests): self
    {
        return new self(self::AWAITED_DIGESTS, BlockState::Ready, $digests, reading: true);
    }

    /** @param non-empty-list<AbsentDigest> $digests */
    public static function absentDigests(array $digests): self
    {
        return new self(self::ABSENT_DIGESTS, BlockState::Ready, $digests);
    }

    public static function stack(StackGlance $stack): self
    {
        return new self(self::STACK, BlockState::Ready, $stack, reading: $stack->reading);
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

        return new self($type, $state, null, $title, $text);
    }

    public function withReading(): self
    {
        return new self($this->type, $this->state, $this->content, $this->title, $this->text, true);
    }
}
