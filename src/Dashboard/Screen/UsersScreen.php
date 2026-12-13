<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\StorageScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\CheckLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\Digest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestLine;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class UsersScreen implements StorageScreenInterface, DigestSourceInterface
{
    private const LIMIT = 50;
    private const SERVER_ERRORS = 'requests.server_errors';
    private const SLOW = 'requests.slow';

    /** @var array<string, array{string, 'count'|'sum'|'max'|'avg'}> sort id => sort metric and field */
    private const SORTS = [
        'requests' => [Metric::USER_DURATION, 'count'],
        'avg' => [Metric::USER_DURATION, 'avg'],
        'problems' => [Metric::USER_ERROR, 'count'],
        'slow' => [Metric::USER_SLOW, 'count'],
    ];

    public function __construct(
        private readonly bool $available,
        private readonly ApplicationChecks $checks,
        private readonly int $slowThresholdMs,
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
        $sort = isset(self::SORTS[$sort]) ? $sort : 'requests';
        $descending = $direction !== 'asc';
        [$metric, $field] = self::SORTS[$sort];
        $report = $reader->read(new ReportQuery($period, $now, Family::User, $metric, $field, $descending, self::LIMIT));

        $listed = match ($sort) {
            'problems' => self::byProblems($report->rows, $descending, false),
            'slow' => self::byProblems($report->rows, $descending, true),
            default => $report->rows,
        };
        $shown = [...$listed, ...($report->other === null ? [] : [$report->other])];

        if ($shown === []) {
            return new ScreenView(tables: [self::table([], 0)], tiles: $this->tiles(new Report(), null));
        }

        $raised = $this->checks->raised($reader, $period, $now, [Metric::REQUEST_DURATION]);
        $largest = max(array_map(static fn(ReportRow $row): int => $row->count(Metric::USER_DURATION), $shown));
        $rows = array_map(static fn(ReportRow $row): Row => self::row($row, $largest, $row === $report->other), $shown);

        return new ScreenView(
            tables: [self::table($rows, max(0, $report->keyCount - \count($report->rows)))],
            raised: $raised,
            tiles: $this->tiles($report, $raised->total(Metric::REQUEST_DURATION)?->count),
        );
    }

    public function digest(DigestContext $context): Digest
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::User, Metric::USER_DURATION, 'count', true, Family::User->cap()));
        $users = $report->rows;
        $rank = static fn(ReportRow $row): array => [$row->count(Metric::USER_ERROR), $row->count(Metric::USER_SLOW), $row->count(Metric::USER_DURATION)];

        usort($users, static fn(ReportRow $a, ReportRow $b): int => $rank($b) <=> $rank($a) ?: strcmp($a->key, $b->key));

        $tiles = $this->tiles($report, null);
        $line = static fn(ReportRow $row, Cell $name): DigestLine => DigestLine::of($name, self::tags($row), Format::number($row->count(Metric::USER_DURATION)), 'requests');
        $lines = array_map(static fn(ReportRow $row): DigestLine => $line($row, Cell::user($row->key)), \array_slice($users, 0, Digest::MAX_LINES));

        if ($lines === [] && $report->other !== null) {
            $lines = [$line($report->other, new Cell('Other users'))];
        }

        return new Digest(
            $this->id(),
            $this->digestTitle(),
            Tile::worstTone(array_map(static fn(Tile $tile): ?CheckLine => $tile->check, $tiles)),
            [],
            $lines,
            $report->rows === [] && $report->other === null,
            top: \count($users) > Digest::MAX_LINES || ($users !== [] && $report->other !== null) ? Digest::MAX_LINES : null,
            none: 'No signed-in user',
        );
    }

    /** @param list<Row> $rows */
    private static function table(array $rows, int $remaining): Table
    {
        return new Table('users', 'Users', [
            new Column('user', 'User', false),
            new Column('requests', 'Requests', sort: 'requests'),
            new Column('avg', 'Avg', sort: 'avg', definition: 'The mean response time of their requests.'),
            new Column('problems', 'Problems', false, 'problems'),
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
            $this->problem('Server errors', $report->totals[Metric::USER_ERROR]->count ?? 0, 'Responses with a 5xx status sent to a signed-in user.', self::SERVER_ERRORS, 'problems'),
            $this->problem('Slow requests', $report->totals[Metric::USER_SLOW]->count ?? 0, 'Requests of a signed-in user that took ' . Format::duration($this->slowThresholdMs) . ' or more.', self::SLOW, 'slow'),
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

    private static function row(ReportRow $row, int $largest, bool $other): Row
    {
        $count = $row->count(Metric::USER_DURATION);

        return new Row($row->hash, [
            'user' => $other ? new Cell('Other users') : Cell::user($row->key),
            'requests' => Cell::bar(Format::number($count), $largest > 0 ? $count / $largest : 0.0),
            'avg' => new Cell(Format::duration($count === 0 ? 0 : $row->sum(Metric::USER_DURATION) / $count)),
            'problems' => Cell::tags(self::tags($row)),
        ], [
            'data-jm-user' => $row->key,
            'data-jm-requests' => (string) $count,
        ], $other);
    }

    /** @return list<Tag> */
    private static function tags(ReportRow $row): array
    {
        $tags = [];

        if ($row->count(Metric::USER_ERROR) > 0) {
            $tags[] = new Tag(Format::number($row->count(Metric::USER_ERROR)) . ' × 5xx', 'bad', 'exceptions');
        }

        if ($row->count(Metric::USER_SLOW) > 0) {
            $tags[] = new Tag(Format::number($row->count(Metric::USER_SLOW)) . ' slow', 'warn');
        }

        return $tags;
    }

    /**
     * @param list<ReportRow> $rows
     *
     * @return list<ReportRow>
     */
    private static function byProblems(array $rows, bool $descending, bool $slowFirst): array
    {
        $sign = $descending ? -1 : 1;
        $problems = $slowFirst
            ? static fn(ReportRow $row): array => [$row->count(Metric::USER_SLOW), $row->count(Metric::USER_ERROR)]
            : static fn(ReportRow $row): array => [$row->count(Metric::USER_ERROR), $row->count(Metric::USER_SLOW)];

        usort($rows, static fn(ReportRow $a, ReportRow $b): int => $sign * ($problems($a) <=> $problems($b)) ?: strcmp($a->key, $b->key));

        return $rows;
    }
}
