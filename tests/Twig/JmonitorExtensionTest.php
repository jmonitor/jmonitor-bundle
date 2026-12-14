<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;

final class JmonitorExtensionTest extends TestCase
{
    private JmonitorExtension $extension;

    protected function setUp(): void
    {
        $this->extension = new JmonitorExtension();
    }

    public function testACountCurveIsScaledToItsPeak(): void
    {
        $curve = $this->curve([0, 2, 5, 1], 'Requests', 'count');

        static::assertStringContainsString('<path class="jm-curve__line" d="M0,30 L40,18.8 L80,2 L120,24.4"', $curve);
        static::assertStringContainsString('aria-label="Requests over the period, peak 5 per interval"', $curve);
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,30 L60,30 L120,30"', $this->curve([0, 0, 0], 'Requests', 'count'), 'a curve at zero lies on its baseline');
        static::assertStringContainsString('aria-label="Queries &lt;b&gt; over the period', $this->curve([1], 'Queries <b>', 'count'));
    }

    public function testAPercentCurveIsScaledToAHundredAndBrokenWhereABucketHasNoValue(): void
    {
        $curve = $this->curve([null, 50.0, 0.0, null, 100.0]);

        static::assertStringContainsString('<path class="jm-curve__line" d="M30,16 L60,30 M120,2 L120,2"', $curve);
        static::assertStringContainsString('aria-label="CPU over the period, peak 100' . "\u{a0}" . '%"', $curve);
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,30 L120,2"', $this->curve([0.0, 250.0]), 'a load above the cores raises the scale to its peak');
        static::assertStringContainsString('<path class="jm-curve__line" d=""', $this->curve([null, null]));
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,30 L0,30 M120,16 L120,16"', $this->curve([0.0, null, 50.0]), 'a value alone is a dot');
        static::assertStringContainsString('aria-label="Memory &lt;b&gt; over the period', $this->curve([1.0], 'Memory <b>'));
    }

    public function testACurveIsFilledDownToZeroOverItsBaseline(): void
    {
        static::assertStringContainsString('<path class="jm-curve__area" d="M30,30 L30,16 L60,30 L60,30 Z"', $this->curve([null, 50.0, 0.0, null, 100.0]), 'a value alone has no area');
        static::assertStringContainsString('<path class="jm-curve__area" d="M0,30 L0,16 L30,16 L30,30 Z M90,30 L90,2 L120,2 L120,30 Z"', $this->curve([50.0, 50.0, null, 100.0, 100.0]));
        static::assertStringContainsString('<path class="jm-curve__area" d=""', $this->curve([null, null]));
        static::assertStringContainsString('<path class="jm-curve__base" d="M0,30 L120,30"', $this->curve([null, null]));
        static::assertStringContainsString('<path class="jm-curve__area" d="M0,30 L0,30 L40,18.8 L80,2 L120,24.4 L120,30 Z"', $this->curve([0, 2, 5, 1], 'Requests', 'count'));
    }

    public function testARaisedToneColoursTheCurve(): void
    {
        static::assertStringStartsWith('<div class="jm-curve jm-curve--bad" ', $this->curve([1.0], 'Disk', 'percent', 'bad'));
        static::assertStringStartsWith('<div class="jm-curve jm-curve--warn" ', $this->curve([1.0], 'Disk', 'percent', 'warn'));
        static::assertStringStartsWith('<div class="jm-curve" ', $this->curve([1.0], 'Disk', 'percent', 'ok'));
        static::assertStringStartsWith('<div class="jm-curve" ', $this->curve([1.0], 'Disk', 'percent', 'info'));
        static::assertStringStartsWith('<div class="jm-curve" ', $this->curve([1.0], 'Disk', 'percent', '"><b>'));
    }

    public function testACurveGivesEachValueItsHeightAndItsTextAndTheTimeOfItsBuckets(): void
    {
        static::assertStringStartsWith('<div class="jm-curve" data-jm-curve-last="1765000000" data-jm-curve-step="60" data-jm-curve-points="[[26.54,&quot;12.3' . "\u{a0}" . '%&quot;],null,[16,&quot;50' . "\u{a0}" . '%&quot;]]">', $this->curve([12.34, null, 50.0]));
        static::assertStringContainsString('data-jm-curve-points="[[30,&quot;0&quot;],[2,&quot;1,204&quot;]]"', $this->curve([0, 1204], 'Requests', 'count'));
    }

    /**
     * @param list<int|float|null> $values
     * @param 'count'|'percent'    $unit
     */
    private function curve(array $values, string $label = 'CPU', string $unit = 'percent', ?string $tone = null): string
    {
        return $this->extension->curve(new Series($values, 1_765_000_000, 60), $label, $unit, $tone);
    }

    public function testFiltersAndFunctionsAreRegistered(): void
    {
        $filters = array_map(static fn($filter): string => $filter->getName(), $this->extension->getFilters());
        $functions = array_map(static fn($function): string => $function->getName(), $this->extension->getFunctions());

        static::assertSame(['jmonitor_number', 'jmonitor_period'], $filters);
        static::assertSame(['jmonitor_curve'], $functions);
    }
}
