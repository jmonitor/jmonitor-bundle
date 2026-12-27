<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\FaceSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheet;
use Jmonitor\JmonitorBundle\Dashboard\View\Sheets;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class HttpScreen implements StorageScreenInterface, FaceSourceInterface
{
    private const LIMIT = 50;
    private const SHEETS = 6;
    private const PROBLEMS = 'problems';
    private const RESTING = 'avg';
    private const TILES = 3;
    private const FAILURES = 'http.failures';
    private const ERRORS = 'http.errors';
    private const CLIENT_ERRORS = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const SERVER_ERRORS = Metric::HTTP_STATUS_PREFIX . '5xx';

    /** @var array<string, array{string, 'count'|'sum'|'max'|'avg'}> sort id => sort metric and field */
    private const SORTS = [
        self::PROBLEMS => [Metric::HTTP_FAILED, 'count'],
        'calls' => [Metric::HTTP_DURATION, 'count'],
        'total' => [Metric::HTTP_DURATION, 'sum'],
        self::RESTING => [Metric::HTTP_DURATION, 'avg'],
        'max' => [Metric::HTTP_DURATION, 'max'],
    ];

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
    ) {}

    public function id(): string
    {
        return 'http';
    }

    public function label(): string
    {
        return 'HTTP';
    }

    public function digestTitle(): string
    {
        return 'HTTP calls';
    }

    public function digestFigures(): array
    {
        return [];
    }

    public function digestFace(): string
    {
        return DigestFace::TILES;
    }

    public function heading(): string
    {
        return 'Outgoing calls per host';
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
        $drawn = \array_slice($report->rows, 0, self::SHEETS);
        $listed = [...\array_slice($report->rows, self::SHEETS), ...($report->other === null ? [] : [$report->other])];
        $largest = $listed === [] ? 0.0 : max(array_map(static fn(ReportRow $row): float => $row->sum(Metric::HTTP_DURATION), $listed));
        $rows = array_map(fn(ReportRow $row): Row => $this->row($row, $largest, $row === $report->other), $listed);
        $remaining = max(0, $report->keyCount - \count($report->rows));

        if ($drawn === []) {
            return new ScreenView(tables: [new Table('hosts', 'Hosts', self::columns(), $rows, $remaining, 'host')], tiles: $this->tiles($report));
        }

        $timelines = $reader->keyTimelines(
            $period,
            $now,
            [Metric::HTTP_DURATION, Metric::HTTP_FAILED, self::SERVER_ERRORS, self::CLIENT_ERRORS],
            array_map(static fn(ReportRow $row): string => $row->hash, $drawn),
        );
        $buckets = [];

        foreach ($timelines->keys as $type => $keys) {
            foreach ($keys as $key) {
                $buckets[$key->hash][$type] = $key;
            }
        }

        $length = max(1, $timelines->length);
        $sheets = array_map(fn(ReportRow $row): Sheet => $this->sheet($row, $buckets[$row->hash] ?? [], $length), $drawn);
        $tagged = array_filter($sheets, static fn(Sheet $sheet): bool => $sheet->tags !== []) !== [] || Row::anyTagged(\array_slice($rows, 0, \count($listed) - ($report->other === null ? 0 : 1)));

        return new ScreenView(
            tables: $rows === [] ? [] : [new Table('more-hosts', 'More hosts', self::columns(), $rows, $remaining, 'host')],
            tiles: $this->tiles($report),
            sort: $sort === self::PROBLEMS && !$tagged ? self::RESTING : null,
            detail: [new Sheets(
                'hosts',
                'Hosts',
                $sheets,
                array_column(array_filter(self::columns(), static fn(Column $column): bool => $column->sort !== null), 'label', 'sort'),
                'Average time of a call',
                'avg',
                'duration',
                ['ok' => 'Answered', 'warn' => '4xx or 5xx', 'bad' => 'No answer'],
                $timelines->lastBucket,
                $timelines->bucketSeconds,
                $length,
            )],
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $columns = self::cardColumns();
        $sort = $context->sort($this->id(), $columns, self::PROBLEMS);
        $report = $context->reader->read($this->query($context->period, $context->now, $sort->sort, $sort->isDescending(), Digest::MAX_LINES));
        $tiles = $this->tiles($report);
        $empty = $report->rows === [] && $report->other === null;
        $table = DigestTable::of(
            $columns,
            array_map(fn(ReportRow $row): Row => $this->row($row, 0.0, false), $report->rows),
            $report->other === null ? [] : [$this->row($report->other, 0.0, true)],
            $sort,
            self::RESTING,
            'hosts',
        );

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            [],
            empty: $empty,
            alerts: $context->alerts($this->id(), $this->digestTitle(), $tiles),
            table: $table,
            far: $empty ? null : Format::counted(DigestFigure::ofTile($tiles, 'Calls')->value, 'call'),
            face: new DigestFace($this->digestFace(), array_map(
                static fn(Row $row): FaceItem => FaceItem::of($row, 'host', 'calls', $row->cells['calls']->text === '1' ? 'call' : 'calls', 'avg ' . $row->cells['avg']->text),
                \array_slice($table->rows ?? [], 0, self::TILES),
            )),
        );
    }

    /**
     * @param array<string, KeyTimeline> $buckets metric type => what each bucket counts of it for the host
     * @param int<1, max>                $length
     */
    private function sheet(ReportRow $row, array $buckets, int $length): Sheet
    {
        $calls = $row->count(Metric::HTTP_DURATION);
        $total = $row->sum(Metric::HTTP_DURATION);
        $timed = $buckets[Metric::HTTP_DURATION] ?? null;
        $kinds = [
            Metric::HTTP_FAILED => [self::FAILURES, ' no answer'],
            self::SERVER_ERRORS => [self::ERRORS, ' × 5xx'],
            self::CLIENT_ERRORS => [self::ERRORS, ' × 4xx'],
        ];
        $values = [];
        $problems = [];

        for ($rank = 0; $rank < $length; ++$rank) {
            $count = $timed->counts[$rank] ?? 0;
            $values[] = $count > 0 ? ($timed->sums[$rank] ?? 0.0) / $count : null;
            $texts = [];

            foreach ($kinds as $type => [$check, $noun]) {
                $wrong = $this->checks->isIgnored($check) ? 0 : $buckets[$type]->counts[$rank] ?? 0;

                if ($count > 0 && $wrong > 0) {
                    $texts[$type] = Format::number($wrong) . $noun;
                }
            }

            if ($texts !== []) {
                $problems[$rank] = ['tone' => isset($texts[Metric::HTTP_FAILED]) ? 'bad' : 'warn', 'text' => implode(' · ', $texts)];
            }
        }

        $tags = $this->tags($row);
        $tones = array_map(static fn(Tag $tag): string => $tag->tone, $tags);

        return new Sheet(
            $row->hash,
            $row->key,
            match (true) {
                \in_array('bad', $tones, true) => 'bad',
                $tones !== [] => 'warn',
                default => 'ok',
            },
            $tags,
            Format::duration($calls === 0 ? 0 : $total / $calls),
            [
                new Figure('Calls', Format::number($calls)),
                new Figure('Max', Format::duration($row->max(Metric::HTTP_DURATION)), 'The slowest call.'),
                new Figure('Total', Format::duration($total), 'Time your code waited for this host.'),
            ],
            $values,
            $problems,
            ['data-jm-host' => $row->key, 'data-jm-calls' => (string) $calls],
        );
    }

    private function query(Period $period, int $now, string $sort, bool $descending, int $limit): ReportQuery
    {
        $sort = isset(self::SORTS[$sort]) ? $sort : self::PROBLEMS;
        $then = $sort !== self::PROBLEMS ? [self::SORTS[$sort]] : [
            ...($this->checks->isIgnored(self::FAILURES) ? [] : [self::SORTS[self::PROBLEMS]]),
            ...($this->checks->isIgnored(self::ERRORS) ? [] : [[self::SERVER_ERRORS, 'count'], [self::CLIENT_ERRORS, 'count']]),
        ];
        [$metric, $field] = array_shift($then) ?? self::SORTS[self::RESTING];

        return new ReportQuery(
            $period,
            $now,
            Family::Http,
            $metric,
            $field,
            $descending,
            $limit,
            then: $then,
            tie: self::SORTS[self::RESTING],
        );
    }

    /** @return list<Column> */
    private static function cardColumns(): array
    {
        return [
            new Column('host', 'Host', false),
            new Column('calls', 'Calls', sort: 'calls'),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ];
    }

    /** @return list<Column> */
    private static function columns(): array
    {
        return [
            new Column('host', 'Host', false),
            new Column('calls', 'Calls', sort: 'calls'),
            new Column('total', 'Total time', sort: 'total'),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('max', 'Max', sort: 'max', definition: 'The slowest call.'),
            new Column('problems', 'Problems', false, self::PROBLEMS),
        ];
    }

    /** @return list<Tile> */
    private function tiles(Report $report): array
    {
        $calls = $report->totals[Metric::HTTP_DURATION]->count ?? 0;

        return [
            new Tile('Calls', Format::number($calls), 'Calls your code makes to other sites and APIs through the Symfony HTTP client.'),
            new Tile('Time in calls', $calls === 0 ? '0' : Format::duration($report->totals[Metric::HTTP_DURATION]->sum ?? 0.0), 'Time your code waited for other sites.'),
            $this->problem('Error responses', self::errors($report), 'Answers with a 4xx or 5xx status.', self::ERRORS),
            $this->problem('No answer', self::failures($report), 'Timeouts and network errors.', self::FAILURES),
        ];
    }

    private function problem(string $label, int $count, string $definition, string $check): Tile
    {
        $severity = $count > 0 ? $this->checks->severity($check) : null;

        return new Tile(
            $label,
            Format::number($count),
            $definition,
            $severity === null ? null : new Tag($severity->label(), $severity->tone()),
            sort: $severity === null ? null : self::PROBLEMS,
            table: $severity === null ? null : 'hosts',
            check: $this->checks->line($check, $count),
        );
    }

    private static function errors(Report $report): int
    {
        return ($report->totals[self::CLIENT_ERRORS]->count ?? 0) + ($report->totals[self::SERVER_ERRORS]->count ?? 0);
    }

    private static function failures(Report $report): int
    {
        return $report->totals[Metric::HTTP_FAILED]->count ?? 0;
    }

    private function row(ReportRow $row, float $largest, bool $other): Row
    {
        $calls = $row->count(Metric::HTTP_DURATION);
        $total = $row->sum(Metric::HTTP_DURATION);

        return new Row($row->hash, [
            'host' => new Cell($other ? 'Other hosts' : $row->key),
            'calls' => new Cell(Format::number($calls)),
            'total' => Cell::bar(Format::duration($total), $largest > 0 ? $total / $largest : 0.0),
            'avg' => new Cell(Format::duration($calls === 0 ? 0 : $total / $calls)),
            'max' => new Cell(Format::duration($row->max(Metric::HTTP_DURATION))),
            'problems' => Cell::tags($this->tags($row)),
        ], [
            'data-jm-host' => $row->key,
            'data-jm-calls' => (string) $calls,
        ], $other);
    }

    /** @return list<Tag> */
    private function tags(ReportRow $row): array
    {
        $tags = [];
        $errors = !$this->checks->isIgnored(self::ERRORS);

        if ($row->count(Metric::HTTP_FAILED) > 0 && !$this->checks->isIgnored(self::FAILURES)) {
            $tags[] = new Tag(Format::number($row->count(Metric::HTTP_FAILED)) . ' no answer', 'bad');
        }

        if ($errors && $row->count(self::SERVER_ERRORS) > 0) {
            $tags[] = new Tag(Format::number($row->count(self::SERVER_ERRORS)) . ' × 5xx', 'warn');
        }

        if ($errors && $row->count(self::CLIENT_ERRORS) > 0) {
            $tags[] = new Tag(Format::number($row->count(self::CLIENT_ERRORS)) . ' × 4xx', 'warn');
        }

        return $tags;
    }
}
