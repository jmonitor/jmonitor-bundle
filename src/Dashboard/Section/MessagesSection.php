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
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFigure;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Recording\Entry;
use Jmonitor\JmonitorBundle\Storage\Read\Report;
use Jmonitor\JmonitorBundle\Storage\Read\ReportQuery;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * Duration figures are -1 for a class that was only sent, which sorts it below every handled one.
 *
 * @phpstan-type Message array{row: ReportRow, sent: int, handled: int, avg: float, p95: float, failed: int, retried: int}
 */
final class MessagesSection implements SectionInterface, BlockSourceInterface, DigestPartInterface
{
    private const LIMIT = 50;
    private const NONE = '—';
    private const OTHER_MESSAGES = 'Other messages';
    private const CHECK = 'messages.failed';

    /** @var array<string, string> the label of a tile => the one of its figure on the card */
    private const FIGURES = ['Sent' => 'Messages sent', 'Handled' => 'Handled', 'Failed' => 'Failed'];

    private const HANDLED = 'Times a worker handled a message, failed and retried attempts included.';

    /**
     * @param bool                  $messenger whether Messenger is enabled
     * @param ?BlockSourceInterface $queues    null when the queues are not counted
     */
    public function __construct(
        private readonly bool $messenger,
        private readonly bool $recorded,
        private readonly ?BlockSourceInterface $queues,
        private readonly ApplicationChecks $checks,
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

        $messages = self::sorted(array_map(self::message(...), $report->rows), $sort, $direction);
        $rows = array_map(self::row(...), \array_slice($messages, 0, self::LIMIT));
        if ($report->other !== null) {
            $rows[] = self::row(self::message($report->other), true);
        }

        return new ScreenView(
            tables: [new Table('messages', 'Messages', [
                new Column('message', 'Message', false, 'message'),
                new Column('sent', 'Sent', sort: 'sent', definition: 'Messages put in a transport.'),
                new Column('handled', 'Handled', sort: 'handled', definition: self::HANDLED),
                new Column('avg', 'Avg', sort: 'avg'),
                new Column('p95', 'p95', sort: 'p95', definition: '95 % of the messages are faster.'),
                new Column('split', 'Where the average goes', false, legend: true),
                new Column('problems', 'Problems', false, 'problems'),
            ], $rows, max(0, \count($messages) - self::LIMIT), 'message', titled: false, wide: true)],
            tiles: $this->tiles($report),
        );
    }

    public function digestFigures(): array
    {
        return $this->recorded ? array_values(self::FIGURES) : [];
    }

    public function digestPart(DigestContext $context): ?DigestPart
    {
        if (!$this->recorded) {
            return null;
        }

        $report = $context->reader->read(new ReportQuery($context->period, $context->now, Family::Message));
        $tiles = $this->tiles($report);

        return new DigestPart(
            array_map(static fn(string $tile, string $label): DigestFigure => DigestFigure::ofTile($tiles, $tile, $label), array_keys(self::FIGURES), array_values(self::FIGURES)),
            array_map(static fn(ReportRow $row): DigestRun => self::run($row), $report->rows),
            $report->other === null ? null : self::run($report->other, true),
            $report->rows === [] && $report->other === null,
            $tiles,
        );
    }

    private static function run(ReportRow $row, bool $other = false): DigestRun
    {
        $message = self::message($row);

        return new DigestRun(
            $row->hash,
            $other ? new Cell(self::OTHER_MESSAGES) : Cell::entryPoint(Entry::TYPE_MESSAGE, $row->key),
            $message['handled'],
            $message['avg'],
            self::tags($message),
            $message['failed'],
            $message['retried'],
        );
    }

    /** @return list<Tile> */
    private function tiles(Report $report): array
    {
        $failed = $report->totals[Metric::MESSAGE_FAILED]->count ?? 0;
        $severity = $failed > 0 ? $this->checks->severity(self::CHECK) : null;

        return [
            new Tile('Sent', Format::number($report->totals[Metric::MESSAGE_SENT]->count ?? 0), 'Messages put in a transport. Above Handled, the workers do not keep up.'),
            new Tile('Handled', Format::number($report->totals[Metric::MESSAGE_DURATION]->count ?? 0), self::HANDLED),
            new Tile(
                'Failed',
                Format::number($failed),
                'Messages that failed for good, without a retry left.',
                $severity === null ? null : new Tag($severity->label(), $severity->tone()),
                sort: $severity === null ? null : $this->id() . '.problems',
                table: $severity === null ? null : 'messages',
                check: $this->checks->line(self::CHECK, $failed),
            ),
        ];
    }

    /** @return Message */
    private static function message(ReportRow $row): array
    {
        $handled = $row->count(Metric::MESSAGE_DURATION);

        return [
            'row' => $row,
            'sent' => $row->count(Metric::MESSAGE_SENT),
            'handled' => $handled,
            'avg' => $handled === 0 ? -1.0 : $row->sum(Metric::MESSAGE_DURATION) / $handled,
            'p95' => $handled === 0 ? -1.0 : Percentile::estimate($row->countsByPrefix(Metric::MESSAGE_DURATION_LE_PREFIX), 0.95, $row->max(Metric::MESSAGE_DURATION)),
            'failed' => $row->count(Metric::MESSAGE_FAILED),
            'retried' => $row->count(Metric::MESSAGE_RETRIED),
        ];
    }

    /** @param Message $message */
    private static function row(array $message, bool $other = false): Row
    {
        $handled = $message['handled'] > 0;
        $duration = static fn(float $ms): Cell => $handled ? new Cell(Format::duration($ms)) : new Cell(self::NONE, 'zero');

        return new Row($message['row']->hash, [
            'message' => $other ? new Cell(self::OTHER_MESSAGES) : new Cell($message['row']->key, kind: 'code'),
            'sent' => new Cell(Format::number($message['sent'])),
            'handled' => new Cell(Format::number($message['handled'])),
            'avg' => $duration($message['avg']),
            'p95' => $duration($message['p95']),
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
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    private static function sorted(array $messages, string $sort, string $direction): array
    {
        $sign = $direction === 'asc' ? 1 : -1;

        usort($messages, static fn(array $a, array $b): int => $sign * match ($sort) {
            'message' => strcmp($a['row']->key, $b['row']->key),
            'sent', 'avg', 'p95' => $a[$sort] <=> $b[$sort],
            'problems' => [$a['failed'], $a['retried']] <=> [$b['failed'], $b['retried']],
            default => $a['handled'] <=> $b['handled'],
        } ?: strcmp($a['row']->key, $b['row']->key));

        return $messages;
    }
}
