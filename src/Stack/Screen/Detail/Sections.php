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
     * A box being read while the collector was never read, nothing when it failed, and its rows and tables with
     * their age when a collector other than the main one shows an older value of its own.
     *
     * @param \Closure(): list<Notice|Table|DetailRow> $sections built only when the collector has a value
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

        return array_map(static fn(Notice|Table|DetailRow $part): Notice|Table|DetailRow => $part instanceof Notice ? $part : $part->withAge($age), $sections());
    }

    /**
     * Such as "read 2 min ago".
     */
    public static function read(?int $collectedAt, int $now): string
    {
        return $collectedAt === null ? 'read earlier' : 'read ' . self::unbroken(Format::ago($collectedAt, $now));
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
     * The word of a value a check judges: what it means while the check lets it pass, and once it is raised.
     *
     * @param ?Mark                         $raised the severity of the check, when it is raised
     * @param bool                          $passes whether a check judges the value it has
     * @param array{string, string, string} $words  when it passes, when it warns and when it is critical
     */
    public static function word(?Mark $raised, bool $passes, array $words): ?Mark
    {
        return match (true) {
            $raised?->tone === 'bad' => new Mark('bad', $words[2]),
            $raised?->tone === 'warn' => new Mark('warn', $words[1]),
            $raised === null && $passes => new Mark('ok', $words[0]),
            default => null,
        };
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

        $lines = [];

        foreach (self::supportDates($dates, $now) as $what => $day) {
            $lines[] = $what . ' ' . $day;
        }

        $hint = $lines === [] ? null : implode(', ', $lines);

        return match ($status) {
            SupportStatus::Active => new ValueBadge('Active support', 'ok', $hint),
            SupportStatus::SecurityOnly => new ValueBadge('Security fixes only', 'warn', $hint),
            SupportStatus::Ended => new ValueBadge('End of life', 'bad', $hint),
        };
    }

    /**
     * The dates of the support of a version, in view: one figure per date that is known.
     *
     * @param array{?string, ?string} $dates the end of the active support, then of the security fixes
     *
     * @return list<Figure>
     */
    public static function supportFigures(array $dates, int $now): array
    {
        $figures = [];

        foreach (self::supportDates($dates, $now) as $what => $day) {
            $figures[] = new Figure($what, $day);
        }

        return $figures;
    }

    /**
     * @param array{?string, ?string} $dates
     *
     * @return array<string, string> such as "until 31 Dec 2026", by what ends
     */
    private static function supportDates(array $dates, int $now): array
    {
        $today = gmdate('Y-m-d', $now);
        $days = [];

        foreach (['Active support' => $dates[0], 'Security fixes' => $dates[1]] as $what => $day) {
            if ($day !== null) {
                $days[$what] = sprintf('%s %s', $day < $today ? 'ended' : 'until', gmdate('j M Y', (int) strtotime($day . ' UTC')));
            }
        }

        return $days;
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
        return Figures::count($part) . self::NBSP . '/' . self::NBSP . Figures::count($total);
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
     * A moment in UTC, such as "22 Dec, 19:29 UTC", with its year when it is not the current one.
     */
    public static function moment(int $at, int $now): string
    {
        return self::unbroken(gmdate(gmdate('Y', $at) === gmdate('Y', $now) ? 'j M, H:i' : 'j M Y, H:i', $at) . ' UTC');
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
