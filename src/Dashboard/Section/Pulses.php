<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\Screen\DetailFigures;
use Jmonitor\JmonitorBundle\Dashboard\View\Pulse;
use Jmonitor\JmonitorBundle\Dashboard\View\TrackScale;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimeline;
use Jmonitor\JmonitorBundle\Storage\Read\KeyTimelines;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

/**
 * What the keys of the rows of a section did in each bucket of the period, read once for all of them.
 */
final class Pulses
{
    /** @var array<string, array<string, KeyTimeline>> hash => metric type => what each bucket holds of it */
    private array $keys = [];

    private function __construct(
        private readonly KeyTimelines $timelines,
        private readonly int $now,
    ) {
        foreach ($timelines->keys as $type => $keys) {
            foreach ($keys as $key) {
                $this->keys[$key->hash][$type] = $key;
            }
        }
    }

    /**
     * @param non-empty-list<string> $metricTypes
     * @param list<string>           $hashes      the keys of the rows shown: nothing is read without one
     */
    public static function read(ReaderInterface $reader, Period $period, int $now, array $metricTypes, array $hashes): self
    {
        $size = $period->bucketSeconds();

        return new self($hashes === [] ? new KeyTimelines([], $period->bucketFor($now), $size, intdiv($period->value, $size)) : $reader->keyTimelines($period, $now, $metricTypes, $hashes), $now);
    }

    /** What separates two bars: "minute", "6 minutes". */
    public function interval(): string
    {
        return DetailFigures::interval($this->timelines->bucketSeconds);
    }

    /** @param array<'bar'|'warn'|'bad', string> $keys */
    public function scale(array $keys): TrackScale
    {
        return TrackScale::over($this->timelines->lastBucket, $this->timelines->bucketSeconds, $this->timelines->length, $keys);
    }

    /**
     * @param list<string>                                $hashes   the keys of the row
     * @param string                                      $measured the metric type a bar stands for
     * @param bool                                        $timed    a bar is as high as the average duration of its bucket, and not as its count
     * @param array{string, string}                       $noun     what a bar counts, for one and for several
     * @param array<string, array{'warn'|'bad', string}>  $problems metric type => its tone and its word, the worst first
     * @param string                                      $verb     what the row did in a bucket that has a bar, read aloud
     */
    public function of(array $hashes, string $measured, bool $timed, array $noun, array $problems, string $verb): Pulse
    {
        $length = max(1, $this->timelines->length);
        $values = [];
        $tones = [];
        $texts = [];

        for ($rank = 0; $rank < $length; ++$rank) {
            $count = $this->sum($hashes, $measured, $rank);
            $duration = $count > 0 ? $this->sum($hashes, $measured, $rank, true) / $count : 0.0;
            $values[] = $timed ? $duration : $count;
            $told = $count > 0 ? [Format::count($count, ...$noun) . ($timed ? ' · ' . ($count > 1 ? 'avg ' : '') . Format::duration($duration) : '')] : [];

            foreach ($problems as $type => [$tone, $word]) {
                $failed = $this->sum($hashes, $type, $rank);

                if ($failed > 0) {
                    $told[] = Format::number($failed) . ' ' . $word;
                    $tones[$rank] ??= $tone;
                }
            }

            if ($told !== []) {
                $texts[$rank] = implode(' · ', $told) . ' · ' . DetailFigures::bucketAge($this->timelines->lastBucket, $this->timelines->bucketSeconds, $length - 1 - $rank, $this->now);
            }
        }

        return new Pulse($values, $tones, $texts, sprintf('%s in %d of %d intervals', $verb, \count(array_filter($values, static fn(int|float $value): bool => $value > 0)), $length));
    }

    /** @param list<string> $hashes */
    private function sum(array $hashes, string $type, int $rank, bool $values = false): int|float
    {
        $sum = 0;

        foreach ($hashes as $hash) {
            $key = $this->keys[$hash][$type] ?? null;
            $sum += $values ? $key?->sums[$rank] ?? 0.0 : $key?->counts[$rank] ?? 0;
        }

        return $sum;
    }
}
