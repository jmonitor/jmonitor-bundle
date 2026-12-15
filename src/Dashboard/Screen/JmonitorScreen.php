<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Buffer\FileBuffer;
use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ConfirmedActionScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\DetailScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Confirmation;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Flush\FlushFailures;
use Jmonitor\JmonitorBundle\Flush\FlushLock;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Storage\Dbal\AggregatesTable;
use Jmonitor\JmonitorBundle\Storage\StorageTablesInterface;
use Jmonitor\JmonitorBundle\Storage\TableUsage;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What JMonitor itself takes and runs on: its tables, its buffer and the versions of its packages.
 */
final class JmonitorScreen implements DigestSourceInterface, BlockScreenInterface, DetailScreenInterface, ConfirmedActionScreenInterface, ResetInterface
{
    private const DELETE = 'delete';
    private const ON_DISK = 'On disk';
    private const ROWS = 'Rows';
    private const ON_DISK_DEFINITION = 'The room the tables of JMonitor take in the database.';
    private const ROWS_DEFINITION = 'The rows the tables of JMonitor hold; ~ when the database estimates them.';

    /** @var list<TableUsage>|false|null false once the read failed */
    private array|false|null $usage = null;

    public function __construct(
        private readonly ?StorageTablesInterface $tables,
        private readonly PackageVersions $versions,
        private readonly ?FileBuffer $buffer = null,
        private readonly ?FlushLock $lock = null,
        private readonly ?BufferDirectory $directory = null,
        private readonly ?FlushFailures $failures = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    public function id(): string
    {
        return 'jmonitor';
    }

    public function label(): string
    {
        return 'JMonitor';
    }

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function digestFigures(): array
    {
        return [[self::ON_DISK, self::ROWS]];
    }

    public function heading(): string
    {
        return 'What JMonitor keeps in your database';
    }

    public function isAvailable(): bool
    {
        return $this->tables !== null;
    }

    public function digest(DigestContext $context): Digest
    {
        $usage = $this->usage();

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            'ok',
            [[
                new DigestFigure(self::ON_DISK, self::bytes($usage), self::ON_DISK_DEFINITION),
                new DigestFigure(self::ROWS, self::rows($usage), self::ROWS_DEFINITION),
            ]],
            array_map(static fn(CardSetting $version): DigestLine => new DigestLine(
                $version->label,
                $version->value,
                $version->mark?->tone === 'warn' ? new Tag($version->mark->label, 'warn') : null,
            ), $this->versions->settings(false)),
            empty: true,
        );
    }

    public function blocks(ScreenRequest $request): array
    {
        $usage = $this->usage();

        return [
            Block::tiles([
                new Tile(self::ON_DISK, self::bytes($usage), self::ON_DISK_DEFINITION),
                new Tile(self::ROWS, self::rows($usage), self::ROWS_DEFINITION),
            ]),
            $usage === null ? Block::unavailable(Block::TABLE, BlockState::Error) : Block::table(self::tablesTable($usage)),
            Block::detailRow(new DetailRow([new DetailCard('buffer', 'Buffer', [new DetailZone([new FigureList($this->bufferFigures($request->now))])])])),
            Block::detailRow(new DetailRow([new DetailCard('versions', 'Versions', [new DetailZone([new FigureList(array_map(
                static fn(CardSetting $version): Figure => new Figure($version->label, $version->value, mark: $version->mark, link: $version->link),
                $this->versions->settings(false),
            ))])])])),
        ];
    }

    public function actions(): array
    {
        return $this->tables === null ? [] : [self::DELETE => 'Delete all data'];
    }

    public function confirmation(string $action): ?Confirmation
    {
        if ($action !== self::DELETE || $this->tables === null) {
            return null;
        }

        $lost = 'The metrics recorded so far are lost.';
        $usage = $this->usage();
        if ($usage === null) {
            return new Confirmation('Delete all data?', $lost, 'Delete');
        }

        if (!$this->tables->freesSpace()) {
            return new Confirmation('Delete all data?', $lost . ' The database keeps the room they take on disk.', 'Delete');
        }

        $aggregates = array_values(array_filter($usage, static fn(TableUsage $table): bool => $table->name === AggregatesTable::NAME))[0] ?? null;

        return new Confirmation(
            'Delete all data?',
            $aggregates?->bytes === null
                ? 'The metrics recorded so far are lost, and the room they take on disk is freed.'
                : 'The metrics recorded so far are lost, and the ' . Figures::bytes($aggregates->bytes) . ' they take on disk are freed.',
            'Delete',
        );
    }

    public function run(string $action): void
    {
        if ($action !== self::DELETE || $this->tables === null) {
            return;
        }

        if (!$this->tables->clear() && $this->tables->freesSpace()) {
            $this->logger?->warning('JMonitor emptied its tables row by row, as the database refused TRUNCATE, which needs the DROP privilege on MySQL and MariaDB: the database keeps their room.');
        }
        $this->buffer?->discardPending();
        $this->usage = null;
    }

    public function reset(): void
    {
        $this->usage = null;
    }

    /** @return ?list<TableUsage> null when the database could not tell them */
    private function usage(): ?array
    {
        if ($this->usage === null && $this->tables !== null) {
            try {
                $this->usage = $this->tables->usage();
            } catch (\Throwable $e) {
                $this->logger?->error('JMonitor could not read the size of its tables: ' . $e->getMessage(), ['exception' => $e]);
                $this->usage = false;
            }
        }

        return \is_array($this->usage) ? $this->usage : null;
    }

    /** @param ?list<TableUsage> $usage */
    private static function bytes(?array $usage): string
    {
        $bytes = 0;

        foreach ($usage ?? [] as $table) {
            if ($table->bytes === null) {
                return Tile::NO_VALUE;
            }

            $bytes += $table->bytes;
        }

        return $usage === null ? Tile::NO_VALUE : Figures::bytes($bytes);
    }

    /** @param ?list<TableUsage> $usage */
    private static function rows(?array $usage): string
    {
        if ($usage === null) {
            return Tile::NO_VALUE;
        }

        $rows = array_sum(array_map(static fn(TableUsage $table): int => $table->rows, $usage));
        $estimated = array_filter($usage, static fn(TableUsage $table): bool => $table->estimated) !== [];

        return ($estimated ? '~' : '') . Format::number($rows);
    }

    /** @param list<TableUsage> $usage */
    private static function tablesTable(array $usage): Table
    {
        return new Table('tables', 'Tables', [
            new Column('table', 'Table', false),
            new Column('rows', self::ROWS),
            new Column('bytes', self::ON_DISK),
        ], array_map(static fn(TableUsage $table): Row => new Row($table->name, [
            'table' => new Cell($table->name, kind: 'code'),
            'rows' => new Cell(($table->estimated ? '~' : '') . Format::number($table->rows)),
            'bytes' => new Cell($table->bytes === null ? Tile::NO_VALUE : Figures::bytes($table->bytes)),
        ]), $usage), noun: 'table');
    }

    /** @return list<Figure> */
    private function bufferFigures(int $now): array
    {
        $pending = $this->buffer?->pendingBytes();
        $flushed = $this->lock?->lastFlush();
        $purged = $this->lock?->lastPurge();
        $failing = $this->failures?->failingSince();
        $path = $this->directory?->path();

        return [
            new Figure('Waiting to be stored', $pending === null ? Tile::NO_VALUE : Figures::bytes($pending)),
            new Figure('Last flush', $flushed === null ? Tile::NO_VALUE : Format::ago($flushed, $now)),
            ...($failing === null ? [] : [new Figure('Failing since', Format::ago($failing, $now), 'The flushes fail since then: the log of the application tells why.', new Mark('bad', 'Failing'))]),
            new Figure('Last purge', $purged === null ? Tile::NO_VALUE : Format::ago($purged, $now)),
            new Figure('Directory', $path ?? Tile::NO_VALUE, cut: true),
        ];
    }
}
