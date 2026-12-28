<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Family;
use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Percentile;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\BlockSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\RaisedChecks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\Screen\DetailFigures;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestTable;
use Jmonitor\JmonitorBundle\Dashboard\View\FaceItem;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\Pulse;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * Duration figures are -1 for a class that no worker handled in the period, which sorts it below every handled one.
 *
 * @phpstan-type Message array{row: ReportRow, sent: int, handled: int, avg: float, p95: float, failed: int, retried: int, last: int}
 */
final class MessagesSection implements SectionInterface, BlockSourceInterface, DigestPartInterface
{
    private const LIMIT = 50;
    private const NONE = '—';
    private const OTHER_MESSAGES = 'Other messages';
    private const CHECK = 'messages.failed';

    private const HANDLED = 'Times a worker handled a message, failed and retried attempts included.';
    private const SENT = 'Messages put in a transport. Above Handled, the workers do not keep up.';
    private const FAILED = 'Messages that failed for good, without a retry left.';
    private const RETRIED = 'Attempts that failed and were tried again.';

    /**
     * @param bool                  $messenger whether Messenger is enabled
     * @param ?BlockSourceInterface $queues    null when the queues are not counted
     */
    public function __construct(
        private readonly bool $messenger,
        private readonly bool $recorded,
        private readonly ?BlockSourceInterface $queues,
        private readonly ApplicationChecks $checks,
        private readonly LastRuns $lastRuns = new LastRuns(),
    ) {}

    public function id(): string
    {
        return 'messages';
    }

    public function title(): string
    {
        return 'Messages';
    }

    public function isAvailable(): bool
    {
        return $this->messenger && ($this->recorded || $this->queues !== null);
    }

    public function sorts(): array
    {
        return [
            'handled' => 'desc',
            'message' => 'asc',
            'sent' => 'desc',
            'avg' => 'desc',
            'p95' => 'desc',
            'last' => 'desc',
            'problems' => 'desc',
        ];
    }

    public function blocks(ScreenRequest $request): array
    {
        return $this->queues?->blocks($request) ?? [];
    }

    public function build(ReaderInterface $reader, Period $period, int $now, string $sort, string $direction, RaisedChecks $raised): ScreenView
    {
        if (!$this->recorded) {
            return new ScreenView();
        }

        $report = $reader->read(new ReportQuery($period, $now, Family::Message));

        $messages = self::sorted($this->all($reader, $period, $now, $report), $sort, $direction);
        $shown = \array_slice($messages, 0, self::LIMIT);
        $other = $report->other === null ? [] : [$this->message($report->other)];
        $pulses = Pulses::read($reader, $period, $now, [Metric::MESSAGE_DURATION, Metric::MESSAGE_FAILED, Metric::MESSAGE_RETRIED], array_map(static fn(array $message): string => $message['row']->hash, [...$shown, ...$other]));
        $pulse = fn(array $message): Pulse => $pulses->of([$message['row']->hash], Metric::MESSAGE_DURATION, false, ['handled', 'handled'], $this->problems(), 'Handled');
        $rows = [
            ...array_map(static fn(array $message): Row => self::row($message, $now, pulse: $pulse($message)), $shown),
            ...array_map(static fn(array $message): Row => self::row($message, $now, true, $pulse($message)), $other),
        ];
        $flow = $this->flow($reader, $period, $now, $report);

        return new ScreenView(
            tables: [new Table('messages', 'Messages', [
                new Column('message', 'Message', false, 'message'),
                new Column('track', 'Activity', false, scale: $pulses->scale([
                    'bar' => 'Handled per ' . $pulses->interval(),
                    ...$this->problemKeys(),
                ])),
                new Column('sent', 'Sent', sort: 'sent', definition: 'Messages put in a transport.'),
                new Column('handled', 'Handled', sort: 'handled', definition: self::HANDLED),
                new Column('avg', 'Avg', sort: 'avg'),
                new Column('p95', 'p95', sort: 'p95', definition: '95 % of the messages are faster.'),
                new Column('last', 'Last run', sort: 'last', definition: 'When a worker last handled one.'),
                new Column('split', 'Where the average goes', false, legend: true),
                new Column('problems', 'Problems', false, 'problems'),
            ], $rows, max(0, \count($messages) - self::LIMIT), 'message', titled: false, wide: true)],
            tiles: $this->tiles($report),
            detail: $flow === null ? [] : [$flow],
        );
    }

    /** @return array<string, array{'warn'|'bad', string}> metric type => the tone and the word of what goes wrong with a message, the worst first */
    private function problems(): array
    {
        return [
            ...($this->checks->isIgnored(self::CHECK) ? [] : [Metric::MESSAGE_FAILED => ['bad', 'failed']]),
            Metric::MESSAGE_RETRIED => ['warn', 'retried'],
        ];
    }

    /** @return array<'warn'|'bad', string> the word of each tone, the worst last */
    private function problemKeys(): array
    {
        return array_reverse(array_map(static fn(array $problem): string => ucfirst($problem[1]), array_column($this->problems(), null, 0)));
    }

    /** What was sent beside what the workers handled, bucket by bucket: null when nothing was. */
    private function flow(ReaderInterface $reader, Period $period, int $now, Report $report): ?DetailCard
    {
        $count = static fn(string $type): int => $report->totals[$type]->count ?? 0;

        if ($count(Metric::MESSAGE_SENT) + $count(Metric::MESSAGE_DURATION) === 0) {
            return null;
        }

        $timeline = $reader->timeline($period, $now, [Metric::MESSAGE_SENT, Metric::MESSAGE_DURATION, ...array_keys($this->problems())]);
        $interval = DetailFigures::interval($timeline->bucketSeconds);
        $sent = $timeline->counts(Metric::MESSAGE_SENT);
        $last = \count($sent) - 1;
        $peak = max([0, ...$sent]);
        $fullest = (int) array_search($peak, array_reverse($sent, true), true);
        $marks = [];

        for ($rank = 0; $rank <= $last; ++$rank) {
            $told = [];

            foreach ($this->problems() as $type => [$tone, $word]) {
                $failed = $timeline->at($type, $rank)->count ?? 0;

                if ($failed > 0) {
                    $told[] = Format::number($failed) . ' ' . $word;
                    $marks[$rank] ??= ['tone' => $tone, 'text' => ''];
                }
            }

            if (isset($marks[$rank])) {
                $marks[$rank]['text'] = implode(' · ', $told);
            }
        }

        $failed = $count(Metric::MESSAGE_FAILED);
        $retried = $count(Metric::MESSAGE_RETRIED);

        return new DetailCard('messages-flow', 'Messages sent and handled', [
            new DetailZone([
                new BigValue('Handled', Format::number($count(Metric::MESSAGE_DURATION)), labelled: true, hint: self::HANDLED),
                new FigureList([
                    new Figure('Sent', Format::number($count(Metric::MESSAGE_SENT)), self::SENT),
                    new Figure('Peak', Format::number($peak) . ' sent', 'The most messages sent in one ' . $interval . '.', detail: $peak === 0 ? null : DetailFigures::bucketAge($timeline->lastBucket, $timeline->bucketSeconds, $last - $fullest, $now)),
                    new Figure('Failed', Format::number($failed), self::FAILED, badge: $failed > 0 ? $this->checks->severity(self::CHECK)?->tone() : null),
                    new Figure('Retried', Format::number($retried), self::RETRIED, badge: $retried > 0 ? 'warn' : null),
                ]),
            ]),
            new DetailZone([new Plot(
                'messages-flow',
                'Messages sent and handled',
                Plot::LINES,
                [
                    new PlotSeries('handled', 'Handled', $timeline->counts(Metric::MESSAGE_DURATION), filled: true),
                    new PlotSeries('sent', 'Sent', $sent),
                ],
                $timeline->lastBucket,
                $timeline->bucketSeconds,
                problems: $marks,
                problemKeys: $this->problemKeys(),
            )], weight: 3),
        ], hint: 'Messages put in a transport and messages a worker handled, per ' . $interval . '.');
    }

    public function hasDigest(): bool
    {
        return $this->recorded;
    }

    public function digestFace(): string
    {
        return DigestFace::LINES;
    }

    public function digestPart(DigestContext $context, string $card): DigestPart
    {
        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Message));
        $columns = [
            new Column('name', $this->title(), false),
            new Column('last', 'Last run', sort: 'last'),
            new Column('runs', 'Runs', sort: 'runs', definition: self::HANDLED),
            new Column('avg', 'Avg', sort: 'avg'),
            new Column('problems', 'Problems', false, 'problems'),
        ];
        $sort = $context->sort($card, $columns, 'problems');
        $messages = self::sorted($this->all($context->reader, $context->period, $context->now, $report), $sort->sort === 'runs' ? 'handled' : $sort->sort, $sort->direction, 'handled');
        $tiles = $this->tiles($report);
        $table = DigestTable::of(
            $columns,
            array_map(static fn(array $message): Row => self::digestRow($message, $context->now), $messages),
            $report->other === null ? [] : [self::digestRow($this->message($report->other), $context->now, true)],
            $sort,
            'runs',
            followed: false,
        );
        $shown = \in_array($sort->sort, ['avg', 'last'], true) ? $sort->sort : 'runs';

        return new DigestPart(
            $table,
            $report->rows === [] && $report->other === null,
            $tiles,
            new DigestFace(
                $this->digestFace(),
                array_map(static fn(Row $row): FaceItem => FaceItem::of($row, 'name', $shown), $table->rows ?? []),
                $table === null ? null : DigestFigure::ofTile($tiles, 'Handled')->value,
                'handled',
            ),
        );
    }

    /** @param Message $message */
    private static function digestRow(array $message, int $now, bool $other = false): Row
    {
        $cells = self::row($message, $now, $other)->cells;

        return new Row($message['row']->hash, ['name' => $cells['message'], 'runs' => $cells['handled']] + $cells, muted: $other);
    }

    /** @return list<Message> those of the period, then those handled before it */
    private function all(ReaderInterface $reader, Period $period, int $now, Report $report): array
    {
        $last = [];
        $messages = [];
        $kept = $this->lastRuns->read($reader, $period, $now, Family::Message, $report, [Metric::MESSAGE_LAST_RUN])->rows;

        foreach ($kept as $row) {
            $last[$row->hash] = (int) $row->max(Metric::MESSAGE_LAST_RUN);
        }

        foreach ([...$report->rows, ...$kept] as $row) {
            $messages[$row->hash] ??= ['last' => $last[$row->hash] ?? 0] + $this->message($row);
        }

        return array_values($messages);
    }

    /** @return list<Tile> */
    private function tiles(Report $report): array
    {
        $failed = $report->totals[Metric::MESSAGE_FAILED]->count ?? 0;
        $severity = $failed > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Sent', Format::number($report->totals[Metric::MESSAGE_SENT]->count ?? 0), self::SENT),
            new Tile('Handled', Format::number($report->totals[Metric::MESSAGE_DURATION]->count ?? 0), self::HANDLED),
            new Tile(
                'Failed',
                Format::number($failed),
                self::FAILED,
                $severity === null ? null : new Tag($severity->label(), $severity->tone()),
                sort: $severity === null ? null : $this->id() . '.problems',
                table: $severity === null ? null : 'messages',
                check: $this->checks->line(self::CHECK, $failed),
            ),
        ];
    }

    /** @return Message */
    private function message(ReportRow $row): array
    {
        $handled = $row->count(Metric::MESSAGE_DURATION);

        return [
            'row' => $row,
            'sent' => $row->count(Metric::MESSAGE_SENT),
            'handled' => $handled,
            'avg' => $handled === 0 ? -1.0 : $row->sum(Metric::MESSAGE_DURATION) / $handled,
            'p95' => $handled === 0 ? -1.0 : Percentile::estimate($row->countsByPrefix(Metric::MESSAGE_DURATION_LE_PREFIX), 0.95, $row->max(Metric::MESSAGE_DURATION)),
            'failed' => $this->checks->isIgnored(self::CHECK) ? 0 : $row->count(Metric::MESSAGE_FAILED),
            'retried' => $row->count(Metric::MESSAGE_RETRIED),
            'last' => (int) $row->max(Metric::MESSAGE_LAST_RUN),
        ];
    }

    /** @param Message $message */
    private static function row(array $message, int $now, bool $other = false, ?Pulse $pulse = null): Row
    {
        $handled = $message['handled'] > 0;
        $duration = static fn(float $ms): Cell => $handled ? new Cell(Format::duration($ms)) : new Cell(self::NONE, 'zero');

        return new Row($message['row']->hash, [
            'message' => $other ? new Cell(self::OTHER_MESSAGES) : new Cell($message['row']->key, kind: 'code'),
            ...($pulse === null ? [] : ['track' => Cell::pulse($pulse)]),
            'sent' => new Cell(Format::number($message['sent'])),
            'handled' => new Cell(Format::number($message['handled']), $handled ? null : 'zero'),
            'avg' => $duration($message['avg']),
            'p95' => $duration($message['p95']),
            'last' => $message['last'] === 0 ? new Cell(self::NONE, 'zero') : new Cell(Format::ago($message['last'], $now)),
            'split' => $handled ? self::split($message['row'], $message['handled'], $message['avg']) : new Cell(''),
            'problems' => Cell::tags(self::tags($message)),
        ], [
            'data-jm-message' => $message['row']->key,
            'data-jm-handled' => (string) $message['handled'],
            'data-jm-sent' => (string) $message['sent'],
        ], $other);
    }

    private static function split(ReportRow $row, int $handled, float $average): Cell
    {
        return Cell::averageSplit($average, $row->sum(Metric::MESSAGE_SQL_TIME) / $handled, $row->sum(Metric::MESSAGE_HTTP_TIME) / $handled);
    }

    /**
     * @param Message $message
     *
     * @return list<Tag>
     */
    private static function tags(array $message): array
    {
        $tags = [];

        if ($message['failed'] > 0) {
            $tags[] = new Tag(Format::number($message['failed']) . ' failed', 'bad', 'exceptions');
        }

        if ($message['retried'] > 0) {
            $tags[] = new Tag(Format::number($message['retried']) . ' retried', 'warn');
        }

        return $tags;
    }

    /**
     * @param list<Message>    $messages
     * @param 'handled'|'last' $then     what orders those the sort leaves equal, the largest first
     *
     * @return list<Message>
     */
    private static function sorted(array $messages, string $sort, string $direction, string $then = 'last'): array
    {
        $sign = $direction === 'asc' ? 1 : -1;

        usort($messages, static fn(array $a, array $b): int => $sign * match ($sort) {
            'message' => strcmp($a['row']->key, $b['row']->key),
            'sent', 'avg', 'p95', 'last' => $a[$sort] <=> $b[$sort],
            'problems' => [$a['failed'], $a['retried']] <=> [$b['failed'], $b['retried']],
            default => $a['handled'] <=> $b['handled'],
        } ?: $b[$then] <=> $a[$then] ?: strcmp($a['row']->key, $b['row']->key));

        return $messages;
    }
}
