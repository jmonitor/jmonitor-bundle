<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\RecordedScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\DigestPartInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\DigestRun;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;

final class ComposedScreen implements RecordedScreenInterface, DigestSourceInterface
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
        $groups = array_map(
            static fn(SectionInterface $section): array => $section instanceof DigestPartInterface ? $section->digestFigures() : [],
            $this->sections(),
        );

        return array_values(array_filter($groups, static fn(array $labels): bool => $labels !== []));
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
        $groups = [];
        $names = [];
        $runs = [];
        $others = [];
        $empty = true;
        $alerts = [];

        foreach ($this->sections() as $section) {
            $part = $section instanceof DigestPartInterface ? $section->digestPart($context) : null;

            if ($part === null) {
                continue;
            }

            $groups[] = $part->figures;
            $names[] = $section->title();
            $empty = $empty && $part->empty;
            array_push($runs, ...$part->runs);
            array_push($alerts, ...$context->alerts($this->id, $this->label, $part->tiles, 'jm-' . $section->id()));

            if ($part->other !== null) {
                $others[] = $part->other->row(true);
            }
        }

        $columns = [
            new Column('name', 'Name', false),
            new Column('runs', 'Runs', sort: 'runs'),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('problems', 'Problems', false, 'problems'),
        ];
        $sort = $context->sort($this->id, $columns, 'problems');
        $rows = array_map(static fn(DigestRun $run): Row => $run->row(), \array_slice(DigestRun::sorted($runs, $sort->sort, $sort->isDescending()), 0, Digest::MAX_LINES));

        return new Digest(
            $this->id,
            $this->digestTitle(),
            $context->tone($this->id),
            $groups,
            empty: $empty,
            names: $names,
            alerts: $alerts,
            table: DigestTable::of($columns, $rows, $others, \count($runs), $sort, 'runs', followed: false),
        );
    }

    /** @return list<SectionInterface> the available ones */
    public function sections(): array
    {
        return array_values(array_filter($this->sections, static fn(SectionInterface $section): bool => $section->isAvailable()));
    }
}
