<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Aggregator;
use Jmonitor\JmonitorBundle\Aggregation\EntryPointKey;
use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\CurveSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Lane;
use Jmonitor\JmonitorBundle\Dashboard\View\Lanes;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Totals;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class ExceptionsScreen implements StorageScreenInterface, CurveSourceInterface
{
    private const LIMIT = 50;
    private const DEFINITION = 'Errors your code did not recover from. The trace is in your logs.';
    private const CLASSES = 'Distinct kinds of error.';
    private const LAST = 'When the most recent one was thrown.';
    private const OTHER_EXCEPTIONS = 'Other exceptions';
    private const PLACES = 100;

    /** @var array<string, array{'first'|'second'|'third'|'fourth', string}> unit type => the kind of its part and its name */
    private const ORIGINS = [
        Entry::TYPE_REQUEST => ['first', 'Requests'],
        Entry::TYPE_MESSAGE => ['second', 'Messages'],
        Entry::TYPE_COMMAND => ['third', 'Commands'],
        Entry::TYPE_TASK => ['fourth', 'Scheduled tasks'],
    ];

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
    ) {}

    public function id(): string
    {
        return 'exceptions';
    }

    public function label(): string
    {
        return 'Exceptions';
    }

    public function digestTitle(): string
    {
        return $this->label();
    }

    public function digestFigures(): array
    {
        return [[$this->digestTitle()]];
    }

    public function heading(): string
    {
        return 'Errors per exception class';
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function sorts(): array
    {
        return ['count' => 'desc', 'last' => 'desc', 'class' => 'asc'];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction): ScreenView
    {
        $timelines = $reader->keyTimelines($period, $now, [Metric::EXCEPTION_COUNT, Metric::EXCEPTION_WHERE_COUNT]);
        $classes = [];
        $other = null;

        foreach ($timelines->keys[Metric::EXCEPTION_COUNT] ?? [] as $class) {
            if ($class->key === Aggregator::OTHER) {
                $other = $class;
            } else {
                $classes[] = $class;
            }
        }

        if ($classes === [] && $other === null) {
            return new ScreenView(raised: $this->checks->raised($reader, $period, $now), tiles: [
                new Tile('Exceptions', '0', self::DEFINITION),
                new Tile('Classes', '0', self::CLASSES),
                new Tile('Last one', Tile::NO_VALUE, self::LAST),
            ]);
        }

        $every = $other === null ? $classes : [...$classes, $other];
        $total = self::total($every);
        $listed = \array_slice(self::sorted($classes, $sort, $direction), 0, self::LIMIT);
        $where = $timelines->keys[Metric::EXCEPTION_WHERE_COUNT] ?? [];
        $places = self::places($where);
        $seen = $reader->seenBefore($period, $now, Metric::EXCEPTION_COUNT, array_map(static fn(KeyTimeline $class): string => $class->hash, $listed));
        $lanes = [];

        foreach ($listed as $class) {
            $new = $seen !== null && !\in_array($class->hash, $seen, true);
            $lanes[] = self::lane($class, $now, new Cell($class->key, kind: 'code'), ['data-jm-exception' => $class->key], new: $new);

            foreach ($places[$class->key] ?? [] as [$place, $key]) {
                $lanes[] = self::lane($place, $now, Cell::entryPoint($key->unitType, $key->unitKey), [
                    'data-jm-exception' => $class->key,
                    'data-jm-place' => $key->unitType . ' ' . ($key->unitType === Entry::TYPE_TASK ? TaskKey::parse($key->unitKey)->label ?? $key->unitKey : $key->unitKey),
                ], nested: true);
            }
        }

        if ($other !== null) {
            $lanes[] = self::lane($other, $now, new Cell(self::OTHER_EXCEPTIONS), ['data-jm-exception' => $other->key], muted: true);
        }

        return new ScreenView(
            raised: $this->checks->raised($reader, $period, $now),
            detail: [
                new DetailRow([
                    new DetailCard('exceptions-totals', 'Totals', [new DetailZone([
                        new FigureList(self::figures($total, \count($classes), $other !== null, $reader->before($period, $now, [Metric::EXCEPTION_COUNT]), $period, $now), tiles: true),
                    ])], weight: 2, untitled: true),
                    new DetailCard('exceptions-origin', 'Thrown from', [new DetailZone([self::origins($where, $total->count())])], weight: 2, untitled: true),
                ]),
                new Lanes(
                    'exceptions',
                    'Exceptions by class',
                    [
                        new Column('exception', 'Exception', false, 'class'),
                        new Column('count', 'Count', sort: 'count'),
                        new Column('last', 'Last seen', sort: 'last'),
                    ],
                    self::lane($total, $now, new Cell('All exceptions'), []),
                    $lanes,
                    'Per ' . DetailFigures::interval($timelines->bucketSeconds),
                    $timelines->lastBucket,
                    $timelines->bucketSeconds,
                    max(1, $timelines->length),
                    max(0, \count($classes) - self::LIMIT),
                    'class',
                    'classes',
                ),
            ],
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Exception, seriesMetric: Metric::EXCEPTION_COUNT));
        $count = $report->totals[Metric::EXCEPTION_COUNT]->count ?? 0;
        $columns = self::cardColumns();
        $sort = $context->sort($this->id(), $columns, 'count');
        $row = static fn(ReportRow $class): Row => self::row($class, $context->now, new Cell($class->key, kind: 'code'));
        $others = $report->other === null ? [] : [self::row($report->other, $context->now, new Cell(self::OTHER_EXCEPTIONS), muted: true)];
        $classes = self::classCount($report->keyCount, $report->other !== null);

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            $context->tone($this->id()),
            [[DigestFigure::curved($this->digestTitle(), $count, $report->series, self::DEFINITION, $count > 0 ? 'bad' : null)]],
            empty: $report->rows === [] && $others === [],
            none: 'No exception',
            table: DigestTable::of($columns, array_map($row, \array_slice(self::sorted($report->rows, $sort->sort, $sort->direction), 0, Digest::MAX_LINES)), $others, $sort),
            far: $count > 0 ? $classes . ($classes === '1' ? ' class' : ' classes') : null,
        );
    }

    /** @return list<Column> */
    private static function cardColumns(): array
    {
        return [
            new Column('exception', 'Exception', false),
            new Column('count', 'Count', sort: 'count'),
            new Column('last', 'Last seen', sort: 'last'),
        ];
    }

    private static function classCount(int $classes, bool $other): string
    {
        return Format::number($classes + ($other ? 1 : 0)) . ($other ? '+' : '');
    }

    /**
     * @param non-empty-list<KeyTimeline> $classes
     */
    private static function total(array $classes): KeyTimeline
    {
        $counts = [];
        $last = 0.0;

        foreach ($classes as $class) {
            $last = max($last, $class->max);

            foreach ($class->counts as $rank => $count) {
                $counts[$rank] = ($counts[$rank] ?? 0) + $count;
            }
        }

        return new KeyTimeline('', '', $counts, $last);
    }

    /** @return list<Figure> */
    private static function figures(KeyTimeline $total, int $classes, bool $other, ?Totals $before, Period $period, int $now): array
    {
        $count = $total->count();
        $previous = $before === null ? null : $before->types[Metric::EXCEPTION_COUNT]->count ?? 0;
        $stretch = match ($period) {
            Period::OneHour => 'hour before',
            Period::SixHours => '6 hours before',
            Period::OneDay => '24 hours before',
            Period::SevenDays => '7 days before',
        };
        $change = $previous === null || $previous < 1 ? 0 : (int) round(abs($count - $previous) * 100 / $previous);
        $more = $count > $previous;

        return [
            new Figure(
                'Exceptions',
                Format::number($count),
                $change > 0 ? Format::number($change) . ' % ' . ($more ? 'more' : 'fewer') . ' than the ' . $stretch . '.' : self::DEFINITION,
                $change > 0 ? new Mark($more ? 'bad' : 'ok', ($more ? '↑ ' : '↓ ') . Format::number($change) . ' %') : null,
            ),
            ...($previous === null ? [] : [new Figure(ucfirst($stretch), Format::number($previous), 'What the ' . $stretch . ' counted.')]),
            new Figure('Classes', self::classCount($classes, $other), self::CLASSES),
            new Figure('Last one', Format::ago((int) $total->max, $now), self::LAST),
        ];
    }

    /**
     * @param list<KeyTimeline> $where
     */
    private static function origins(array $where, int $total): ShareBar
    {
        $counts = array_fill_keys(array_keys(self::ORIGINS), 0);

        foreach ($where as $place) {
            $type = EntryPointKey::parse($place->key)->unitType ?? '';

            if (isset($counts[$type])) {
                $counts[$type] += $place->count();
            }
        }

        $parts = [];

        foreach (self::ORIGINS as $type => [$kind, $label]) {
            $parts[] = new SharePart($kind, $label, $counts[$type], Format::number($counts[$type]));
        }

        $rest = $total - array_sum($counts);

        if ($rest > 0) {
            $parts[] = new SharePart('free', 'Other', $rest, Format::number($rest), 'Where the entry point was not kept.');
        }

        return new ShareBar('Exceptions by entry point', $parts, 'info');
    }

    /**
     * @param list<KeyTimeline> $where
     *
     * @return array<string, list<array{KeyTimeline, EntryPointKey}>> class => its places, the most counted first
     */
    private static function places(array $where): array
    {
        $places = [];

        foreach (\array_slice(self::sorted($where, 'count', 'desc'), 0, self::PLACES) as $place) {
            $key = EntryPointKey::parse($place->key);

            if ($key !== null) {
                $places[$key->subject][] = [$place, $key];
            }
        }

        return $places;
    }

    /** @param array<string, string> $attributes */
    private static function lane(KeyTimeline $key, int $now, Cell $name, array $attributes, bool $muted = false, bool $nested = false, bool $new = false): Lane
    {
        $count = $key->count();

        return new Lane($key->hash, [
            'exception' => $name,
            'count' => new Cell(Format::number($count)),
            'last' => new Cell(Format::ago((int) $key->max, $now)),
        ], $key->counts, $attributes + ['data-jm-count' => (string) $count], $nested, $muted, $new ? new Mark('info', 'New') : null, $new ? 'Not seen in the days kept before.' : null);
    }

    private static function row(ReportRow $row, int $now, Cell $exception, bool $muted = false): Row
    {
        return new Row($row->hash, [
            'exception' => $exception,
            'count' => new Cell(Format::number($row->count(Metric::EXCEPTION_COUNT))),
            'last' => new Cell(Format::ago((int) $row->max(Metric::EXCEPTION_COUNT), $now)),
        ], ['data-jm-count' => (string) $row->count(Metric::EXCEPTION_COUNT)], $muted);
    }

    /**
     * @template T of ReportRow|KeyTimeline
     *
     * @param list<T> $rows
     *
     * @return list<T>
     */
    private static function sorted(array $rows, string $sort, string $direction): array
    {
        $sign = $direction === 'asc' ? 1 : -1;
        $count = static fn(ReportRow|KeyTimeline $row): int => $row instanceof ReportRow ? $row->count(Metric::EXCEPTION_COUNT) : $row->count();
        $last = static fn(ReportRow|KeyTimeline $row): float => $row instanceof ReportRow ? $row->max(Metric::EXCEPTION_COUNT) : $row->max;

        usort($rows, static fn(ReportRow|KeyTimeline $a, ReportRow|KeyTimeline $b): int => $sign * match ($sort) {
            'class' => strcmp($a->key, $b->key),
            'last' => $last($a) <=> $last($b),
            default => $count($a) <=> $count($b),
        } ?: $count($b) <=> $count($a) ?: strcmp($a->key, $b->key));

        return $rows;
    }
}
