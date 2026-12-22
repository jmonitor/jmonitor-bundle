<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailNote;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\NameList;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use Symfony\Component\Clock\MockClock;

trait DescribesSections
{
    private const NBSP = "\u{00A0}";

    /**
     * Each section as a line.
     *
     * @param list<FigureBox|Notice|Table> $sections
     *
     * @return list<array<mixed>>
     */
    private static function describe(array $sections): array
    {
        return array_map(static fn(FigureBox|Notice|Table $section): array => match (true) {
            $section instanceof Notice => ['notice', $section->tone, $section->title, $section->text],
            $section instanceof Table => ['table', $section->title, array_map(static fn(Row $row): string => implode(' | ', array_map(static fn(Cell $cell): string => $cell->text, $row->cells)), $section->rows)],
            default => ['reading', $section->title],
        }, $sections);
    }

    /**
     * A row of cards is written as the keys of its cards.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     *
     * @return list<string>
     */
    private static function titles(array $sections): array
    {
        return array_map(static fn(FigureBox|Notice|Table|DetailRow $section): string => match (true) {
            $section instanceof Notice => 'notice: ' . $section->title,
            $section instanceof FigureBox => 'reading',
            $section instanceof DetailRow => 'cards: ' . implode(', ', array_map(static fn(DetailCard $card): string => $card->key, self::detailCards([$section]))),
            default => $section->title,
        }, $sections);
    }

    /**
     * @param list<FigureBox|Notice|Table|DetailRow> $sections
     *
     * @return array<string, array{string, ?string, ?string}> title of a table or key of a card => text, tone and reason, over those that carry an age
     */
    private static function ages(array $sections): array
    {
        $ages = [];

        foreach ($sections as $section) {
            if ($section instanceof Table && $section->age !== null) {
                $ages[$section->title] = [$section->age->text, $section->age->tone, $section->age->reason];
            }
        }

        foreach (self::detailCards($sections) as $card) {
            if ($card->age !== null) {
                $ages[$card->key] = [$card->age->text, $card->age->tone, $card->age->reason];
            }
        }

        return $ages;
    }

    /**
     * Each card of the rows, by its key, in their order: its title, the words of its head and its values. A gauge is
     * written "value (tone, word, detail)", a share bar "label count | label count (tone)", followed by its tick as
     * " ¦ label count [mark]", a value in a badge "value {tone}", a value with what it is made of "value (detail)", a
     * marked value "value [mark]", a value beside the recommended one "value → recommended", the names of a list or
     * of a tab as a list.
     *
     * @param list<mixed> $sections
     *
     * @return array<string, array{string, list<string>, array<string, string|list<string>>}>
     */
    private static function cards(array $sections): array
    {
        $cards = [];

        foreach (self::detailCards($sections) as $card) {
            $values = [];

            foreach ($card->zones as $zone) {
                $values += self::partValues($zone->parts, 'names');
            }

            foreach ($card->tabs as $tab) {
                $values += self::partValues($tab->parts, $tab->title . ($tab->count === null ? '' : ' (' . $tab->count . ')'));
            }

            $cards[$card->key] = [
                $card->title,
                array_map(static fn(ValueBadge $badge): string => $badge->text . ($badge->tone === null ? '' : ' {' . $badge->tone . '}'), $card->badges),
                $values,
            ];
        }

        return $cards;
    }

    /**
     * @param list<mixed> $sections
     *
     * @return array<string, ?string> "card / label" => hint, over the gauges and the figures of the cards
     */
    private static function cardHints(array $sections): array
    {
        $hints = [];

        foreach (self::detailCards($sections) as $card) {
            $parts = array_merge(...array_map(static fn(DetailZone|DetailTab $holder): array => $holder->parts, [...$card->zones, ...$card->tabs]));

            foreach ($parts as $part) {
                if ($part instanceof Gauge || $part instanceof BigValue) {
                    $hints[$card->key . ' / ' . $part->label] = $part->hint;
                } elseif ($part instanceof ShareBar) {
                    $hints[$card->key . ' / ' . $part->label] = $part->hint;

                    foreach ([...$part->parts, ...($part->tick === null ? [] : [$part->tick])] as $share) {
                        $hints[$card->key . ' / ' . $part->label . ' / ' . $share->label] = $share->hint;
                    }
                } elseif ($part instanceof FigureList) {
                    foreach ($part->figures as $figure) {
                        $hints[$card->key . ' / ' . $figure->label] = $figure->hint;
                    }
                }
            }
        }

        return $hints;
    }

    /**
     * @param list<mixed> $sections
     *
     * @return list<DetailCard>
     */
    private static function detailCards(array $sections): array
    {
        $cards = [];

        foreach ($sections as $section) {
            foreach ($section instanceof DetailRow ? $section->items : [] as $item) {
                array_push($cards, ...($item instanceof DetailColumn ? $item->cards : [$item]));
            }
        }

        return $cards;
    }

    /**
     * @param list<Gauge|FigureList|BigValue|NameList|DetailNote|ShareBar> $parts
     *
     * @return array<string, string|list<string>>
     */
    private static function partValues(array $parts, string $names): array
    {
        $values = [];

        foreach ($parts as $part) {
            if ($part instanceof Gauge) {
                $values[$part->label] = sprintf('%s (%s)', $part->value, implode(', ', array_filter([$part->tone, $part->word, $part->detail], static fn(?string $text): bool => $text !== null)));
            } elseif ($part instanceof FigureList) {
                foreach ($part->figures as $figure) {
                    $values[$figure->label] = $figure->value . ($figure->badge === null ? '' : ' {' . $figure->badge . '}') . ($figure->detail === null ? '' : ' (' . $figure->detail . ')') . ($figure->mark === null ? '' : ' [' . $figure->mark->label . ']') . ($figure->recommended === null ? '' : ' → ' . $figure->recommended);
                }
            } elseif ($part instanceof ShareBar) {
                $values[$part->label] = implode(' | ', array_map(static fn(SharePart $share): string => $share->label . ' ' . $share->value, $part->parts)) . ' (' . $part->tone . ')'
                    . ($part->tick === null ? '' : ' ¦ ' . $part->tick->label . ' ' . $part->tick->value . ($part->tick->mark === null ? '' : ' [' . $part->tick->mark->label . ']'));
            } elseif ($part instanceof DetailNote) {
                $values['note'] = $part->cause === null ? $part->text : $part->cause . ' / ' . $part->text;
            } elseif ($part instanceof BigValue) {
                $values[$part->label] = $part->value . ($part->note === null ? '' : ' (' . $part->note . ')') . ($part->mark === null ? '' : ' [' . $part->mark->label . ']');
            } else {
                $values[$names] = $part->names;
            }
        }

        return $values;
    }

    /**
     * The same values with their non-breaking spaces written as spaces, keys included.
     */
    private static function plain(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace(self::NBSP, ' ', $value);
        }

        if (!is_array($value)) {
            return $value;
        }

        $plain = [];

        foreach ($value as $key => $item) {
            $plain[is_string($key) ? str_replace(self::NBSP, ' ', $key) : $key] = self::plain($item);
        }

        return $plain;
    }

    private static function nb(string $value): string
    {
        return str_replace(' ', self::NBSP, $value);
    }

    private static function instance(ComponentSnapshot $snapshot): InstanceState
    {
        return new InstanceState(null, null, null, $snapshot);
    }

    /**
     * @return list<Finding>
     */
    private static function findings(ComponentSnapshot $snapshot, bool $debug = false): array
    {
        return (new StackChecks([], $debug, new MockClock('@' . Snapshots::NOW)))->health(Snapshots::stack($snapshot))->of($snapshot->component);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    private static function withoutWarnings(\Closure $run): mixed
    {
        set_error_handler(static fn(int $level, string $message): never => throw new \ErrorException($message, 0, $level));

        try {
            return $run();
        } finally {
            restore_error_handler();
        }
    }
}
