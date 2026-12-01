<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Fixtures\App\Embed;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\BlockSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\Section\SectionInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * A section of a screen of tiled sections, whatever is stored: a tally after the tiles above a table, a tally of many
 * figures after tiles at zero, and a tally alone under the title of a section whose view brings nothing.
 */
final class GalleryTalliedSection implements SectionInterface, BlockSourceInterface
{
    public const MANY = 50;

    /** @param 'transfers'|'backlog'|'exports' $id */
    public function __construct(private readonly string $id) {}

    /**
     * @return array<string, Block> a tally in each of its states
     */
    public static function tallies(): array
    {
        $counted = [new TallyFigure('async', '1,234'), new TallyFigure('failed', '0')];
        $uncounted = [new TallyFigure('async', '3'), new TallyFigure('events', hint: 'this transport cannot count'), new TallyFigure('failed', '0')];
        $many = array_map(static fn(int $i): TallyFigure => new TallyFigure($i === 7 ? str_pad('a_transport_with_a_very_long_name', 200, '_and_a_very_long_name') : 'transport_' . $i, (string) (($i * 37) % 11)), range(1, self::MANY));

        return [
            'counted' => Block::tally(new Tally('Queues', $counted, tag: 'now', definition: "Messages waiting in each transport, counted 12\u{00A0}s ago.")),
            'uncounted' => Block::tally(new Tally('Queues', $uncounted, tag: 'now', definition: 'Messages waiting in each transport, counted just now.')),
            'counting' => Block::tally(new Tally('Queues', status: 'Counting…', definition: 'The messages waiting in each transport are being counted.'))->withReading(),
            'failed' => Block::tally(new Tally('Queues', tag: 'Not counted', tone: 'warn', definition: "The command counting the queues failed (exit code: 1). Next try in 48\u{00A0}s. Turn the count off with jmonitor.stack.symfony.messenger: false.")),
            'stale' => Block::tally(new Tally('Queues', $counted, tag: 'stale', tone: 'warn', definition: "Could not be counted again: did not answer in time. Next try in 9\u{00A0}min.")),
            'many' => Block::tally(new Tally('Queues', $many, tag: 'now', definition: 'Messages waiting in each transport, counted just now.')),
        ];
    }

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
        return ['count' => 'desc', 'name' => 'asc'];
    }

    public function emptyState(Period $period): array
    {
        return ['title' => 'A line that a tiled section does not show.', 'text' => ''];
    }

    public function blocks(ScreenRequest $request): array
    {
        return [self::tallies()[match ($this->id) {
            'transfers' => 'uncounted',
            'backlog' => 'many',
            'exports' => 'stale',
        }]];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        return match ($this->id) {
            'transfers' => new ScreenView(tables: [$this->table([['wire', '1,180'], ['card', '24']])], tiles: [
                new Tile('Sent', '1,204', 'Transfers your code started.'),
                new Tile('Failed', '0', 'Transfers that were refused.'),
            ]),
            'backlog' => new ScreenView(tables: [$this->table([])], tiles: [
                new Tile('Waiting', '0', 'Jobs that did not start yet.'),
                new Tile('Oldest', Tile::NO_VALUE, 'How long the oldest one has waited.'),
            ]),
            'exports' => new ScreenView(),
        };
    }

    /** @param list<array{string, string}> $rows name, count */
    private function table(array $rows): Table
    {
        return new Table($this->id, $this->title(), [
            new Column('name', 'Name', false, 'name'),
            new Column('count', 'Count', sort: 'count'),
        ], array_map(static fn(array $row): Row => new Row($row[0], [
            'name' => new Cell($row[0], kind: 'code'),
            'count' => new Cell($row[1]),
        ]), $rows), titled: false);
    }
}
