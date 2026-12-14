<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Twig;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class JmonitorExtension extends AbstractExtension
{
    private const WIDTH = 120;
    private const HEIGHT = 32;
    private const PADDING = 2;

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
     *
     * @param 'count'|'percent' $unit counts are scaled to their peak, percentages from 0 to 100, or to their peak above it
     * @param ?string           $tone the tone of the check that judges the value: a raised one colours the curve
     */
    public function curve(Series $series, string $label, string $unit = 'count', ?string $tone = null): string
    {
        $percent = $unit === 'percent';
        $values = $series->values;
        $present = array_filter($values, static fn(int|float|null $value): bool => $value !== null);
        $peak = $present === [] ? 0.0 : (float) max(0, ...$present);
        $top = $percent ? max(100.0, $peak) : ($peak > 0 ? $peak : 1.0);
        $step = \count($values) > 1 ? self::WIDTH / (\count($values) - 1) : 0;
        $range = self::HEIGHT - 2 * self::PADDING;
        $bottom = self::HEIGHT - self::PADDING;
        $line = '';
        $area = '';
        $run = [];
        $points = [];

        foreach ([...$values, null] as $index => $value) {
            if ($value === null) {
                if (\count($run) > 1) {
                    $area .= ' M' . explode(',', $run[0])[0] . ',' . $bottom . ' L' . implode(' L', $run) . ' L' . explode(',', $run[\count($run) - 1])[0] . ',' . $bottom . ' Z';
                }
                $run = [];

                continue;
            }

            $y = round($bottom - max(0, $value) / $top * $range, 2);
            $point = round($index * $step, 2) . ',' . $y;
            $line .= ($run === [] ? ' M' : ' L') . $point . ($run === [] && ($values[$index + 1] ?? null) === null ? ' L' . $point : '');
            $run[] = $point;
            $points[$index] = [$y, $percent ? Figures::percent((float) $value) : Format::number(max(0, $value))];
        }

        return sprintf(
            '<div class="jm-curve%s" data-jm-curve-last="%d" data-jm-curve-step="%d" data-jm-curve-points="%s">'
            . '<svg class="jm-sparkline" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="%s over the period, peak %s">'
            . '<path class="jm-curve__area" d="%s"/>'
            . '<path class="jm-curve__base" d="M0,%d L%d,%d" fill="none" vector-effect="non-scaling-stroke"/>'
            . '<path class="jm-curve__line" d="%s" fill="none" vector-effect="non-scaling-stroke"/></svg></div>',
            $tone === 'warn' || $tone === 'bad' ? ' jm-curve--' . $tone : '',
            $series->lastBucket,
            $series->bucketSeconds,
            htmlspecialchars(json_encode(array_map(static fn(int $index): ?array => $points[$index] ?? null, array_keys($values)), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), \ENT_QUOTES),
            self::WIDTH,
            self::HEIGHT,
            htmlspecialchars($label, \ENT_QUOTES),
            $percent ? Figures::percent($peak) : Format::number($peak) . ' per interval',
            ltrim($area),
            $bottom,
            self::WIDTH,
            $bottom,
            ltrim($line),
        );
    }
}
