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
     * Percentages on a scale from 0 to 100, or to their peak above it; a bucket without value breaks the line, and a value alone between two of them is a dot.
     *
     * @param array<?float> $values
     */
    public function percentCurve(array $values, string $label): string
    {
        $values = array_values($values);
        $present = array_filter($values, static fn(?float $value): bool => $value !== null);
        $peak = $present === [] ? 0.0 : max(0.0, ...$present);
        $top = max(100.0, $peak);
        $step = \count($values) > 1 ? self::SPARKLINE_WIDTH / (\count($values) - 1) : 0;
        $range = self::SPARKLINE_HEIGHT - 2 * self::SPARKLINE_PADDING;
        $path = '';
        $previous = null;

        foreach ($values as $index => $value) {
            if ($value !== null) {
                $point = round($index * $step, 2) . ',' . round(self::SPARKLINE_HEIGHT - self::SPARKLINE_PADDING - max(0.0, $value) / $top * $range, 2);
                $alone = $previous === null && ($values[$index + 1] ?? null) === null;
                $path .= ($previous === null ? ' M' : ' L') . $point . ($alone ? ' L' . $point : '');
            }
            $previous = $value;
        }

        return sprintf(
            '<svg class="jm-sparkline jm-sparkline--percent" viewBox="0 0 %d %d" preserveAspectRatio="none" role="img" aria-label="%s over the period, peak %s">'
            . '<path d="%s" fill="none" vector-effect="non-scaling-stroke"/></svg>',
            self::SPARKLINE_WIDTH,
            self::SPARKLINE_HEIGHT,
            htmlspecialchars($label, \ENT_QUOTES),
            Figures::percent($peak),
            ltrim($path),
        );
    }
}
