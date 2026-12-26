<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\FaceSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class UsersScreen implements StorageScreenInterface, FaceSourceInterface
{
    private const LIMIT = 50;
    private const SERVER_ERRORS = 'requests.server_errors';
    private const SLOW = 'requests.slow';
    private const PROBLEMS = 'problems';
    private const SLOW_SORT = 'slow';
    private const RESTING = 'requests';
    private const AVERAGE = 'The mean response time of their requests.';

    /** @var array<string, array{string, 'count'|'sum'|'max'|'avg'}> sort id => sort metric and field */
    private const SORTS = [
        self::PROBLEMS => [Metric::USER_ERROR, 'count'],
        self::RESTING => [Metric::USER_DURATION, 'count'],
        'avg' => [Metric::USER_DURATION, 'avg'],
        self::SLOW_SORT => [Metric::USER_SLOW, 'count'],
    ];

    /** @param array<string, int> $slowRoutes route name or pattern => its own threshold, in ms */
    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
        private readonly int $slowThresholdMs,
        private readonly array $slowRoutes = [],
    ) {}

    public function id(): string
    {
        return 'users';
    }

    public function label(): string
    {
        return 'Users';
    }

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function digestFigures(): array
    {
        return [];
    }

    public function digestFace(): string
    {
        return DigestFace::AVATARS;
    }

    public function heading(): string
    {
        return 'Activity per signed-in user';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return array_fill_keys(array_keys(self::SORTS), 'desc');
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
    {
        $report = $reader->read($this->query($period, $now, $sort, $direction !== 'asc', self::LIMIT));
        $shown = [...$report->rows, ...($report->other === null ? [] : [$report->other])];

        if ($shown === []) {
            return new ScreenView(tables: [self::table([], 0)], tiles: $this->tiles(new Report(), null));
        }

        $raised = $this->checks->raised($reader, $period, $now, [Metric::REQUEST_DURATION]);
        $largest = max(array_map(static fn(ReportRow $row): int => $row->count(Metric::USER_DURATION), $shown));
        $rows = array_map(fn(ReportRow $row): Row => $this->row($row, $largest, $row === $report->other), $shown);

        return new ScreenView(
            tables: [self::table($rows, max(0, $report->keyCount - \count($report->rows)))],
            raised: $raised,
            tiles: $this->tiles($report, $raised->total(Metric::REQUEST_DURATION)?->count),
            sort: $sort === self::PROBLEMS && !Row::anyTagged(\array_slice($rows, 0, \count($report->rows))) ? self::RESTING : null,
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $columns = self::cardColumns();
        $sort = $context->sort($this->id(), $columns, self::PROBLEMS);
        $report = $context->reader->read($this->query($context->period, $context->now, $sort->sort, $sort->isDescending(), Digest::MAX_LINES));
        $tiles = $this->tiles($report, null);
        $rows = array_map(fn(ReportRow $row): Row => $this->row($row, 0, false), $report->rows);
        $empty = $report->rows === [] && $report->other === null;

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            Tile::worstTone(array_map(static fn(Tile $tile): ?CheckLine => $tile->check, $tiles)),
            [],
            empty: $empty,
            table: DigestTable::of(
                $columns,
                $rows,
                $report->other === null ? [] : [$this->row($report->other, 0, true)],
                $sort,
                self::RESTING,
            ),
            far: $empty ? null : Format::counted(DigestFigure::ofTile($tiles, 'Users')->value, 'user'),
            face: new DigestFace($this->digestFace(), self::faces($report, $rows, $sort->sort), optional: true),
        );
    }

    /**
     * The users listed, each with the figure of the sort when it is one, then one item for all the others: the rows a
     * card has no room for and the `(other)` key.
     *
     * @param list<Row> $rows those of the users listed
     *
     * @return list<FaceItem>
     */
    private static function faces(Report $report, array $rows, string $sort): array
    {
        $items = array_map(static fn(Row $row): FaceItem => $sort === 'avg'
            ? FaceItem::of($row, 'user', 'avg', 'avg')
            : FaceItem::of($row, 'user', 'requests', self::requests($row->cells['requests']->text)), $rows);
        $listed = array_sum(array_map(static fn(ReportRow $row): int => $row->count(Metric::USER_DURATION), $report->rows));
        $rest = ($report->totals[Metric::USER_DURATION]->count ?? 0) - $listed;
        $named = $report->keyCount - \count($report->rows);

        if ($rest > 0) {
            $items[] = new FaceItem(new Cell('Other users'), new Cell(Format::number($rest)), self::requests(Format::number($rest)), count: $named > 0 ? '+' . Format::number($named) : '+', muted: true);
        }

        return $items;
    }

    private static function requests(string $count): string
    {
        return $count === '1' ? 'request' : 'requests';
    }

    private function query(Period $period, int $now, string $sort, bool $descending, int $limit): ReportQuery
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : self::PROBLEMS;
        $then = match ($sort) {
            self::PROBLEMS => array_values(array_filter([
                $this->checks->isIgnored(self::SERVER_ERRORS) ? null : self::SORTS[self::PROBLEMS],
                $this->checks->isIgnored(self::SLOW) ? null : self::SORTS[self::SLOW_SORT],
            ])),
            self::SLOW_SORT => [self::SORTS[self::SLOW_SORT], self::SORTS[self::PROBLEMS]],
            default => [self::SORTS[$sort]],
        };
        [$metric, $field] = array_shift($then) ?? self::SORTS[self::RESTING];

        return new ReportQuery($period, $now, Family::User, $metric, $field, $descending, $limit, then: $then, tie: self::SORTS[self::RESTING]);
    }

    /** @return list<Column> */
    private static function cardColumns(): array
    {
        return [
            new Column('user', 'User', false),
            new Column('requests', 'Requests', sort: 'requests'),
            new Column('avg', 'Avg', sort: 'avg', definition: self::AVERAGE, yieldsTo: 'requests'),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ];
    }

    /** @param list<Row> $rows */
    private static function table(array $rows, int $remaining): Table
    {
        return new Table('users', 'Users', [
            new Column('user', 'User', false),
            new Column('requests', 'Requests', sort: 'requests'),
            new Column('avg', 'Avg', sort: 'avg', definition: self::AVERAGE),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ], $rows, $remaining, 'user');
    }

    /**
     * @param ?int $all the requests of the period, signed in or not, when they are known
     *
     * @return list<Tile>
     */
    private function tiles(Report $report, ?int $all): array
    {
        $users = $report->keyCount + ($report->other === null ? 0 : 1);
        $requests = $report->totals[Metric::USER_DURATION]->count ?? 0;

        return [
            new Tile('Users', Format::number($users) . ($report->other === null ? '' : '+'), 'Signed-in users who made at least one request.'),
            new Tile(
                'Requests',
                Format::number($requests),
                'Requests of signed-in users.' . ($all === null || $all < max(1, $requests) ? '' : ' ' . Format::percent($requests / $all) . ' of all the requests.'),
            ),
            $this->problem('Server errors', $report->totals[Metric::USER_ERROR]->count ?? 0, 'Responses with a 5xx status sent to a signed-in user.', self::SERVER_ERRORS, self::PROBLEMS),
            $this->problem('Slow requests', $report->totals[Metric::USER_SLOW]->count ?? 0, 'Requests of a signed-in user that took ' . SlowRequestsCheck::limit($this->slowThresholdMs, $this->slowRoutes), self::SLOW, self::SLOW_SORT),
        ];
    }

    private function problem(string $label, int $count, string $definition, string $check, string $sort): Tile
    {
        $severity = $count > 0 ? $this->checks->severity($check) : null;

        return new Tile(
            $label,
            Format::number($count),
            $definition,
            $severity === null ? null : new Tag($severity->label(), $severity->tone()),
            sort: $severity === null ? null : $sort,
            check: $this->checks->line($check, $count),
        );
    }

    private function row(ReportRow $row, int $largest, bool $other): Row
    {
        $count = $row->count(Metric::USER_DURATION);

        return new Row($row->hash, [
            'user' => $other ? new Cell('Other users') : Cell::user($row->key),
            'requests' => Cell::bar(Format::number($count), $largest > 0 ? $count / $largest : 0.0),
            'avg' => new Cell(Format::duration($count === 0 ? 0 : $row->sum(Metric::USER_DURATION) / $count)),
            'problems' => Cell::tags($this->tags($row)),
        ], [
            'data-jm-user' => $row->key,
            'data-jm-requests' => (string) $count,
        ], $other);
    }

    /** @return list<Tag> */
    private function tags(ReportRow $row): array
    {
        $tags = [];

        if ($row->count(Metric::USER_ERROR) > 0 && !$this->checks->isIgnored(self::SERVER_ERRORS)) {
            $tags[] = new Tag(Format::number($row->count(Metric::USER_ERROR)) . ' × 5xx', 'bad', 'exceptions');
        }

        if ($row->count(Metric::USER_SLOW) > 0 && !$this->checks->isIgnored(self::SLOW)) {
            $tags[] = new Tag(Format::number($row->count(Metric::USER_SLOW)) . ' slow', 'warn');
        }

        return $tags;
    }
}
