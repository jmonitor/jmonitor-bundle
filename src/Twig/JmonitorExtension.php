<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Twig;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Storage\Read\OtherSeries;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class JmonitorExtension extends AbstractExtension
{
    private const WIDTH = 120;
    private const HEIGHT = 32;
    private const TOP_PADDING = 2;

    public function getFilters(): array
    {
        return [
            new TwigFilter('jmonitor_number', Format::number(...)),
            new TwigFilter('jmonitor_period', Format::period(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('jmonitor_curve', $this->curve(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * A value per bucket on a tinted ground, filled down to 0; a bucket without value breaks the line, and a value alone between two of them is a dot.
     * The other series are drawn behind it, without an area.
     *
     * @param 'count'|'percent' $unit counts are scaled to their peak, percentages from 0 to 100, or to their peak above it
     * @param ?string           $tone the tone of the check that judges the value: a raised one colours the curve
     */
    public function curve(Series $series, string $label, string $unit = 'count', ?string $tone = null): string
    {
        $percent = $unit === 'percent';
        $peak = self::peak($series->values);
        $highest = max(0.0, $peak ?? 0.0, ...array_map(static fn(OtherSeries $other): float => self::peak($other->values) ?? 0.0, $series->others));
        $top = $percent ? max(100.0, $highest) : ($highest > 0 ? $highest : 1.0);
        $text = static fn(int|float $value): string => $percent ? Figures::percent((float) $value) : Format::number(max(0, $value));
        $points = array_map(static fn(int|float|null $value): ?array => $value === null ? null : [self::height($value, $top), $text($value)], $series->values);
        [$line, $area] = self::paths($series->values, $top);
        $behind = '';

        foreach ($series->others as $other) {
            $behind .= sprintf('<path class="jm-curve__other" d="%s" fill="none" vector-effect="non-scaling-stroke"/>', self::paths($other->values, $top)[0]);

            foreach ($other->values as $index => $value) {
                if ($value !== null) {
                    $points[$index] ??= [self::height($value, $top), $text($value), $other->label ?? 'Another server'];
                }
            }
        }

        $spoken = [
            $label . ' over the period',
            ...($peak === null && $series->others !== [] ? [] : ['peak ' . ($percent ? Figures::percent($peak ?? 0.0) : Format::number($peak ?? 0.0) . ' per interval')]),
            ...($series->others === [] ? [] : ['with ' . Format::count(\count($series->others), 'other server')]),
        ];

        return sprintf(
            '<div class="jm-curve%s" data-jm-curve-last="%d" data-jm-curve-step="%d" data-jm-curve-points="%s">'
            . '<svg class="jm-sparkline" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="%s">'
            . '<path class="jm-curve__area" d="%s"/>%s'
            . '<path class="jm-curve__line" d="%s" fill="none" vector-effect="non-scaling-stroke"/></svg></div>',
            $tone === 'warn' || $tone === 'bad' ? ' jm-curve--' . $tone : '',
            $series->lastBucket,
            $series->bucketSeconds,
            htmlspecialchars(json_encode($points, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE), \ENT_QUOTES),
            self::WIDTH,
            self::HEIGHT,
            htmlspecialchars(implode(', ', $spoken), \ENT_QUOTES),
            $area,
            $behind,
            $line,
        );
    }

    /**
     * @param list<int|float|null> $values
     */
    private static function peak(array $values): ?float
    {
        $present = array_filter($values, static fn(int|float|null $value): bool => $value !== null);

        return $present === [] ? null : (float) max(0, ...$present);
    }

    private static function height(int|float $value, float $top): float
    {
        return round(self::HEIGHT - max(0, $value) / $top * (self::HEIGHT - self::TOP_PADDING), 2);
    }

    /**
     * @param list<int|float|null> $values
     *
     * @return array{string, string} the line and the area under it
     */
    private static function paths(array $values, float $top): array
    {
        $step = \count($values) > 1 ? self::WIDTH / (\count($values) - 1) : 0;
        $line = '';
        $area = '';
        $run = [];

        foreach ([...$values, null] as $index => $value) {
            if ($value === null) {
                if (\count($run) > 1) {
                    $area .= ' M' . explode(',', $run[0])[0] . ',' . self::HEIGHT . ' L' . implode(' L', $run) . ' L' . explode(',', $run[\count($run) - 1])[0] . ',' . self::HEIGHT . ' Z';
                }
                $run = [];

                continue;
            }

            $point = round($index * $step, 2) . ',' . self::height($value, $top);
            $line .= ($run === [] ? ' M' : ' L') . $point . ($run === [] && ($values[$index + 1] ?? null) === null ? ' L' . $point : '');
            $run[] = $point;
        }

        return [ltrim($line), ltrim($area)];
    }
}
