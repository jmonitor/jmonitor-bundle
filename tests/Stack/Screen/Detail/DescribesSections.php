<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Symfony\Component\Clock\MockClock;

trait DescribesSections
{
    private const NBSP = "\u{00A0}";

    /**
     * Each section as a line: a value is followed by " [<mark>]" when it carries one.
     *
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return list<array<mixed>>
     */
    private static function describe(array $sections): array
    {
        return array_map(static fn(FigureBox|Notice|Table $section): array => match (true) {
            $section instanceof Notice => ['notice', $section->tone, $section->title, $section->text],
            $section instanceof Table => ['table', $section->title, array_map(static fn(Row $row): string => implode(' | ', array_map(static fn(Cell $cell): string => $cell->text, $row->cells)), $section->rows)],
            $section->reading => ['reading', $section->title],
            $section->names !== [] => ['names', $section->title, $section->names],
            default => ['box', $section->title, array_combine(
                array_map(static fn(Figure $figure): string => $figure->label, $section->figures),
                array_map(static fn(Figure $figure): string => $figure->value . ($figure->mark === null ? '' : ' [' . $figure->mark->label . ']'), $section->figures),
            )],
        }, $sections);
    }

    /**
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return list<string>
     */
    private static function titles(array $sections): array
    {
        return array_map(static fn(FigureBox|Notice|Table $section): string => match (true) {
            $section instanceof Notice => 'notice: ' . $section->title,
            $section instanceof FigureBox && $section->reading => 'reading',
            default => $section->title,
        }, $sections);
    }

    /**
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return array<string, ?string> "box / label" => hint, over every figure
     */
    private static function hints(array $sections): array
    {
        return self::figures($sections, static fn(Figure $figure): ?string => $figure->hint);
    }

    /**
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return array<string, float> "box / label" => share, over the figures that draw a bar
     */
    private static function shares(array $sections): array
    {
        return array_filter(self::figures($sections, static fn(Figure $figure): ?float => $figure->share), static fn(?float $share): bool => $share !== null);
    }

    /**
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return list<string> "box / label" of the figures named after a setting
     */
    private static function settings(array $sections): array
    {
        return array_keys(array_filter(self::figures($sections, static fn(Figure $figure): bool => $figure->setting)));
    }

    /**
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return array<string, array{string, ?string, ?string}> title => text, tone and reason, over the boxes that carry an age
     */
    private static function ages(array $sections): array
    {
        $ages = [];

        foreach ($sections as $section) {
            if ($section instanceof FigureBox && $section->age !== null) {
                $ages[$section->title] = [$section->age->text, $section->age->tone, $section->age->reason];
            }
        }

        return $ages;
    }

    /**
     * @template T
     *
     * @param list<FigureBox|Notice|Table> $sections
     * @param \Closure(Figure): T          $read
     *
     * @return array<string, T>
     */
    private static function figures(array $sections, \Closure $read): array
    {
        $values = [];

        foreach ($sections as $section) {
            foreach ($section instanceof FigureBox ? $section->figures : [] as $figure) {
                $values[$section->title . ' / ' . $figure->label] = $read($figure);
            }
        }

        return $values;
    }

    private static function nb(string $value): string
    {
        return str_replace(' ', self::NBSP, $value);
    }

    private static function instance(ComponentSnapshot $snapshot): InstanceState
    {
        return new InstanceState(null, null, null, $snapshot);
    }

    /**
     * @return list<Finding>
     */
    private static function findings(ComponentSnapshot $snapshot, bool $debug = false): array
    {
        return (new StackChecks([], $debug, new MockClock('@' . Snapshots::NOW)))->health(Snapshots::stack($snapshot))->of($snapshot->component);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    private static function withoutWarnings(\Closure $run): mixed
    {
        set_error_handler(static fn(int $level, string $message): never => throw new \ErrorException($message, 0, $level));

        try {
            return $run();
        } finally {
            restore_error_handler();
        }
    }
}
