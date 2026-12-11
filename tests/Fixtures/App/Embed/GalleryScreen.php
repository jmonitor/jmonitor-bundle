<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Fixtures\App\Embed;

use Jmonitor\JmonitorBundle\Dashboard\BlockScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\NavBadge;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentComponent;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Cards;
use Jmonitor\JmonitorBundle\Dashboard\View\CardSetting;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCheck;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentHead;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTile;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentTiles;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNav;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\InstanceNavRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNav;
use Jmonitor\JmonitorBundle\Dashboard\View\SubNavItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\Vital;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The blocks of the live stack in every state, the tiles of the components in each of theirs, the head, the checks and the boxes of figures of a
 * component in each of theirs, a title, tiles, a row of tiles without a curve, a tally in each state and a table without its line of title, a
 * table without its count whose tags lead to other tables, then the web server that answered, and cards of rows, of settings and of versions
 * in two columns. Each request
 * moves a counter kept in a file: the badge shows it, and its tone and the web server named by the second navigation
 * alternate with its parity.
 */
final class GalleryScreen implements BlockScreenInterface, ResetInterface
{
    private const HOST = 'redis-primary-0.redis-headless.monitoring.svc.cluster.local:6379';
    private const INSTANCE = 'reporting_read_replica_with_a_name_of_sixty_four_characters_long';
    private const VERSION = 'PostgreSQL 17.2 (Debian 17.2-1.pgdg120+1) on x86_64-pc-linux';
    private const SETTING = 'performance_schema_max_statement_classes';
    private const RECENT = 'over the last 14 s';
    private const DETAIL = 'redis-primary-0.redis-headless.monitoring-and-alerting.svc.cluster.local:6379-ab';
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

    public function navBadge(): ?NavBadge
    {
        $requests = $this->requests();

        return $requests % 2 === 1 ? NavBadge::of(0, $requests, 'seen by the gallery') : NavBadge::of($requests, 0, 'seen by the gallery');
    }

    public function blocks(ScreenRequest $request): array
    {
        $healthy = new Mark('ok', 'Healthy');
        $warning = new Mark('warn', 'Warning');
        $critical = new Mark('bad', 'Critical');
        $unknown = new Mark('unknown', 'Unknown');
        $info = new Mark('info', 'Info');

        return [
            Block::subnav(new SubNav('Stack', [
                new SubNavItem('All components', 'stack', icon: 'stack'),
                new SubNavItem('Server', 'stack/system', icon: 'system'),
                new SubNavItem('PHP', 'stack/php', true, $warning, icon: 'php'),
                new SubNavItem('Symfony', 'stack/symfony', false, $critical, icon: 'symfony'),
                new SubNavItem('FrankenPHP', 'stack/frankenphp', icon: 'frankenphp'),
                new SubNavItem('Apache', 'stack/apache', false, $unknown, icon: 'apache'),
                new SubNavItem('Nginx', 'stack/nginx', icon: 'nginx'),
                new SubNavItem('MySQL', 'stack/mysql', false, $critical, icon: 'mysql'),
                new SubNavItem('PostgreSQL', 'stack/postgresql', false, $warning, icon: 'postgresql'),
                new SubNavItem('Redis', 'stack/redis', icon: 'redis'),
                new SubNavItem('Memcached', 'stack/memcached', icon: 'memcached'),
            ], $this->requests() % 2 === 1 ? 'web-1' : 'web-2')),
            Block::instances(new InstanceNav([
                new InstanceNavRow('Servers', [
                    new InstanceNavItem('default', 'gallery', ['connection' => 'default'], true, 'db-primary.internal:3306'),
                    new InstanceNavItem('analytics', 'gallery', ['connection' => 'analytics'], false, 'a-very-long-host-name-that-does-not-fit.internal.example:3306'),
                    new InstanceNavItem('legacy', 'gallery', ['connection' => 'legacy'], false, null, new Mark('warn', 'Unavailable')),
                ]),
                new InstanceNavRow('Databases', [
                    new InstanceNavItem('default', 'gallery', ['connection' => 'default'], true, 'shop', $healthy),
                    new InstanceNavItem('reporting_read_replica_with_a_long_name', 'gallery', ['connection' => 'reporting_read_replica_with_a_long_name'], false, 'reporting_warehouse_2026'),
                ]),
            ])),
            Block::notice(new Notice('bad', 'The stack could not be read', 'Cannot reach redis://cache:6379: Connection refused')),
            Block::notice(new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.')),
            Block::notice(new Notice('info', 'Some figures are still being read from ' . self::HOST)),
            Block::componentTiles(new ComponentTiles([
                new ComponentTile('system', 'Server', 'ok', [new Vital('Load', '12 %'), new Vital('Memory', '41.3 %'), new Vital('Disk', '63.2 %')], version: 'Debian GNU/Linux 13 (trixie)', path: 'gallery', hint: 'Load is measured on the host node', readAt: 1800000000),
                new ComponentTile('php', 'PHP', 'warn', [new Vital('OPcache memory', '92.4 %'), new Vital('OPcache hit rate', '99.8 %', 'over the last 14 s')], [
                    new ComponentLine('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full'),
                ], '8.5.13', 'gallery', readAt: 1800000000),
                new ComponentTile('symfony', 'Symfony', 'ok', [new Vital('Environment', 'prod'), new Vital('Debug', 'off'), new Vital('Flex recipes', Vital::READING)], version: '8.1.12', path: 'gallery', readAt: 1800000000),
                new ComponentTile('frankenphp', 'FrankenPHP', 'ok', [new Vital('Threads', '2 / 8'), new Vital('Queue', '0'), new Vital('Requests', Tile::NO_VALUE, 'at the next refresh')], version: '1.9.0', path: 'gallery', hint: 'Worker mode', readAt: 1800000000),
                new ComponentTile('apache', 'Apache', 'unknown', lines: [
                    new ComponentLine('apache.failed', 'Unknown', 'unknown', 'Apache could not be read', 'http://localhost/server-status answered HTTP 404: it is not a status page.'),
                ], path: 'gallery'),
                new ComponentTile('mysql.default', 'MySQL · default', 'bad', lines: [
                    new ComponentLine('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'An exception occurred in the driver: SQLSTATE[HY000] [2002] Connection refused while reading the status of the server at a-very-long-host-name-that-does-not-fit.internal.example:3306'),
                ], version: 'MySQL 8.4.3', path: 'gallery', query: ['connection' => 'default'], hint: 'db.internal:3306 · 2 connections'),
                new ComponentTile('mysql.reports', 'MySQL · reports', 'unknown', path: 'gallery', query: ['connection' => 'reports'], reading: true),
                new ComponentTile('postgresql.' . self::INSTANCE, 'PostgreSQL · ' . self::INSTANCE, 'warn', [new Vital('Connections', '98', 'of 100'), new Vital('Cache hit rate', '99.2 %', 'since the server started'), new Vital('Transactions', '5.8/s', 'over the last 14 s')], [
                    new ComponentLine('postgresql.connections', 'Warning', 'warn', self::LONG),
                ], 'PostgreSQL 17.2', 'gallery', ['connection' => self::INSTANCE], readAt: 1800000000),
                new ComponentTile('redis.' . self::HOST, 'Redis · ' . self::HOST, 'bad', [new Vital('Memory', '251.9 MB', 'of 256 MB'), new Vital('Hit rate', '96.4 %', 'since the server started'), new Vital('Commands', '4.9/s', 'over the last 14 s')], [
                    new ComponentLine('redis.failed', 'Critical', 'bad', 'Redis cannot be reached', 'The connection is refused, cannot be opened, or gets no answer in time.'),
                    new ComponentLine('redis.memory', 'Warning', 'warn', 'Memory is 98.4 % of maxmemory'),
                ], 'Redis 7.0.15', 'gallery', ['connection' => self::HOST], 'Read 2 min ago, could not be read again', readAt: 1800000000),
                new ComponentTile('memcached', 'Memcached', 'ok', [new Vital('Memory', '12 %')]),
            ], '2 more connections', [
                new AbsentComponent('Nginx', 'SERVER_SOFTWARE does not name it'),
                new AbsentComponent('Valkey', self::HOST . ' did not answer'),
            ])),
            Block::componentHead(new ComponentHead('mysql.default', 'MySQL · default', 'ok', 'MySQL 8.4.3', ['read 2 min ago'], readAt: 1800000000, address: 'db.internal:3306')),
            Block::componentHead(new ComponentHead('redis.cache', 'Redis · redis:6379', 'unknown', reading: true)),
            Block::componentHead(new ComponentHead('postgresql.' . self::INSTANCE, self::INSTANCE, 'warn', self::VERSION, readAt: 1800000000, address: self::HOST)),
            Block::componentChecks([
                new ComponentCheck('mysql.failed', 'Critical', 'bad', 'MySQL cannot be reached', 'The application reaches this server through the same connection: when it cannot be reached from here, the application cannot use it either. Fix the cause given, then refresh.', substr(str_repeat('SQLSTATE[HY000][2002]php_network_getaddresses:getaddrinfo-failed/', 5), 0, 300), 'read 2 min ago'),
                new ComponentCheck('php.opcache_memory', 'Warning', 'warn', 'OPcache memory is 92.4 % full', 'Once full, OPcache caches no new script, and PHP compiles those on every request. Raise opcache.memory_consumption before it fills up.'),
                new ComponentCheck('php.opcache_hit_rate', 'Warning', 'warn', 'OPcache hit rate is 84.6 % since server start', 'Every miss compiles a script again. The cache may be too small for the application (opcache.memory_consumption, opcache.max_accelerated_files), or reset too often.'),
                new ComponentCheck('redis.hit_rate', 'Info', 'info', 'The hit rate is 61.2 % over the last 14 s', 'A lookup that finds no key leaves the application to compute or fetch the value again. A low rate is usual when the application checks for a key before writing it, or right after a restart. Otherwise, the keys may expire too soon, or be evicted for lack of memory.'),
            ]),
            Block::figureBoxes([
                FigureBox::ofFigures('Traffic', [
                    new Figure('Queries', '8.4 q/s', self::RECENT),
                    new Figure('Running threads', '2'),
                    new Figure('Slow queries', '0', 'longer than 1 s, since the server started'),
                    new Figure('Requests', hint: 'at the next refresh'),
                ]),
                FigureBox::ofFigures('OPcache', [
                    new Figure('Memory', '92.4 %', '236 MB used and 0 B wasted, of 256 MB', $warning, 92.4),
                    new Figure('Hit rate', '99.8 %', self::RECENT, share: 99.8),
                ]),
                FigureBox::ofFigures('Usage', [
                    new Figure('Connections', '151 / 151', '100 %', $critical, 100.0),
                    new Figure('Buffer pool', '71.4 %', 'of 2 GB', share: 71.4),
                    new Figure('Clients', '12', 'connected'),
                ]),
                FigureBox::ofFigures('Cache', [
                    new Figure('Commands', '4.9 cmd/s', self::RECENT),
                    new Figure('Hit rate', '61.2 %', self::RECENT, $info),
                    new Figure('Evicted keys', '0', self::RECENT),
                ]),
                FigureBox::ofFigures('Settings', [
                    new Figure('max_connections', '151', setting: true),
                    new Figure('innodb_buffer_pool_size', '2 GB', setting: true),
                    new Figure(self::SETTING, '218', setting: true),
                    new Figure('wait_timeout', '8 h', setting: true),
                    new Figure('slow_query_log', 'on', setting: true),
                    new Figure('long_query_time', '1 s', setting: true),
                    new Figure('error_log', '/etc/nginx/conf.d/very-long-name.conf', setting: true),
                    new Figure('sendfile', 'on', setting: true),
                    new Figure('keepalive_timeout', '65 s', setting: true),
                    new Figure('gzip', 'off', setting: true),
                ], 'As cached by MySQL, up to a day old'),
                FigureBox::ofFigures('Keyspace', array_map(
                    static fn(int $database): Figure => new Figure('db' . $database, number_format(1284 * ($database + 1)), number_format(1102 * ($database + 1)) . ' with an expiry', setting: true),
                    range(0, 15),
                )),
                FigureBox::ofNames('Bundles', array_map(static fn(int $bundle): string => ($bundle === 7 ? 'AVendorWithALongName\\Bundle\\ReportingWarehouse\\' : '') . 'Number' . $bundle . 'Bundle', range(1, 30))),
                FigureBox::ofFigures('Flex', [new Figure('Flex recipes', '3 outdated', mark: $warning)], age: new BoxAge('read 2 min ago')),
                FigureBox::ofNames('Outdated recipes', ['symfony/framework-bundle', 'symfony/messenger', 'doctrine/doctrine-bundle'], age: new BoxAge('read 12 min ago', 'warn', 'Could not be read again: composer did not answer in time. Next try in 30 s.')),
                FigureBox::ofFigures('Nothing to show', []),
                FigureBox::beingRead('More figures'),
            ]),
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
            Block::tiles([
                new Tile('Requests', '1,536', series: [12, 18, 15, 22, 40, 64, 31, 20, 18, 25, 19, 16]),
                new Tile('Average', '29 ms', 'The mean response time.'),
                new Tile('Server errors', '12', 'Responses with a 5xx status.', new Tag('Critical', 'bad'), sort: 'problems'),
                new Tile('Slow requests', '4', '1 s or more.', new Tag('Warning', 'warn'), sort: 'problems'),
                new Tile('Failed', '3', tag: new Tag('Warning', 'warn')),
                new Tile('Timeouts', '0', 'Calls that got no answer.'),
                new Tile('Repeated queries', '2', 'The same SELECT 10 times or more in one request.', new Tag('Warning', 'warn'), table: 'gallery-repeated'),
            ]),
            Block::tiles([
                new Tile('Users', '18', 'Signed-in users who made at least one request.'),
                new Tile('Classes', '0', 'Distinct kinds of error.'),
                new Tile('Server errors', '3', 'Responses with a 5xx status.', new Tag('Critical', 'bad')),
            ]),
            ...array_values(GalleryTalliedSection::tallies()),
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
                ], 'Debian GNU/Linux 13 (trixie)', readAt: 1_800_000_000),
                [
                    new ComponentPill('pill-php', 'PHP', 'ok', '8.5.13', path: 'gallery'),
                    new ComponentPill('pill-symfony', 'Symfony', 'bad', '8.1.11', '5 packages have known vulnerabilities', path: 'gallery'),
                    new ComponentPill('pill-mysql', 'MySQL', 'warn', hint: '91 % of the connections are used', path: 'gallery', query: ['connection' => 'default']),
                    new ComponentPill('pill-postgresql', 'PostgreSQL', 'unknown', reading: true, path: 'gallery'),
                    new ComponentPill('pill-redis', 'Redis', 'unknown', self::VERSION, 'Redis could not be read', path: 'gallery'),
                    new ComponentPill('pill-memcached', 'Memcached', 'ok', '1.6.38'),
                ],
                new Notice('warn', 'The live stack needs a working cache', self::LONG),
                '2 more connections',
                self::HOST,
                [new AbsentComponent('Nginx', 'Nginx is not serving this page.'), new AbsentComponent('Apache', self::LONG)],
                read: 'read 12 s ago',
            )),
            Block::server('2b5cc2234b69'),
            Block::digests([
                new Digest('gallery', 'Requests', 'bad', [[
                    new DigestFigure('Requests', '2,244', series: [0, 0, 4, 9, 3, 12, 8, 15, 6, 11]),
                    new DigestFigure('p95', '24 ms', '95 % of the requests are faster.'),
                ]], [
                    DigestLine::tagged(Cell::route('GET app_boom'), new Tag('35 × 5xx', 'bad')),
                    DigestLine::tagged(Cell::route('POST app_' . self::SETTING . '_' . self::SETTING), new Tag('N+1', 'warn')),
                    DigestLine::valued(Cell::route('GET (unmatched)', definition: 'Requests that matched no route.'), '50 ms', 'p95'),
                    DigestLine::valued(Cell::route('GET app_fourth'), '12 ms', 'p95'),
                ]),
                new Digest('queries', 'Queries', 'warn', [[
                    new DigestFigure('Queries', '1,612', series: [3, 5, 2, 8, 6, 9, 4, 7]),
                    new DigestFigure('SQL time', '52 ms'),
                ]], [
                    DigestLine::tagged(new Cell('SELECT o.id, o.total, o.created_at, c.name FROM orders o INNER JOIN customers c ON c.id = o.customer_id WHERE o.created_at > ? ORDER BY o.created_at DESC', kind: 'sql'), new Tag('1,204 slow', 'warn')),
                    DigestLine::valued(new Cell('(query text unavailable)', 'zero'), '22 ms', 'total'),
                ]),
                new Digest('missing', 'Exceptions', 'ok', [[
                    new DigestFigure('Exceptions', '0'),
                    new DigestFigure('Last one', Tile::NO_VALUE),
                ]], empty: true),
                new Digest('users', 'Users', 'bad', [[
                    new DigestFigure('Users', '200+'),
                    new DigestFigure('Their requests', '550'),
                ]], [
                    DigestLine::tagged(new Cell(self::INSTANCE . '@' . self::HOST), new Tag('35 × 5xx', 'bad')),
                    DigestLine::valued(new Cell('admin'), '291', 'requests'),
                    DigestLine::valued(new Cell('App\\Exception\\' . self::SETTING, kind: 'code'), '35'),
                ]),
                new Digest('background', 'Background', 'bad', [
                    [new DigestFigure('Messages sent', '150'), new DigestFigure('Handled', '0'), new DigestFigure('Failed', '3', tone: 'bad')],
                    [new DigestFigure('Task runs', '0'), new DigestFigure('Failed', '0')],
                    [new DigestFigure('Command runs', '12'), new DigestFigure('Failed', '1', tone: 'bad')],
                ], [
                    DigestLine::tagged(Cell::entryPoint('message', 'App\\Message\\SendInvoice'), new Tag('3 failed', 'bad')),
                    DigestLine::tagged(Cell::entryPoint('command', 'app:import'), new Tag('1 failed', 'bad')),
                ]),
                new Digest('cache', 'Cache', 'warn', [[
                    new DigestFigure('Hit rate', '42 %', 'Reads found in the cache.', share: .42),
                    new DigestFigure('Reads', '432'),
                ]], [
                    DigestLine::tagged(new Cell('cache.app', kind: 'code'), new Tag('low hit rate', 'warn')),
                ]),
            ]),
            Block::cards(new Cards([
                Card::ofRows('gallery-components', 'Components', [
                    new CardRow('gallery-server', 'Server', 'ok', value: 'Debian GNU/Linux 13 (trixie)', path: 'gallery'),
                    new CardRow('gallery-php', 'PHP', 'warn', value: '8.5.13', path: 'gallery'),
                    new CardRow('gallery-mysql', 'MySQL', 'bad', 'default', '8.4.3', path: 'gallery', query: ['connection' => 'default']),
                    new CardRow('gallery-redis', 'Redis', 'bad', self::DETAIL, '7.0.15', path: 'gallery', query: ['connection' => 'cache']),
                    new CardRow('gallery-postgresql', 'PostgreSQL', 'unknown', self::INSTANCE, reading: true, path: 'gallery', query: ['connection' => self::INSTANCE]),
                    new CardRow('gallery-memcached', 'Memcached', 'ok', value: '1.6.38'),
                ], 'read now', new Notice('warn', 'The live stack needs a working cache', 'Only what PHP can read in its own process is shown. Check the cache.app pool of the application.'), '2 more connections'),
                Card::ofRows('gallery-application', 'Application', [
                    new CardRow('gallery-requests', 'Requests', 'bad', value: '1,284', path: 'gallery', query: ['period' => '1h']),
                    new CardRow('gallery-queries', 'Queries', 'warn', value: '3,402', path: 'gallery', query: ['period' => '1h']),
                    new CardRow('gallery-cache', 'Cache', 'warn', value: '0', path: 'gallery', query: ['period' => '1h']),
                    new CardRow('gallery-http', 'HTTP', 'ok', value: '84', path: 'gallery', query: ['period' => '1h']),
                    new CardRow('gallery-background', 'Background', 'ok', value: '42', path: 'missing', query: ['period' => '1h']),
                ], 'last hour'),
            ], [
                Card::ofVersions('gallery-versions', 'Versions', [
                    new CardSetting('jmonitor/jmonitor-bundle', 'v3.0.0', mark: new Mark('ok', 'Up to date')),
                    new CardSetting('jmonitor/collector', 'v2.6.0', mark: new Mark('warn', '2.7.0 available'), link: 'https://github.com/jmonitor/collector/releases/tag/2.7.0'),
                    new CardSetting('acme/monitoring-fork', 'dev-3.x'),
                ]),
                Card::ofSettings('gallery-configuration', 'Configuration', [
                    new CardSetting('Recording', 'on, flushed every 10 s', 'jmonitor.recording.enabled, jmonitor.recording.flush_interval'),
                    new CardSetting('Kept for', '7 days', 'jmonitor.storage.retention'),
                    new CardSetting('Storage', 'default', 'jmonitor.storage.connection'),
                    new CardSetting('Slow request', 'from 1 000 ms', 'jmonitor.recording.slow_threshold'),
                    new CardSetting('Slow query', 'from 100 ms', 'jmonitor.recording.sql.slow_threshold'),
                    new CardSetting('N+1', 'from 10 runs', 'jmonitor.recording.sql.n_plus_one_threshold'),
                    new CardSetting('Permission', 'access_control only', 'jmonitor.dashboard.permission'),
                    new CardSetting('Ignored checks', 'none', 'jmonitor.stack.ignore_checks'),
                ], 'config/packages/jmonitor.yaml', true),
            ])),
        ];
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
