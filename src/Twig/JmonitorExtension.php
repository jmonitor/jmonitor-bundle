<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Twig;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class JmonitorExtension extends AbstractExtension
{
    private const SPARKLINE_WIDTH = 120;
    private const SPARKLINE_HEIGHT = 32;
    private const SPARKLINE_PADDING = 2;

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
            new TwigFunction('jmonitor_sparkline', $this->sparkline(...), ['is_safe' => ['html']]),
            new TwigFunction('jmonitor_percent_curve', $this->percentCurve(...), ['is_safe' => ['html']]),
        ];
    }

    /**
     * @param array<int|float> $values
     */
    public function sparkline(array $values, string $label = 'Requests'): string
    {
        $values = array_values(array_map(static fn(int|float $value): int => max(0, (int) $value), $values));
        $peak = $values === [] ? 0 : max($values);
        $points = [];

        if ($peak > 0) {
            $step = \count($values) > 1 ? self::SPARKLINE_WIDTH / (\count($values) - 1) : 0;
            $range = self::SPARKLINE_HEIGHT - 2 * self::SPARKLINE_PADDING;

            foreach ($values as $index => $value) {
                $x = round($index * $step, 2);
                $y = round(self::SPARKLINE_HEIGHT - self::SPARKLINE_PADDING - $value / $peak * $range, 2);
                $points[] = $x . ',' . $y;
            }
        }

        return sprintf(
            '<svg class="jm-sparkline" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="%s over the period, peak %d per interval">'
            . '<polyline points="%s" fill="none" vector-effect="non-scaling-stroke"/></svg>',
            self::SPARKLINE_WIDTH,
            self::SPARKLINE_HEIGHT,
            htmlspecialchars($label, \ENT_QUOTES),
            $peak,
            implode(' ', $points),
        );
    }

    /**
     * Percentages on a scale from 0 to 100, or to their peak above it, filled down to 0; a bucket without value breaks the line, and a value alone between two of them is a dot.
     *
     * @param array<?float> $values
     * @param ?string       $span   the period the values cover, such as 1h, written under the curve
     * @param ?string       $tone   the tone of the check that judges the last value: a raised one colours the curve
     */
    public function percentCurve(array $values, string $label, ?string $span = null, ?string $tone = null): string
    {
        $values = array_values($values);
        $present = array_filter($values, static fn(?float $value): bool => $value !== null);
        $peak = $present === [] ? 0.0 : max(0.0, ...$present);
        $top = max(100.0, $peak);
        $step = \count($values) > 1 ? self::SPARKLINE_WIDTH / (\count($values) - 1) : 0;
        $range = self::SPARKLINE_HEIGHT - 2 * self::SPARKLINE_PADDING;
        $bottom = self::SPARKLINE_HEIGHT - self::SPARKLINE_PADDING;
        $line = '';
        $area = '';
        $run = [];

        foreach ([...$values, null] as $index => $value) {
            if ($value === null) {
                if (\count($run) > 1) {
                    $area .= ' M' . explode(',', $run[0])[0] . ',' . $bottom . ' L' . implode(' L', $run) . ' L' . explode(',', $run[\count($run) - 1])[0] . ',' . $bottom . ' Z';
                }
                $run = [];

                continue;
            }

            $point = round($index * $step, 2) . ',' . round($bottom - max(0.0, $value) / $top * $range, 2);
            $line .= ($run === [] ? ' M' : ' L') . $point . ($run === [] && ($values[$index + 1] ?? null) === null ? ' L' . $point : '');
            $run[] = $point;
        }

        return sprintf(
            '<div class="jm-curve%s"><svg class="jm-sparkline jm-sparkline--percent" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="%s over the period, peak %s">'
            . '<path class="jm-curve__area" d="%s"/>'
            . '<path class="jm-curve__base" d="M0,%d L%d,%d" fill="none" vector-effect="non-scaling-stroke"/>'
            . '<path class="jm-curve__line" d="%s" fill="none" vector-effect="non-scaling-stroke"/></svg>%s</div>',
            $tone === 'warn' || $tone === 'bad' ? ' jm-curve--' . $tone : '',
            self::SPARKLINE_WIDTH,
            self::SPARKLINE_HEIGHT,
            htmlspecialchars($label, \ENT_QUOTES),
            Figures::percent($peak),
            ltrim($area),
            $bottom,
            self::SPARKLINE_WIDTH,
            $bottom,
            ltrim($line),
            $span === null ? '' : '<div class="jm-curve__axis" aria-hidden="true"><span>' . "\u{2212}" . htmlspecialchars($span, \ENT_QUOTES) . '</span><span>now</span></div>',
        );
    }
}
