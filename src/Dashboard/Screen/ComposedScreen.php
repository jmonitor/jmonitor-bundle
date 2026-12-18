<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\PartsSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\RecordedScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\DigestPartInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\CardPart;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;

final class ComposedScreen implements RecordedScreenInterface, PartsSourceInterface
{
    /** @var list<SectionInterface> */
    private readonly array $sections;

    /**
     * @param non-empty-string           $id
     * @param iterable<SectionInterface> $sections
     */
    public function __construct(
        private readonly string $id,
        private readonly string $label,
        private readonly string $heading,
        iterable $sections,
    ) {
        $this->sections = array_values([...$sections]);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function digestFigures(): array
    {
        return [];
    }

    public function digestParts(): array
    {
        return array_map(fn(DigestPartInterface $section): CardPart => new CardPart($this->cardOf($section), $section->title(), new DigestFace($section->digestFace())), $this->digested());
    }

    public function heading(): string
    {
        return $this->heading;
    }

    public function isAvailable(): bool
    {
        return $this->sections() !== [];
    }

    public function digest(DigestContext $context): Digest
    {
        $parts = [];
        $empty = true;
        $alerts = [];
        $checks = [];

        foreach ($this->digested() as $section) {
            $card = $this->cardOf($section);
            $part = $section->digestPart($context, $card);
            $parts[] = new CardPart($card, $section->title(), $part->face ?? new DigestFace($section->digestFace()), $part->table, $part->far);
            $empty = $empty && $part->empty;
            array_push($checks, ...array_map(static fn(Tile $tile): ?CheckLine => $tile->check, $part->tiles));
            array_push($alerts, ...$context->alerts($this->id, $this->label, $part->tiles, 'jm-' . $section->id()));
        }

        $tones = [$context->tone($this->id), Tile::worstTone($checks)];
        $tone = \in_array('bad', $tones, true) ? 'bad' : (\in_array('warn', $tones, true) ? 'warn' : 'ok');

        return new Digest($this->id, $this->digestTitle(), $tone, [], empty: $empty, alerts: $alerts, parts: $parts);
    }

    /** @return list<SectionInterface> the available ones */
    public function sections(): array
    {
        return array_values(array_filter($this->sections, static fn(SectionInterface $section): bool => $section->isAvailable()));
    }

    /** @return list<DigestPartInterface> the one that says what runs next first */
    private function digested(): array
    {
        $digested = array_values(array_filter($this->sections(), static fn(SectionInterface $section): bool => $section instanceof DigestPartInterface && $section->hasDigest()));
        usort($digested, static fn(DigestPartInterface $a, DigestPartInterface $b): int => ($b->digestFace() === DigestFace::NEXT) <=> ($a->digestFace() === DigestFace::NEXT));

        return $digested;
    }

    private function cardOf(SectionInterface $section): string
    {
        return $this->id . '-' . $section->id();
    }
}
