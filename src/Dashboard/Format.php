<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;

final class Format
{
    public static function duration(int|float $ms): string
    {
        if ($ms < 1) {
            return '<1 ms';
        }

        if (round($ms) < 1000) {
            return round($ms) . ' ms';
        }

        $seconds = $ms / 1000;

        if ($seconds < 10) {
            return number_format($seconds, 1) . ' s';
        }

        $seconds = (int) round($seconds);

        return match (true) {
            $seconds < 100 => $seconds . ' s',
            $seconds < 3600 => intdiv($seconds, 60) . ' min ' . str_pad((string) ($seconds % 60), 2, '0', \STR_PAD_LEFT) . ' s',
            default => number_format(intdiv($seconds, 3600)) . ' h ' . str_pad((string) intdiv($seconds % 3600, 60), 2, '0', \STR_PAD_LEFT) . ' min',
        };
    }

    public static function number(int|float $value, int $decimals = 0): string
    {
        return number_format($value, $decimals);
    }

    /** A count before the noun it counts: "1 server error", "1,204 server errors". */
    public static function count(int $count, string $singular, ?string $plural = null): string
    {
        return self::counted(self::number($count), $singular, $plural);
    }

    /** As count(), for a number that is already written. */
    public static function counted(string $number, string $singular, ?string $plural = null): string
    {
        return $number . ' ' . ($number === '1' ? $singular : $plural ?? $singular . 's');
    }

    /** @param bool $precise with a decimal whatever the rate, for two rates that are compared */
    public static function percent(int|float $ratio, bool $precise = false): string
    {
        $percent = $ratio * 100;

        if ($percent <= 0) {
            return '0 %';
        }

        if ($percent < 0.1) {
            return '<0.1 %';
        }

        return self::trimZero(number_format($percent, $percent < 10 || $precise ? 1 : 0)) . ' %';
    }

    public static function ago(int $timestamp, int $now): string
    {
        $seconds = $now - $timestamp;

        return match (true) {
            $seconds < 5 => 'just now',
            $seconds < 60 => $seconds . ' s ago',
            $seconds < 3600 => intdiv($seconds, 60) . ' min ago',
            $seconds < 86400 => intdiv($seconds, 3600) . ' h ago',
            default => intdiv($seconds, 86400) . ' d ago',
        };
    }

    /** Meant for a delay of a minute or more. */
    public static function late(int $due, int $now): string
    {
        $seconds = $now - $due;

        return match (true) {
            $seconds < 3600 => intdiv($seconds, 60) . ' min late',
            $seconds < 86400 => intdiv($seconds, 3600) . ' h late',
            default => intdiv($seconds, 86400) . ' d late',
        };
    }

    public static function in(int $timestamp, int $now): string
    {
        $seconds = $timestamp - $now;

        return match (true) {
            $seconds < 5 => 'now',
            $seconds < 60 => 'in ' . $seconds . ' s',
            $seconds < 3600 => 'in ' . intdiv($seconds, 60) . ' min',
            $seconds < 86400 => 'in ' . intdiv($seconds, 3600) . ' h',
            default => 'in ' . intdiv($seconds, 86400) . ' d',
        };
    }

    public static function period(Period $period): string
    {
        return match ($period) {
            Period::OneHour => 'Last hour',
            Period::SixHours => 'Last 6 hours',
            Period::OneDay => 'Last 24 hours',
            Period::SevenDays => 'Last 7 days',
        };
    }

    private static function trimZero(string $number): string
    {
        return str_ends_with($number, '.0') ? substr($number, 0, -2) : $number;
    }
}
