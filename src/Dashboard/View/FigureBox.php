<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class FigureBox
{
    /**
     * @param list<Figure> $figures
     * @param list<string> $names
     */
    private function __construct(
        public readonly string $title,
        public readonly array $figures,
        public readonly array $names,
        public readonly bool $reading,
        public readonly ?string $hint,
        public readonly ?BoxAge $age,
    ) {}

    /**
     * @param list<Figure> $figures
     * @param ?string      $hint    read on hover of the title
     */
    public static function ofFigures(string $title, array $figures, ?string $hint = null, ?BoxAge $age = null): self
    {
        return new self($title, $figures, [], false, $hint, $age);
    }

    /**
     * @param list<string> $names
     * @param ?string      $hint  read on hover of the title
     */
    public static function ofNames(string $title, array $names, ?string $hint = null, ?BoxAge $age = null): self
    {
        return new self($title, [], $names, false, $hint, $age);
    }

    /**
     * @param string $title only heard by a screen reader
     */
    public static function beingRead(string $title): self
    {
        return new self($title, [], [], true, null, null);
    }

    public function withAge(BoxAge $age): self
    {
        return new self($this->title, $this->figures, $this->names, $this->reading, $this->hint, $age);
    }

    public function isEmpty(): bool
    {
        return !$this->reading && $this->figures === [] && $this->names === [];
    }

    /**
     * The tone of its frame: the worst one among its figures marked critical or warning.
     *
     * @return 'bad'|'warn'|null
     */
    public function tone(): ?string
    {
        $tones = array_map(static fn(Figure $figure): ?string => $figure->tone(), $this->figures);

        return match (true) {
            \in_array('bad', $tones, true) => 'bad',
            \in_array('warn', $tones, true) => 'warn',
            default => null,
        };
    }
}
