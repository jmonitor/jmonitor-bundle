<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\RecordedScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\DigestPartInterface;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;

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
        $failures = [];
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
            array_push($failures, ...$part->failures);
            array_push($alerts, ...$context->alerts($this->id, $this->label, $part->tiles, 'jm-' . $section->id()));
        }

        usort($failures, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

        return new Digest($this->id, $this->digestTitle(), $context->tone($this->id), $groups, array_column($failures, 1), $empty, $names, $alerts);
    }

    /** @return list<SectionInterface> the available ones */
    public function sections(): array
    {
        return array_values(array_filter($this->sections, static fn(SectionInterface $section): bool => $section->isAvailable()));
    }
}
