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
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Dashboard\View\Track;
use Jmonitor\JmonitorBundle\Dashboard\View\TrackScale;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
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
        $timelines = $reader->keyTimelines($period, $now, [Metric::USER_DURATION, Metric::USER_SLOW, Metric::USER_ERROR], array_map(static fn(ReportRow $row): string => $row->hash, $shown));
        $buckets = [];

        foreach ($timelines->keys as $type => $keys) {
            foreach ($keys as $key) {
                $buckets[$key->hash][$type] = $key;
            }
        }

        $rows = array_map(fn(ReportRow $row): Row => $this->row($row, $row === $report->other, $this->track($buckets[$row->hash] ?? [], $timelines, $now)), $shown);
        $tiles = $this->tiles($report, $raised->total(Metric::REQUEST_DURATION)?->count);

        return new ScreenView(
            tables: [self::table($rows, max(0, $report->keyCount - \count($report->rows)), $this->scale($timelines))],
            raised: $raised,
            tiles: $tiles,
            sort: $sort === self::PROBLEMS && !Row::anyTagged(\array_slice($rows, 0, \count($report->rows))) ? self::RESTING : null,
            detail: [self::presence($tiles[0], $reader->keyCounts($period, $now, Metric::USER_DURATION), $now)],
        );
    }

    /** The users of the period beside those of each bucket: how many made a request in the last full one, and in the fullest. */
    private static function presence(Tile $users, Series $present, int $now): DetailCard
    {
        $interval = DetailFigures::interval($present->bucketSeconds);
        $counts = array_map('intval', $present->values);
        $last = \count($counts) - 1;
        $peak = max(0, ...$counts);
        $fullest = (int) array_search($peak, array_reverse($counts, true), true);

        return new DetailCard('users-presence', 'Signed-in users', [
            new DetailZone([
                new BigValue($users->label, $users->value, labelled: true, hint: $users->definition),
                new FigureList([
                    new Figure('Last ' . $interval, Format::number($counts[$last - 1] ?? 0), 'Users who made a request in the last full ' . $interval . '.'),
                    new Figure(
                        'Peak',
                        Format::number($peak),
                        'The most users in one ' . $interval . '.',
                        detail: $peak === 0 ? null : self::when($present->lastBucket, $present->bucketSeconds, $last - $fullest, $now),
                    ),
                ]),
            ]),
            new DetailZone([new Plot(
                'users-presence',
                'Signed-in users',
                Plot::AREA,
                [new PlotSeries('users', 'Users', $present->values, filled: true)],
                $present->lastBucket,
                $present->bucketSeconds,
            )], weight: 3),
        ], hint: 'Users who made at least one request, per ' . $interval . '.');
    }

    /**
     * @param array<string, KeyTimeline> $buckets metric type => what each bucket counts of it for the user
     */
    private function track(array $buckets, KeyTimelines $timelines, int $now): Track
    {
        $length = max(1, $timelines->length);
        $kinds = [
            Metric::USER_ERROR => [self::SERVER_ERRORS, 'bad', 'server error'],
            Metric::USER_SLOW => [self::SLOW, 'warn', 'slow request'],
        ];
        $active = [];
        $marks = [];

        for ($rank = 0; $rank < $length; ++$rank) {
            $active[] = ($buckets[Metric::USER_DURATION]->counts[$rank] ?? 0) > 0;
            $texts = [];
            $tone = null;

            foreach ($kinds as $type => [$check, $worth, $noun]) {
                $count = $this->checks->isIgnored($check) ? 0 : $buckets[$type]->counts[$rank] ?? 0;

                if ($count > 0) {
                    $texts[] = Format::count($count, $noun);
                    $tone ??= $worth;
                }
            }

            if ($tone !== null) {
                $marks[$rank] = ['tone' => $tone, 'text' => implode(' · ', $texts) . ' · ' . self::when($timelines->lastBucket, $timelines->bucketSeconds, $length - 1 - $rank, $now)];
            }
        }

        return new Track($active, $marks, sprintf('Active in %d of %d intervals', \count(array_filter($active)), $length));
    }

    /** When a bucket was, by its start: the last one is still filling, and only tells since when. */
    private static function when(int $lastBucket, int $bucketSeconds, int $back, int $now): string
    {
        $start = $lastBucket - $back * $bucketSeconds;

        return $back > 0 || $now - $start < 60 ? Format::ago($start, $now) : 'since ' . Format::ago($start, $now);
    }

    private function scale(KeyTimelines $timelines): TrackScale
    {
        return TrackScale::over($timelines->lastBucket, $timelines->bucketSeconds, $timelines->length, [
            'band' => 'Active',
            ...($this->checks->isIgnored(self::SLOW) ? [] : ['warn' => 'Slow request']),
            ...($this->checks->isIgnored(self::SERVER_ERRORS) ? [] : ['bad' => 'Server error']),
        ]);
    }

    public function digest(DigestContext $context): Digest
    {
        $columns = self::cardColumns();
        $sort = $context->sort($this->id(), $columns, self::PROBLEMS);
        $report = $context->reader->read($this->query($context->period, $context->now, $sort->sort, $sort->isDescending(), Digest::MAX_LINES));
        $tiles = $this->tiles($report, null);
        $rows = array_map(fn(ReportRow $row): Row => $this->row($row, false), $report->rows);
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
                $report->other === null ? [] : [$this->row($report->other, true)],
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

    /**
     * @param list<Row>   $rows
     * @param ?TrackScale $scale the one of the tracks of its rows, null when it has none
     */
    private static function table(array $rows, int $remaining, ?TrackScale $scale = null): Table
    {
        return new Table('users', 'Users', [
            new Column('user', 'User', false),
            ...($scale === null ? [] : [new Column('track', 'Activity', false, scale: $scale)]),
            new Column('requests', 'Requests', sort: 'requests'),
            new Column('avg', 'Avg', sort: 'avg', definition: self::AVERAGE),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ], $rows, $remaining, 'user', wide: $scale !== null);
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

    private function row(ReportRow $row, bool $other, ?Track $track = null): Row
    {
        $count = $row->count(Metric::USER_DURATION);

        return new Row($row->hash, [
            'user' => $other ? new Cell('Other users') : Cell::user($row->key),
            ...($track === null ? [] : ['track' => Cell::track($track)]),
            'requests' => new Cell(Format::number($count)),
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
