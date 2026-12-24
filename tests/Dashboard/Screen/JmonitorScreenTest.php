<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\Release\Releases;
use Jmonitor\JmonitorBundle\Dashboard\Screen\JmonitorScreen;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BlockState;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\StorageTablesInterface;
use Jmonitor\JmonitorBundle\Storage\TableUsage;
use Jmonitor\JmonitorBundle\Tests\Fixtures\Release\FakeReleaseSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Clock\MockClock;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Flush\FlushFailures;
use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Buffer\FileBuffer;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\HotKeys;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Recording\Sql\LabelStore;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class JmonitorScreenTest extends TestCase
{
    private const NOW = 1800000000;

    public function testTheScreenNeedsTheTablesOfTheStorage(): void
    {
        $screen = self::screen(new FakeTables([]));

        static::assertSame(['jmonitor', 'JMonitor', true, ['delete' => 'Delete all data']], [$screen->id(), $screen->label(), $screen->isAvailable(), $screen->actions()]);

        $without = new JmonitorScreen(null, self::versions());

        static::assertFalse($without->isAvailable());
        static::assertSame([], $without->actions());
        static::assertNull($without->confirmation('delete'));
    }

    public function testTheModalOpensOnTheRoomAndTheRowsOfItsTables(): void
    {
        $tables = new FakeTables([new TableUsage('jmonitor_aggregates', 31402, true, 4_194_304), new TableUsage('jmonitor_keys', 468, false, 81_920)]);

        static::assertSame(['On disk' => "4.1\u{a0}MB", 'Rows' => '~31,870'], self::totals(self::screen($tables)));
    }

    public function testExactRowsHaveNoTildeAndAnUnknownRoomHasNoValue(): void
    {
        $tables = new FakeTables([new TableUsage('jmonitor_aggregates', 30, false, null), new TableUsage('jmonitor_keys', 31, false, 8192)]);
        $screen = self::screen($tables);

        static::assertSame(['On disk' => Tile::NO_VALUE, 'Rows' => '61'], self::totals($screen));
        static::assertSame(
            [['jmonitor_aggregates', '30', Tile::NO_VALUE], ['jmonitor_keys', '31', "8\u{a0}KB"]],
            array_map(static fn(Row $row): array => array_map(static fn(Cell $cell): string => $cell->text, array_values($row->cells)), self::table($screen)->rows),
        );
    }

    public function testATableThatCannotBeReadIsLoggedOnceAndTheFiguresHaveNoValue(): void
    {
        $logger = self::logger();
        $screen = new JmonitorScreen(new FakeTables(new \RuntimeException('Access denied')), self::versions(), logger: $logger);

        static::assertSame(['On disk' => Tile::NO_VALUE, 'Rows' => Tile::NO_VALUE], self::totals($screen));
        $blocks = $screen->blocks(new ScreenRequest(self::NOW));

        static::assertSame([Block::TABLE, BlockState::Error], [$blocks[1]->type, $blocks[1]->state]);
        static::assertSame(['JMonitor could not read the size of its tables: Access denied'], $logger->errors);
    }

    public function testTheModalHoldsTheTablesTheBufferAndTheVersions(): void
    {
        $blocks = self::screen(new FakeTables([new TableUsage('jmonitor_aggregates', 30, false, 8192)]))->blocks(new ScreenRequest(self::NOW));

        static::assertSame([Block::TILES, Block::TABLE, Block::DETAIL_ROW, Block::DETAIL_ROW], array_map(static fn(Block $block): string => $block->type, $blocks));
        $cards = array_map(static function (Block $block): array {
            \assert($block->content instanceof DetailRow && $block->content->items[0] instanceof DetailCard);

            return [$block->content->items[0]->key, $block->content->items[0]->aside];
        }, \array_slice($blocks, 2));
        static::assertSame([['buffer', false], ['versions', false]], $cards);
    }

    public function testTheConfirmationSaysWhetherTheRoomIsFreed(): void
    {
        $usage = [new TableUsage('jmonitor_aggregates', 30, true, 4_194_304), new TableUsage('jmonitor_keys', 31, true, 81_920)];

        static::assertSame(
            "The metrics recorded so far are lost, and the 4\u{a0}MB they take on disk are freed.",
            self::screen(new FakeTables($usage))->confirmation('delete')?->text,
        );
        static::assertSame(
            'The metrics recorded so far are lost, and the room they take on disk is freed.',
            self::screen(new FakeTables([new TableUsage('jmonitor_aggregates', 30, false, null)]))->confirmation('delete')?->text,
        );
        static::assertSame(
            'The metrics recorded so far are lost. The database keeps the room they take on disk.',
            self::screen(new FakeTables($usage, frees: false))->confirmation('delete')?->text,
        );
        static::assertNull(self::screen(new FakeTables($usage))->confirmation('refresh'));
    }

    public function testATableThatCannotBeReadAsksTheDatabaseNothingMoreForTheConfirmation(): void
    {
        $tables = new FakeTables(new \RuntimeException('Connection refused'));
        $screen = self::screen($tables);
        $screen->blocks(new ScreenRequest(self::NOW));

        static::assertSame('The metrics recorded so far are lost.', $screen->confirmation('delete')?->text);
        static::assertSame(0, $tables->asked);
    }

    public function testDeletingClearsTheTablesAndReadsTheirSizeAgain(): void
    {
        $tables = new FakeTables([new TableUsage('jmonitor_aggregates', 30, false, 8192)]);
        $screen = self::screen($tables);
        self::totals($screen);

        $screen->run('refresh');

        static::assertSame(0, $tables->cleared);

        $screen->run('delete');

        static::assertSame(1, $tables->cleared);
        static::assertSame('0', self::totals($screen)['Rows']);
    }

    public function testDeletingAlsoEmptiesWhatTheBufferDirectoryKeepsOfTheData(): void
    {
        $dir = sys_get_temp_dir() . '/jmonitor-screen-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $directory = new BufferDirectory($dir, 'app');
        $clock = new MockClock('@' . self::NOW);
        $buffer = new FileBuffer($directory, 10, $clock);
        $buffer->append(new Entry(Entry::TYPE_REQUEST, 'GET app_home', (float) self::NOW, 1.0));
        $hotKeys = new HotKeys($directory, $clock);
        $hotKeys->select(Family::User, ['alice@example.com' => 1.0], 200);
        $hotKeys->commit();
        $labels = new LabelStore($directory);
        $labels->write('0123456789abcdef', 'SELECT * FROM customer WHERE email = ?');

        try {
            (new JmonitorScreen(new FakeTables([]), self::versions(), $buffer, hotKeys: $hotKeys, labels: $labels))->run('delete');

            static::assertSame([], glob($directory->path() . '/*.ndjson'));
            static::assertFileDoesNotExist($directory->path() . '/hot-keys.json');
            static::assertSame(['.', '..'], scandir($directory->path() . '/labels'));
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    public function testADeletionRowByRowWhereTheRoomWasPromisedIsLogged(): void
    {
        $logger = self::logger();
        $usage = [new TableUsage('jmonitor_aggregates', 30, true, 8192)];

        (new JmonitorScreen(new FakeTables($usage, truncates: false), self::versions(), logger: $logger))->run('delete');
        (new JmonitorScreen(new FakeTables($usage, frees: false, truncates: false), self::versions(), logger: $logger))->run('delete');

        static::assertSame(['JMonitor emptied its tables row by row, as the database refused TRUNCATE, which needs the DROP privilege on MySQL and MariaDB: the database keeps their room.'], $logger->errors);
    }

    public function testTheBufferSaysSinceWhenTheFlushFails(): void
    {
        $dir = sys_get_temp_dir() . '/jmonitor-screen-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $directory = new BufferDirectory($dir, 'app');
        $failures = new FlushFailures($directory, new MockClock('@' . (self::NOW - 600)));
        $screen = new JmonitorScreen(new FakeTables([]), self::versions(), directory: $directory, failures: $failures);
        $figures = static fn(): array => array_map(static fn(Figure $figure): string => $figure->label, self::buffer($screen)->figures);

        try {
            static::assertSame(['Waiting to be stored', 'Last flush', 'Last purge', 'Directory'], $figures());

            $failures->failed(new \RuntimeException('database down'));

            static::assertSame(['Waiting to be stored', 'Last flush', 'Failing since', 'Last purge', 'Directory'], $figures());
            static::assertSame(['10 min ago', 'bad'], [self::buffer($screen)->figures[2]->value, self::buffer($screen)->figures[2]->mark?->tone]);
        } finally {
            (new Filesystem())->remove($dir);
        }
    }

    private static function screen(StorageTablesInterface $tables): JmonitorScreen
    {
        return new JmonitorScreen($tables, self::versions());
    }

    /** @return AbstractLogger&object{errors: list<string>} */
    private static function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->errors[] = (string) $message;
            }
        };
    }

    private static function buffer(JmonitorScreen $screen): FigureList
    {
        $row = $screen->blocks(new ScreenRequest(self::NOW))[2]->content;
        \assert($row instanceof DetailRow && $row->items[0] instanceof DetailCard);
        $list = $row->items[0]->zones[0]->parts[0];
        \assert($list instanceof FigureList);

        return $list;
    }

    private static function versions(): PackageVersions
    {
        return new PackageVersions(new Releases(new ArrayAdapter(), new FakeReleaseSource()), installed: ['jmonitor/jmonitor-bundle' => 'v3.0.0', 'jmonitor/collector' => 'v2.6.0']);
    }

    /** @return array<string, string> */
    private static function totals(JmonitorScreen $screen): array
    {
        /** @var list<Tile> $tiles */
        $tiles = $screen->blocks(new ScreenRequest(self::NOW))[0]->content;

        return array_column($tiles, 'value', 'label');
    }

    private static function table(JmonitorScreen $screen): Table
    {
        $table = $screen->blocks(new ScreenRequest(self::NOW))[1]->content;
        \assert($table instanceof Table);

        return $table;
    }
}

final class FakeTables implements StorageTablesInterface
{
    public int $cleared = 0;
    public int $asked = 0;

    /** @param list<TableUsage>|\Throwable $usage */
    public function __construct(
        private array|\Throwable $usage,
        private readonly bool $frees = true,
        private readonly bool $truncates = true,
    ) {}

    public function usage(): array
    {
        if ($this->usage instanceof \Throwable) {
            throw $this->usage;
        }

        return $this->usage;
    }

    public function freesSpace(): bool
    {
        ++$this->asked;

        return $this->frees;
    }

    public function clear(): bool
    {
        ++$this->cleared;
        $this->usage = $this->usage instanceof \Throwable ? $this->usage : array_map(static fn(TableUsage $table): TableUsage => new TableUsage($table->name, 0, $table->estimated, $table->bytes), $this->usage);

        return $this->truncates;
    }
}
