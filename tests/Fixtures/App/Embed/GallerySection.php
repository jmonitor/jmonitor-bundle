<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Fixtures\App\Embed;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * A section of the composed gallery screen, whatever is stored: one in alert, one steady, one with a single row.
 */
final class GallerySection implements SectionInterface
{
    /** @param 'failing'|'steady'|'unbriefed' $id */
    public function __construct(private readonly string $id) {}

    public function id(): string
    {
        return $this->id;
    }

    public function title(): string
    {
        return match ($this->id) {
            'failing' => 'Deliveries',
            'steady' => 'Imports',
            'unbriefed' => 'Reports',
        };
    }

    public function summary(): string
    {
        return match ($this->id) {
            'failing' => 'A section in alert: its table counts failures.',
            'steady' => 'A steady section, whose table nests a row under another.',
            'unbriefed' => 'A section with a single row.',
        };
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function sorts(): array
    {
        return ['count' => 'desc', 'name' => 'asc'];
    }

    public function emptyState(Period $period): array
    {
        return ['title' => 'Nothing in the ' . $period->label() . '.', 'text' => ''];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        return match ($this->id) {
            'failing' => new ScreenView([$this->table([['carrier:pickup', '30', '3'], ['carrier:label', '15', '0']])]),
            'steady' => new ScreenView([$this->table([['import:prices', '8', '0'], ['import:stock', '4', '0']], [1 => [['import:stock --full', '1', '0']]])]),
            'unbriefed' => new ScreenView([$this->table([['report:weekly', '4', '0']])]),
        };
    }

    /**
     * @param list<array{string, string, string}>             $rows   name, count, failed
     * @param array<int, list<array{string, string, string}>> $nested position of a row => the rows nested under it
     */
    private function table(array $rows, array $nested = []): Table
    {
        $built = [];

        foreach ($rows as $i => $row) {
            $built[] = self::row($row, false);

            foreach ($nested[$i] ?? [] as $child) {
                $built[] = self::row($child, true);
            }
        }

        return new Table($this->id, $this->title(), [
            new Column('name', 'Name', false, 'name'),
            new Column('count', 'Count', sort: 'count'),
            new Column('failed', 'Failed'),
        ], $built);
    }

    /** @param array{string, string, string} $row */
    private static function row(array $row, bool $nested): Row
    {
        return new Row(($nested ? 'nested-' : '') . $row[0], [
            'name' => new Cell($row[0], kind: 'code'),
            'count' => new Cell($row[1]),
            'failed' => new Cell($row[2], $row[2] === '0' ? 'zero' : 'bad'),
        ], nested: $nested);
    }
}
