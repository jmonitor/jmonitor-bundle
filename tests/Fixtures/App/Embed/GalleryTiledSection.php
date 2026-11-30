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
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * A tiled section of the gallery, whatever is stored: one with its table, one without data.
 */
final class GalleryTiledSection implements SectionInterface
{
    /** @param 'uploads'|'webhooks' $id */
    public function __construct(private readonly string $id) {}

    public function id(): string
    {
        return $this->id;
    }

    public function title(): string
    {
        return ucfirst($this->id);
    }

    public function summary(): string
    {
        return 'A summary that a tiled section does not show.';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function sorts(): array
    {
        return ['count' => 'desc', 'name' => 'asc', 'problems' => 'desc'];
    }

    public function emptyState(Period $period): array
    {
        return ['title' => 'A line that a tiled section does not show.', 'text' => ''];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        if ($this->id === 'webhooks') {
            return new ScreenView(tables: [$this->table([])], tiles: [
                new Tile('Calls', '0', 'Webhooks your code sent.'),
                new Tile('Time in calls', '0', 'Time your code waited for them.'),
                new Tile('Failed', '0', 'Webhooks without an answer.', sort: 'webhooks.problems', table: 'webhooks'),
            ]);
        }

        return new ScreenView(tables: [$this->table([['avatars', '1,180', ''], ['invoices', '24', '3 too large']])], tiles: [
            new Tile('Uploads', '1,204', 'Files your users sent.'),
            new Tile('Rejected', '0', 'Files refused before they were read.'),
            new Tile('Too large', '3', 'Files over the size limit.', new Tag('Warning', 'warn'), sort: 'uploads.problems', table: 'uploads'),
        ]);
    }

    /** @param list<array{string, string, string}> $rows name, count, problem */
    private function table(array $rows): Table
    {
        return new Table($this->id, $this->title(), [
            new Column('name', 'Name', false, 'name'),
            new Column('count', 'Count', sort: 'count'),
            new Column('problems', 'Problems', false, 'problems'),
        ], array_map(static fn(array $row): Row => new Row($row[0], [
            'name' => new Cell($row[0], kind: 'code'),
            'count' => new Cell($row[1]),
            'problems' => Cell::tags($row[2] === '' ? [] : [new Tag($row[2], 'warn')]),
        ]), $rows), titled: false);
    }
}
