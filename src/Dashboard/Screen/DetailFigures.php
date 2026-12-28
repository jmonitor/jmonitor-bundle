<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;

/**
 * @internal what the cards of the screens write the same way: the size of a bucket, a rate and a share
 */
final class DetailFigures
{
    public static function interval(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);

        return match (true) {
            $minutes <= 1 => 'minute',
            $minutes < 60 => $minutes . ' minutes',
            default => intdiv($minutes, 60) . ' h' . ($minutes % 60 === 0 ? '' : ' ' . $minutes % 60 . ' min'),
        };
    }

    /** When a bucket was, by its start: the last one is still filling, and only tells since when. */
    public static function bucketAge(int $lastBucket, int $bucketSeconds, int $back, int $now): string
    {
        $start = $lastBucket - $back * $bucketSeconds;

        return $back > 0 || $now - $start < 60 ? Format::ago($start, $now) : 'since ' . Format::ago($start, $now);
    }

    public static function perMinute(float $rate): string
    {
        return Format::number($rate, $rate < 10 && round($rate, 1) !== round($rate) ? 1 : 0) . ' / min';
    }

    public static function share(float $percent): string
    {
        return $percent > 0 && $percent < 0.1 ? '<' . Figures::percent(0.1) : Figures::percent($percent);
    }
}
