<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Recording\Sql;

use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Recording\Sql\LabelStore;
use Jmonitor\JmonitorBundle\Recording\Sql\QueryDigest;
use Jmonitor\JmonitorBundle\Recording\Sql\QueryDigester;
use Jmonitor\JmonitorBundle\Recording\Sql\SqlDialect;
use Jmonitor\JmonitorBundle\Recording\Sql\SqlNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class QueryDigesterTest extends TestCase
{
    private string $dir;
    private BufferDirectory $directory;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/jmonitor-digest-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->directory = new BufferDirectory($this->dir, 'app');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testTheSameQueryWithDifferentValuesIsOneChild(): void
    {
        $texts = [];
        for ($i = 1; $i <= 12; ++$i) {
            $texts['SELECT * FROM items WHERE id = ' . $i] = [1, 2.0, 2.0, 0];
        }

        $digest = $this->digester()->digest(self::raw($texts), 1000.5);
        $id = SqlNormalizer::id('SELECT * FROM items WHERE id = ?');

        static::assertSame([12, 24.0], self::totals($digest));
        static::assertSame([[Entry::TYPE_QUERY, $id], [Entry::TYPE_NPLUS1, $id]], self::keys($digest));
        [$query, $nPlusOne] = $digest->children;
        static::assertSame(1000.5, $query->startedAt);
        static::assertSame(24.0, $query->durationMs);
        static::assertSame(['n' => 12, 'm' => 2.0], $query->attributes);
        static::assertSame(1000.5, $nPlusOne->startedAt);
        static::assertSame(24.0, $nPlusOne->durationMs);
        static::assertSame(['n' => 12], $nPlusOne->attributes);
        static::assertSame('SELECT * FROM items WHERE id = ?', (new LabelStore($this->directory))->read($id));
    }

    public function testWritesAreNeverAnNPlusOne(): void
    {
        $texts = [];
        for ($i = 1; $i <= 12; ++$i) {
            $texts['INSERT INTO items (id) VALUES (' . $i . ')'] = [1, 1.0, 1.0, 0];
        }

        $digest = $this->digester()->digest(self::raw($texts), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id('INSERT INTO items (id) VALUES (?)')]], self::keys($digest));
        static::assertSame(12, $digest->children[0]->attributes['n']);
    }

    public function testTheQueriesAreCountedByStatement(): void
    {
        $digest = $this->digester()->digest(self::raw([
            'SELECT * FROM items WHERE id = 1' => [2, 3.0, 2.0, 0],
            'SELECT * FROM items WHERE id = 2' => [1, 1.5, 1.5, 0],
            'WITH recent AS (SELECT * FROM items) SELECT * FROM recent' => [1, 0.25, 0.25, 0],
            'INSERT INTO items (id) VALUES (3)' => [4, 8.0, 2.0, 0],
            'update items SET name = 4' => [1, 1.0, 1.0, 0],
            'DELETE FROM items' => [1, 1.0, 1.0, 0],
            'TRUNCATE TABLE items' => [5, 5.0, 1.0, 0],
            'WITH old AS (DELETE FROM items RETURNING id) SELECT * FROM old' => [1, 1.0, 1.0, 0],
        ]), 1000.5);

        static::assertSame(['select' => 4, 'insert' => 4, 'update' => 1, 'delete' => 1], $digest->statements);
        static::assertSame(16, self::totals($digest)[0]);
    }

    public function testAQueryThatIsNotReadIsCountedUnderNoStatement(): void
    {
        $unread = $this->digester()->digest([SqlDialect::Unknown->value => ['SELECT 1' => [3, 3.0, 1.0, 0]]], 1000.0);
        $unlabelled = (new QueryDigester(new LabelStore($this->directory), maxNewLabels: 0))->digest(self::raw(['SELECT 1' => [3, 3.0, 1.0, 0]]), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($unread));
        static::assertSame([], $unread->statements);
        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($unlabelled));
        static::assertSame([], $unlabelled->statements);
    }

    public function testBelowTheThresholdThereIsNoNPlusOne(): void
    {
        $digest = $this->digester()->digest(self::raw(['SELECT * FROM items WHERE id = ?' => [9, 9.0, 1.0, 0]]), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id('SELECT * FROM items WHERE id = ?')]], self::keys($digest));
    }

    public function testNewLabelsAreLimitedPerUnit(): void
    {
        $texts = [];
        for ($i = 1; $i <= 25; ++$i) {
            $texts['SELECT * FROM table_' . $i] = [1, 1.5, 1.5, 0];
        }

        $digest = $this->digester()->digest(self::raw($texts), 1000.0);

        static::assertCount(20, $this->labelFiles());
        static::assertCount(21, $digest->children);
        $other = $digest->children[20];
        static::assertSame(Entry::TYPE_QUERY, $other->type);
        static::assertSame(QueryDigester::OTHER, $other->key);
        static::assertSame(['n' => 5, 'm' => 1.5], $other->attributes);
        static::assertSame(7.5, $other->durationMs);
        static::assertSame([25, 37.5], self::totals($digest));
    }

    public function testAKnownLabelIsNotRewritten(): void
    {
        $raw = self::raw(['SELECT * FROM items WHERE id = 1' => [1, 1.0, 1.0, 0]]);
        $this->digester()->digest($raw, 1000.0);
        $file = $this->labelFiles()[0];
        touch($file, 5000);

        $digester = $this->digester();
        $digester->digest($raw, 1000.0);
        $digester->digest(self::raw(['SELECT * FROM items WHERE id = 2' => [1, 1.0, 1.0, 0]]), 2000.0);

        clearstatcache();
        static::assertSame(5000, filemtime($file));
        static::assertCount(1, $this->labelFiles());
    }

    public function testAKnownQueryIsTakenFromMemory(): void
    {
        $digester = $this->digester();
        $raw = self::raw(['SELECT * FROM items WHERE id = 1' => [1, 1.0, 1.0, 0]]);
        $digester->digest($raw, 1000.0);
        (new Filesystem())->remove($this->labelFiles());

        $digester->digest($raw, 1599.0);

        static::assertSame([], $this->labelFiles());

        $digest = $digester->digest($raw, 1600.0);

        static::assertCount(1, $this->labelFiles());
        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id('SELECT * FROM items WHERE id = ?')]], self::keys($digest));
    }

    public function testAFullStoreFoldsUnknownQueriesIntoOther(): void
    {
        $labels = new LabelStore($this->directory, 1);
        $known = 'SELECT * FROM known';
        $labels->write(SqlNormalizer::id($known), $known);
        $labels->prune([SqlNormalizer::id($known)], time());

        $digest = (new QueryDigester($labels))->digest(self::raw([
            $known => [2, 4.0, 3.0, 0],
            'SELECT * FROM unknown' => [12, 6.0, 1.0, 0],
        ]), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id($known)], [Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertSame(['n' => 12, 'm' => 1.0], $digest->children[1]->attributes);
        static::assertSame([14, 10.0], self::totals($digest));
        static::assertCount(1, $this->labelFiles());
    }

    public function testTheOtherKeyOfTheRecorderIsNotNormalized(): void
    {
        $digester = $this->digester();
        $digest = $digester->digest(
            self::raw(['SELECT 1' => [1, 1.0, 1.0, 0]]) + self::raw([QueryDigester::OTHER => [30, 30.0, 4.0, 1]], SqlDialect::Unknown),
            1000.0,
        );

        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id('SELECT ?')], [Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertSame(['n' => 30, 'm' => 4.0, 'sl' => 1], $digest->children[1]->attributes);
        static::assertSame([31, 31.0], self::totals($digest));
        static::assertCount(1, self::cached($digester));
    }

    public function testNothingOfTheUnknownDialectIsRead(): void
    {
        foreach ([SqlDialect::MySql, SqlDialect::PostgreSql, SqlDialect::Sqlite] as $dialect) {
            static::assertSame('SELECT ?', SqlNormalizer::normalize('SELECT 1', $dialect));
        }
        $digester = $this->digester();
        $raw = self::raw(['SELECT 1' => [2, 3.0, 2.0, 0]], SqlDialect::Unknown);

        foreach ([1000.0, 1001.0] as $startedAt) {
            $digest = $digester->digest($raw, $startedAt);

            static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
            static::assertSame(['n' => 2, 'm' => 2.0], $digest->children[0]->attributes);
            static::assertSame([], self::cached($digester));
            static::assertSame([], $this->labelFiles());
        }
    }

    public function testATextThatLooksLikeANumberIsRead(): void
    {
        $digest = $this->digester()->digest(self::raw(['1' => [1, 1.0, 1.0, 0]]), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id((string) SqlNormalizer::normalize('1', SqlDialect::Sqlite))]], self::keys($digest));
    }

    public function testSlowExecutionsAreCarried(): void
    {
        $digest = $this->digester()->digest(self::raw(['UPDATE t SET a = 1' => [3, 400.0, 250.0, 2]]), 1000.0);

        static::assertSame(['n' => 3, 'm' => 250.0, 'sl' => 2], $digest->children[0]->attributes);
        static::assertSame(400.0, $digest->children[0]->durationMs);
    }

    public function testMergedTextsKeepTheirLargestMaximum(): void
    {
        $digest = $this->digester()->digest(self::raw([
            'SELECT * FROM t WHERE id = 1' => [2, 5.0, 4.0, 0],
            'SELECT * FROM t WHERE id = 2' => [1, 9.0, 9.0, 1],
        ]), 1000.0);

        static::assertSame(['n' => 3, 'm' => 9.0, 'sl' => 1], $digest->children[0]->attributes);
        static::assertSame(14.0, $digest->children[0]->durationMs);
    }

    public function testAQueryThatCannotBeNormalizedIsFoldedIntoOtherAndNeverWritten(): void
    {
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $digest = $this->digester()->digest(self::raw(["SELECT * FROM t WHERE a = 'secret' AND b = 2" => [1, 1.0, 1.0, 0]]), 1000.0);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertSame([], $this->labelFiles());
    }

    public function testAValueThatCannotBeDelimitedIsFoldedIntoOtherAndNeverWritten(): void
    {
        $digest = $this->digester()->digest(
            self::raw([
                'SELECT * FROM t WHERE a = "it\\"s" AND b = "secret"' => [1, 1.0, 1.0, 0],
                'INSERT INTO t VALUES ("it\\"s (", "secret")' => [1, 1.0, 1.0, 0],
                "SELECT 'it\\'s secret'" => [1, 1.0, 1.0, 0],
            ])
            + self::raw(["SELECT 'a\\' /* ' */ , 'secret'" => [1, 1.0, 1.0, 0]], SqlDialect::MySql)
            + self::raw(['SELECT $$secret' => [1, 1.0, 1.0, 0]], SqlDialect::PostgreSql),
            1000.0,
        );

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertSame(['n' => 5, 'm' => 1.0], $digest->children[0]->attributes);
        static::assertSame([], $this->labelFiles());
    }

    public function testAValueThatCannotBeDelimitedStaysInOtherOnTheNextDigest(): void
    {
        $digester = $this->digester();
        $raw = self::raw(['SELECT $$secret' => [1, 1.0, 1.0, 0]], SqlDialect::PostgreSql);

        $first = $digester->digest($raw, 1000.0);
        $second = $digester->digest($raw, 1001.0);

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($first));
        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($second));
        static::assertSame([], $this->labelFiles());
    }

    public function testATextThatCouldNotBeNormalizedIsNotReadAgain(): void
    {
        $digester = $this->digester();
        $raw = self::raw(["SELECT * FROM t WHERE a = 'secret' AND b = 2" => [1, 1.0, 1.0, 0]]);
        $limit = \ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $digester->digest($raw, 1000.0);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
        $digest = $digester->digest($raw, 1001.0);

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertSame([], $this->labelFiles());
    }

    public function testTheCacheNeverServesOneDialectForAnother(): void
    {
        $digester = $this->digester();

        $mysql = $digester->digest(self::raw(['SELECT "a"' => [1, 1.0, 1.0, 0]], SqlDialect::MySql), 1000.0);
        $postgresql = $digester->digest(self::raw(['SELECT "a"' => [1, 1.0, 1.0, 0]], SqlDialect::PostgreSql), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id('SELECT ?')]], self::keys($mysql));
        static::assertSame([[Entry::TYPE_QUERY, SqlNormalizer::id('SELECT "a"')]], self::keys($postgresql));
    }

    public function testACommentThatCannotBeDelimitedIsFoldedIntoOtherAndNeverWritten(): void
    {
        $mysql = "SELECT 1 /*!50000 , 'secret' */";
        $postgresql = "SELECT 1 /* /* */ 'secret'";
        static::assertNotNull(SqlNormalizer::normalize($mysql, SqlDialect::Sqlite));
        static::assertNotNull(SqlNormalizer::normalize($postgresql, SqlDialect::Sqlite));

        $digest = $this->digester()->digest(
            self::raw([$mysql => [1, 1.0, 1.0, 0]], SqlDialect::MySql) + self::raw([$postgresql => [1, 1.0, 1.0, 0]], SqlDialect::PostgreSql),
            1000.0,
        );

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertSame(['n' => 2, 'm' => 1.0], $digest->children[0]->attributes);
        static::assertSame([], $this->labelFiles());
    }

    public function testAnUnusableDirectoryFoldsEverythingIntoOther(): void
    {
        touch($this->dir . '/file');
        $digester = new QueryDigester(new LabelStore(new BufferDirectory($this->dir . '/file', 'app')));

        $digest = $digester->digest(self::raw(['SELECT 1' => [1, 1.0, 1.0, 0]]), 1000.0);

        static::assertSame([[Entry::TYPE_QUERY, QueryDigester::OTHER]], self::keys($digest));
        static::assertInstanceOf(QueryDigest::class, $digest);
    }

    /**
     * @param array<string, array{int, float, float, int}> $texts
     *
     * @return array<string, array<string, array{int, float, float, int}>>
     */
    private static function raw(array $texts, SqlDialect $dialect = SqlDialect::Sqlite): array
    {
        return [$dialect->value => $texts];
    }

    /**
     * @return array<string, mixed>
     */
    private static function cached(QueryDigester $digester): array
    {
        /** @var array<string, mixed> */
        return (new \ReflectionProperty(QueryDigester::class, 'known'))->getValue($digester);
    }

    private function digester(): QueryDigester
    {
        return new QueryDigester(new LabelStore($this->directory));
    }

    /**
     * @return list<string>
     */
    private function labelFiles(): array
    {
        return glob($this->directory->path() . '/labels/*') ?: [];
    }

    /**
     * @return array{int, float} executions and total milliseconds over the query children
     */
    private static function totals(QueryDigest $digest): array
    {
        $count = 0;
        $totalMs = 0.0;
        foreach ($digest->children as $child) {
            if ($child->type === Entry::TYPE_QUERY) {
                $count += (int) $child->attributes['n'];
                $totalMs += $child->durationMs;
            }
        }

        return [$count, $totalMs];
    }

    /**
     * @return list<array{string, string}>
     */
    private static function keys(QueryDigest $digest): array
    {
        return array_map(static fn(Entry $child): array => [$child->type, $child->key], $digest->children);
    }
}
