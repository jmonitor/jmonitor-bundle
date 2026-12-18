<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Fixtures\App\Embed;

use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\CardPart;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSort;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The blocks of the live stack in every state, the head, the checks and the box being read of a component in each of
 * theirs, tables with and without their line of title, a table without its count whose tags lead to other tables, the
 * stack and the cards of the Overview. Each request moves a counter kept in a file: the web server that answered
 * alternates with its parity.
 */
final class GalleryScreen implements BlockScreenInterface, ResetInterface
{
    private const LAST_BUCKET = 1_765_000_000;
    private const HOST = 'redis-primary-0.redis-headless.monitoring.svc.cluster.local:6379';
    private const INSTANCE = 'reporting_read_replica_with_a_name_of_sixty_four_characters_long';
    private const VERSION = 'PostgreSQL 17.2 (Debian 17.2-1.pgdg120+1) on x86_64-pc-linux';
    private const SETTING = 'performance_schema_max_statement_classes';
    private const LONG = 'A sentence long enough to wrap on a narrow screen, so that the layout shows how it breaks: the cache of compiled scripts is nearly full and new scripts are compiled on every request.';

    private ?int $requests = null;

    public function __construct(private readonly string $counterFile) {}

    public function id(): string
    {
        return 'gallery';
    }

    public function label(): string
    {
        return 'Gallery';
    }

    public function heading(): string
    {
        return 'Every block of the live stack in every state';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function blocks(ScreenRequest $request): array
    {
        $healthy = new Mark('ok', 'Healthy');

        return [
            Block::instances(new InstanceNav([
                new InstanceNavRow('Servers', [
                    new InstanceNavItem('default', 'gallery', ['connection' => 'default'], true, 'db-primary.internal:3306'),
                    new InstanceNavItem('analytics', 'gallery', ['connection' => 'analytics'], false, 'a-very-long-host-name-that-does-not-fit.internal.example:3306'),
                    new InstanceNavItem('legacy', 'gallery', ['connection' => 'legacy'], false, null, new Mark('warn', 'Unavailable')),
                ]),
                new InstanceNavRow('Databases', [
                    new InstanceNavItem('default', 'gallery', ['connection' => 'default'], true, 'shop', $healthy),
                    new InstanceNavItem('reporting_read_replica_with_a_long_name', 'gallery', ['connection' => 'reporting_read_replica_with_a_long_name'], false, 'reporting_warehouse_2026', new Mark('unknown', 'Not read yet')),
                ]),
            ])),
            Block::notice(new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused')),
            Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.')),
            Block::notice(new Notice('info', 'Some figures are still being read from ' . self::HOST)),
            Block::componentHead(new ComponentHead('mysql.default', 'MySQL · default', 'ok', 'MySQL 8.4.3', ['read 2 min ago'], readAt: 1800000000, address: 'db.internal:3306')),
            Block::componentHead(new ComponentHead('redis.cache', 'Redis · redis:6379', 'unknown', reading: true)),
            Block::componentHead(new ComponentHead('postgresql.' . self::INSTANCE, self::INSTANCE, 'warn', self::VERSION, readAt: 1800000000, address: self::HOST)),
            Block::componentChecks([
                new ComponentCheck('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'The application reaches this server through the same connection: when it cannot be reached from here, the application cannot use it either. Fix the cause given, then refresh.', substr(str_repeat('SQLSTATE[HY000][2002]php_network_getaddresses:getaddrinfo-failed/', 5), 0, 300), 'read 2 min ago'),
                new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Once full, OPcache caches no new script, and PHP compiles those on every request. Raise opcache.memory_consumption before it fills up.'),
                new ComponentCheck('php.opcache_hit_rate', 'Warning', 'warn', 'OPcache hit rate is 84.6 % since server start', 'Every miss compiles a script again. The cache may be too small for the application (opcache.memory_consumption, opcache.max_accelerated_files), or reset too often.'),
                new ComponentCheck('redis.hit_rate', 'Info', 'info', 'The hit rate is 61.2 % over the last 14 s', 'A lookup that finds no key leaves the application to compute or fetch the value again. A low rate is usual when the application checks for a key before writing it, or right after a restart. Otherwise, the keys may expire too soon, or be evicted for lack of memory.'),
            ]),
            Block::figureBoxes([FigureBox::beingRead('More figures')]),
            Block::table(new Table('gallery-routes', 'Routes', [
                new Column('route', 'Route', false),
                new Column('total', 'Total time'),
                new Column('split', 'Time split', false),
                new Column('problems', 'Problems', false),
            ], [
                new Row('checkout', ['route' => Cell::route('GET app_checkout'), 'total' => Cell::bar('1.8 s', 1.0), 'split' => Cell::split(['php' => 77.0, 'sql' => 10.0, 'http' => 57.0], '77 · 10 · 57 ms'), 'problems' => Cell::tags([new Tag('N+1', 'warn'), new Tag('3 × 5xx', 'bad')])]),
                new Row('login', ['route' => Cell::route('POST app_login'), 'total' => Cell::bar('640 ms', 0.36), 'split' => Cell::split(['php' => 120.0, 'sql' => 0.0, 'http' => 0.0], 'PHP only'), 'problems' => Cell::tags([])]),
                new Row('search', ['route' => Cell::route('GET app_search_with_a_route_name_long_enough_to_wrap'), 'total' => Cell::bar('12 ms', 0.007), 'split' => Cell::split(['php' => 3.0, 'sql' => 40.0, 'http' => 0.0], '3 · 40 ms, a text long enough to be cut'), 'problems' => Cell::tags([new Tag('slow', 'warn')])]),
                new Row('other', ['route' => new Cell('Other routes'), 'total' => Cell::bar('90 ms', 0.05), 'split' => Cell::split(['php' => 0.0, 'sql' => 0.0, 'http' => 0.0], '—'), 'problems' => Cell::tags([])], muted: true),
            ], 12, 'route')),
            Block::table(new Table('gallery-nested', 'Exceptions', [
                new Column('exception', 'Exception', false),
                new Column('count', 'Count'),
                new Column('last', 'Last seen'),
            ], [
                new Row('runtime', ['exception' => new Cell('RuntimeException', kind: 'code'), 'count' => new Cell('12'), 'last' => new Cell('2 min ago')]),
                new Row('runtime-checkout', ['exception' => Cell::route('GET app_checkout'), 'count' => new Cell('9'), 'last' => new Cell('2 min ago')], nested: true),
                new Row('runtime-import', ['exception' => new Cell('app:import', kind: 'code'), 'count' => new Cell('3'), 'last' => new Cell('1 h ago')], nested: true),
                new Row('logic', ['exception' => new Cell('LogicException', kind: 'code'), 'count' => new Cell('1'), 'last' => new Cell('40 min ago')]),
            ], noun: 'exception')),
            Block::table(new Table('gallery-slim', 'Routes without their line of title', [
                new Column('route', 'Route', false),
                new Column('requests', 'Requests', sort: 'requests'),
                new Column('p95', 'p95', definition: '95 % of the requests are faster.'),
                new Column('split', 'Where the average goes', false, legend: true),
                new Column('problems', 'Problems', false),
            ], [
                new Row('checkout', ['route' => Cell::route('POST app_checkout'), 'requests' => new Cell('52'), 'p95' => new Cell('224 ms'), 'split' => Cell::split(['php' => 34.0, 'sql' => 56.0, 'http' => 0.0], 'SQL 56 ms'), 'problems' => Cell::tags([new Tag('12 × 5xx', 'bad', 'gallery'), new Tag('N+1', 'warn', 'missing')])]),
                new Row('search', ['route' => Cell::route('GET app_search'), 'requests' => new Cell('68'), 'p95' => new Cell('1.1 s', 'warn'), 'split' => Cell::split(['php' => 78.0, 'sql' => 10.0, 'http' => 98.0], 'HTTP 98 ms'), 'problems' => Cell::tags([new Tag('4 slow', 'warn')])]),
                new Row('unmatched', ['route' => Cell::route('GET (unmatched)', definition: 'Requests that matched no route.'), 'requests' => new Cell('590'), 'p95' => new Cell('25 ms'), 'split' => Cell::split(['php' => 9.0, 'sql' => 0.0, 'http' => 0.0], ''), 'problems' => Cell::tags([])]),
            ], 3, 'route', titled: false)),
            Block::table(new Table('gallery-repeated', 'Repeated queries without their count', [
                new Column('query', 'Query', false),
                new Column('calls', 'Calls'),
                new Column('problems', 'Problems', false),
            ], [
                new Row('food', ['query' => new Cell('SELECT f.id, f.name FROM food f WHERE f.id = ?', kind: 'sql'), 'calls' => new Cell('14'), 'problems' => Cell::tags([new Tag('Routes', 'warn', table: 'gallery-routes'), new Tag('Missing table', 'warn', table: 'gallery-missing')])]),
                new Row('consumption', ['query' => new Cell('SELECT c.id FROM consumption c WHERE c.user_id = ?', kind: 'sql'), 'calls' => new Cell('3'), 'problems' => Cell::tags([new Tag('3 failed', 'bad', 'gallery-composed', 'failing')])]),
            ], 2, 'query', 'queries')),
            Block::table(new Table('gallery-aged', 'Slowest queries, read a while ago', [
                new Column('query', 'Query', false),
                new Column('average', 'Average'),
            ], [
                new Row('orders', ['query' => new Cell('SELECT o.id, o.total FROM orders o WHERE o.created_at > ?', kind: 'sql'), 'average' => new Cell('312 ms')]),
            ], noun: 'query', pluralNoun: 'queries', hint: 'the slowest on average since the server started', age: new BoxAge('read 12 min ago', 'warn', 'Could not be read again: Access denied. (next try in 30 s)'))),
            Block::stack(new StackGlance(
                new ServerCard('warn', [
                    new Gauge('CPU', '7 %', 7.0, 'ok', 'Healthy', '4 cores', 'The load over 1 minute, against the CPU cores'),
                    new Gauge('Memory', '91.4 %', 91.4, 'warn', 'Warning', '14.6 GB / 16 GB'),
                    new Gauge('Disk', '11.6 %', 11.6, 'info', detail: '117 GB / 1,007 GB'),
                ], readAt: 1_800_000_000),
                [
                    new ComponentPill('pill-php', 'PHP', 'ok', '8.5.13', '2 info checks', path: 'gallery', info: true),
                    new ComponentPill('pill-symfony', 'Symfony', 'bad', '8.1.11', '5 packages have known vulnerabilities', path: 'gallery'),
                    new ComponentPill('pill-mysql', 'MySQL', 'warn', hint: '91 % of the connections are used', path: 'gallery', query: ['connection' => 'default']),
                    new ComponentPill('pill-postgresql', 'PostgreSQL', 'unknown', reading: true, path: 'gallery'),
                    new ComponentPill('pill-redis', 'Redis', 'unknown', self::VERSION, 'Redis could not be read', path: 'gallery'),
                    new ComponentPill('pill-memcached', 'Memcached', 'ok', '1.6.38'),
                ],
                new Notice('warn', 'The live stack needs a working cache', self::LONG),
                '2 more connections',
                ($this->requests() % 2 === 1 ? 'web-1.' : 'web-2.') . self::HOST,
                [new AbsentComponent('nginx', 'Nginx', 'Nginx is not serving this page.'), new AbsentComponent('apache', 'Apache', self::LONG)],
            )),
            Block::digests([
                new Digest('gallery', 'Requests', 'bad', [[new DigestFigure('Requests', '2,244', series: new Series([0, 0, 4, 9, 3, 12, 8, 15, 6, 11], self::LAST_BUCKET, 60))]], table: self::cardTable([
                    [Cell::route('GET app_boom'), '35', '12 ms', Cell::tags([new Tag('35 × 5xx', 'bad'), new Tag('2 slow', 'warn')])],
                    [Cell::route('POST app_' . self::SETTING . '_' . self::SETTING), '1,204', '50 ms', Cell::tags([new Tag('N+1', 'warn')])],
                    [Cell::route('GET (unmatched)', definition: 'Requests that matched no route.'), '8', '12 ms', Cell::tags([])],
                ], 'routes')),
                new Digest('queries', 'Queries', 'warn', [[new DigestFigure('Queries', '1,612', series: new Series([3, 5, 2, 8, 6, 9, 4, 7, 5, 8], self::LAST_BUCKET, 60))]], table: self::cardTable([
                    [new Cell('SELECT o.id, o.total, o.created_at, c.name FROM orders o INNER JOIN customers c ON c.id = o.customer_id WHERE o.created_at > ? ORDER BY o.created_at DESC', kind: 'sql'), '1,612', '22 ms', Cell::tags([new Tag('1,204 slow', 'warn')])],
                    [new Cell('(query text unavailable)', 'zero'), '5', '<1 ms', Cell::tags([])],
                ])),
                new Digest('missing', 'Exceptions', 'ok', [[new DigestFigure('Exceptions', '0', 'Errors your code did not recover from.', new Series(array_fill(0, 10, 0), self::LAST_BUCKET, 60))]], empty: true, none: 'No exception'),
                new Digest('users', 'Users', 'bad', [], table: $users = self::cardTable([
                    [Cell::user(self::INSTANCE . '@' . self::HOST), '35', '12 ms', Cell::tags([new Tag('35 × 5xx', 'bad')])],
                    [Cell::user('admin'), '291', '12 ms', Cell::tags([])],
                ], 'users'), far: '2 users', face: self::face(DigestFace::AVATARS, $users, optional: true)),
                new Digest('cache', 'Cache', 'warn', [], table: $pools = DigestTable::of(
                    [new Column('pool', 'Pool', false), new Column('reads', 'Reads', sort: 'reads'), new Column('rate', 'Hit rate', sort: 'rate', definition: 'Reads answered by the cache.')],
                    [
                        new Row('1', ['pool' => new Cell('cache.app', kind: 'code'), 'reads' => new Cell('320'), 'rate' => Cell::bar('31 %', .31, 'warn', 'Low hit rate')]),
                        new Row('2', ['pool' => new Cell('cache.doctrine.orm.default.result', kind: 'code'), 'reads' => new Cell('96'), 'rate' => Cell::bar('72 %', .72)]),
                    ],
                    [new Row('3', ['pool' => new Cell('Other pools'), 'reads' => new Cell('16'), 'rate' => Cell::bar('81 %', .81)], muted: true)],
                    new CardSort('reads'),
                    noun: 'pools',
                ), far: '3 pools', face: self::face(DigestFace::GAUGES, $pools, 'pool', 'rate')),
                new Digest('background', 'Background', 'bad', [], parts: [
                    new CardPart('background-tasks', 'Scheduled tasks', self::face(DigestFace::NEXT, $tasks = DigestTable::of(
                        [new Column('name', 'Scheduled tasks', false), new Column('next', 'Next run', sort: 'next', ascending: true), new Column('last', 'Last run', sort: 'last'), new Column('problems', 'Problems', false, 'problems')],
                        [
                            new Row('1', ['name' => new Cell('app:reports:send-daily --' . self::SETTING, kind: 'code'), 'next' => Cell::when(self::LAST_BUCKET + 36000, self::LAST_BUCKET), 'last' => new Cell('14 h ago'), 'problems' => Cell::tags([])]),
                            new Row('2', ['name' => new Cell('app:ended', kind: 'code'), 'next' => new Cell('—', 'zero'), 'last' => new Cell('2 d ago'), 'problems' => Cell::tags([new Tag('1 failed', 'bad')])]),
                        ],
                        [],
                        new CardSort('next', 'asc'),
                        followed: false,
                    ), 'name', 'next'), $tasks, '2 tasks'),
                    new CardPart('background-messages', 'Messages', self::face(DigestFace::LINES, $messages = self::cardTable([
                        [new Cell('App\\Message\\' . self::SETTING . '\\SendInvoice', kind: 'code'), '40', '1.2 s', Cell::tags([new Tag('3 failed', 'bad')])],
                    ])), $messages),
                    new CardPart('background-commands', 'Commands', new DigestFace(DigestFace::LINES)),
                ]),
            ]),
        ];
    }

    /** @param list<array{Cell, string, string, Cell}> $rows */
    private static function cardTable(array $rows, ?string $noun = null): ?DigestTable
    {
        return DigestTable::of(
            [new Column('name', 'Name', false), new Column('runs', 'Runs', sort: 'runs'), new Column('avg', 'Avg', sort: 'avg'), new Column('problems', 'Problems', false, 'problems')],
            array_map(static fn(array $row): Row => new Row($row[0]->text, ['name' => $row[0], 'runs' => new Cell($row[1]), 'avg' => new Cell($row[2]), 'problems' => $row[3]]), $rows),
            [],
            new CardSort('problems'),
            'runs',
            $noun,
        );
    }

    /** @param DigestFace::* $kind */
    private static function face(string $kind, ?DigestTable $table, string $name = 'name', string $value = 'runs', bool $optional = false): DigestFace
    {
        return new DigestFace($kind, array_map(static fn(Row $row): FaceItem => FaceItem::of($row, $name, $value), $table->rows ?? []), optional: $optional);
    }

    public function reset(): void
    {
        $this->requests = null;
    }

    private function requests(): int
    {
        if ($this->requests === null) {
            $this->requests = (is_file($this->counterFile) ? (int) file_get_contents($this->counterFile) : 0) + 1;
            file_put_contents($this->counterFile, (string) $this->requests);
        }

        return $this->requests;
    }
}
