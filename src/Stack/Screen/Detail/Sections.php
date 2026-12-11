<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BoxAge;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Metric\SupportStatus;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Marks;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;

/**
 * What the sections of a detail share: the state of the collector they read, and how their values are written.
 */
final class Sections
{
    public const MISSING = '—';
    public const NBSP = Figures::NBSP;
    public const MORE = 'More figures';

    /**
     * Null when the instance could not be read at all.
     */
    public static function snapshot(InstanceState $instance): ?ComponentSnapshot
    {
        $snapshot = $instance->snapshot;

        return $instance->error !== null || $snapshot?->error !== null ? null : $snapshot;
    }

    /**
     * A box being read while the collector was never read, nothing when it failed, and its boxes and tables with
     * their age when a collector other than the main one shows an older value of its own.
     *
     * @param \Closure(): list<FigureBox|Notice|Table|DetailRow> $sections built only when the collector has a value
     *
     * @return list<FigureBox|Notice|Table|DetailRow>
     */
    public static function of(ComponentSnapshot $snapshot, string $collector, int $now, bool $reading, \Closure $sections): array
    {
        $result = $snapshot->result($collector);

        if ($result === null || $result->state === ResultState::Pending || $result->state === ResultState::Busy) {
            return $reading ? [FigureBox::beingRead(self::MORE)] : [];
        }

        if ($result->state === ResultState::Failed) {
            return [];
        }

        if ($result->state !== ResultState::Stale || $collector === $snapshot->component->value || $snapshot->staleWithItsServer($collector)) {
            return $sections();
        }

        $age = self::age($result, $now);

        return array_map(static fn(FigureBox|Notice|Table|DetailRow $part): FigureBox|Notice|Table|DetailRow => $part instanceof Notice ? $part : $part->withAge($age), $sections());
    }

    /**
     * Such as "read 2 min ago".
     */
    public static function read(?int $collectedAt, int $now): string
    {
        return $collectedAt === null ? 'read earlier' : 'read ' . self::unbroken(Format::ago($collectedAt, $now));
    }

    /**
     * A figure that is the share of a limit, shown as its percentage.
     */
    public static function percentage(string $label, ?float $percent, ?Mark $mark = null, ?string $hint = null): Figure
    {
        return new Figure($label, $percent === null ? self::MISSING : Figures::percent($percent), $hint, $mark, $percent);
    }

    /**
     * A share as a gauge: green while the check that judges it lets it pass, in the tone of that check once it is
     * raised, and blue when no check judges it.
     *
     * @param bool                         $judged whether a check judges it
     * @param array{string, string, string} $words  what it means when it passes, when it warns and when it is critical
     */
    public static function gauge(string $label, ?float $percent, bool $judged, ?Mark $mark, array $words, ?string $detail = null, ?string $hint = null, bool $titled = false): Gauge
    {
        $tone = match (true) {
            $mark?->tone === 'bad', $mark?->tone === 'warn' => $mark->tone,
            $mark === null && $judged && $percent !== null => 'ok',
            default => 'info',
        };

        return new Gauge(
            $label,
            $percent === null ? self::MISSING : Figures::percent($percent),
            $percent,
            $tone,
            match ($tone) {
                'ok' => $words[0],
                'warn' => $words[1],
                'bad' => $words[2],
                default => null,
            },
            $detail,
            $hint,
            $titled,
        );
    }

    /**
     * A share that no check judges: a blue gauge, without a word.
     */
    public static function unjudged(string $label, ?float $percent, ?string $detail = null, ?string $hint = null): Gauge
    {
        return new Gauge($label, $percent === null ? self::MISSING : Figures::percent($percent), $percent, 'info', null, $detail, $hint);
    }

    /**
     * The support of a version, its dates read on hover.
     *
     * @param array{?string, ?string} $dates the last day of its active support and of its security fixes
     */
    public static function support(?SupportStatus $status, array $dates, int $now): ?ValueBadge
    {
        if ($status === null) {
            return null;
        }

        $today = gmdate('Y-m-d', $now);
        $lines = [];

        foreach (['Active support' => $dates[0], 'Security fixes' => $dates[1]] as $what => $day) {
            if ($day !== null) {
                $lines[] = sprintf('%s %s %s', $what, $day < $today ? 'ended' : 'until', gmdate('j M Y', (int) strtotime($day . ' UTC')));
            }
        }

        $hint = $lines === [] ? null : implode(', ', $lines);

        return match ($status) {
            SupportStatus::Active => new ValueBadge('Active support', 'ok', $hint),
            SupportStatus::SecurityOnly => new ValueBadge('Security fixes only', 'warn', $hint),
            SupportStatus::Ended => new ValueBadge('End of life', 'bad', $hint),
        };
    }

    /**
     * A figure counted against a limit, shown as "used / limit": its percentage is read on hover, before its hint.
     */
    public static function counted(string $label, ?string $fraction, ?float $percent, ?Mark $mark = null, ?string $hint = null): Figure
    {
        $share = $fraction === null ? null : $percent;
        $hints = array_filter([$share === null ? null : Figures::percent($share), $hint], static fn(?string $part): bool => $part !== null);

        return new Figure($label, self::value($fraction), $hints === [] ? null : implode(', ', $hints), $mark, $share);
    }

    /**
     * @param list<Finding> $findings
     */
    public static function mark(array $findings, string $check): ?Mark
    {
        $finding = self::finding($findings, $check);

        return $finding === null ? null : Marks::severity($finding->severity);
    }

    /**
     * @param list<Finding> $findings
     */
    public static function finding(array $findings, string $check): ?Finding
    {
        foreach ($findings as $finding) {
            if ($finding->id === $check) {
                return $finding;
            }
        }

        return null;
    }

    public static function value(?string $value): string
    {
        return $value ?? self::MISSING;
    }

    public static function share(?int $part, ?int $total): ?string
    {
        return $part === null || $total === null ? null : Figures::bytes($part) . ' of ' . Figures::bytes($total);
    }

    /**
     * Such as "55 MB / 128 MB", under a gauge.
     */
    public static function usedOf(?int $used, ?int $total): ?string
    {
        return $used === null || $total === null ? null : Figures::bytes($used) . self::NBSP . '/' . self::NBSP . Figures::bytes($total);
    }

    /**
     * The span a rate of this collector covers, or when it comes: no second sample comes while the collector fails.
     */
    public static function span(Rate $rate, ComponentSnapshot $snapshot, string $collector): ?string
    {
        return $rate->isPending() && $snapshot->result($collector)?->error !== null ? null : Figures::span($rate, $snapshot->delta($collector)?->elapsed);
    }

    public static function rate(Rate $rate): ?string
    {
        return $rate->value === null ? null : Figures::rate($rate->value, $rate->unit);
    }

    /**
     * A rate in seconds, written in milliseconds.
     */
    public static function milliseconds(Rate $rate): ?string
    {
        return $rate->value === null ? null : Figures::rate($rate->value * 1000, 'ms');
    }

    public static function fraction(int $part, int $total): string
    {
        return $part . self::NBSP . '/' . self::NBSP . $total;
    }

    public static function decimal(float $value, int $decimals): string
    {
        $written = number_format($value, $decimals, '.', '');

        return str_contains($written, '.') ? rtrim(rtrim($written, '0'), '.') : $written;
    }

    public static function duration(int $seconds): string
    {
        [$days, $hours, $minutes] = [intdiv($seconds, 86_400), intdiv($seconds % 86_400, 3_600), intdiv($seconds % 3_600, 60)];

        return str_replace(' ', self::NBSP, match (true) {
            $days > 0 => $days . ' d' . ($hours > 0 ? ' ' . $hours . ' h' : ''),
            $hours > 0 => $hours . ' h' . ($minutes > 0 ? ' ' . $minutes . ' min' : ''),
            $minutes > 0 => $minutes . ' min',
            default => $seconds . ' s',
        });
    }

    /**
     * Keeps a number with its unit.
     */
    public static function unbroken(string $text): string
    {
        return (string) preg_replace('/(?<=\d) (?=\S)/', self::NBSP, $text);
    }

    private static function age(CollectorResult $result, int $now): BoxAge
    {
        $read = self::read($result->collectedAt, $now);

        if ($result->error === null) {
            return new BoxAge($read);
        }

        return new BoxAge($read, 'warn', 'Could not be read again: ' . $result->error . ($result->expiresAt === null ? '' : ' (next try ' . self::unbroken(Format::in($result->expiresAt, $now)) . ')'));
    }
}
