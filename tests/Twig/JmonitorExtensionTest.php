<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;

final class JmonitorExtensionTest extends TestCase
{
    private JmonitorExtension $extension;

    protected function setUp(): void
    {
        $this->extension = new JmonitorExtension();
    }

    public function testSparkline(): void
    {
        $sparkline = $this->extension->sparkline([0, 2, 5, 1]);

        static::assertStringStartsWith('<svg', $sparkline);
        static::assertStringContainsString('role="img"', $sparkline);
        static::assertMatchesRegularExpression('/<polyline points="[0-9., ]+"/', $sparkline);
        static::assertStringContainsString('<polyline points=""', $this->extension->sparkline([0, 0, 0]));
        static::assertStringContainsString('<polyline points=""', $this->extension->sparkline([]));
        static::assertStringContainsString('aria-label="Requests over the period, peak 5 per interval"', $sparkline);
        static::assertStringContainsString('aria-label="Queries &lt;b&gt; over the period', $this->extension->sparkline([1], 'Queries <b>'));
    }

    public function testAPercentCurveIsScaledToAHundredAndBrokenWhereABucketHasNoValue(): void
    {
        $curve = $this->extension->percentCurve([null, 50.0, 0.0, null, 100.0], 'CPU');

        static::assertStringContainsString('<path class="jm-curve__line" d="M30,16 L60,30 M120,2 L120,2"', $curve);
        static::assertStringContainsString('aria-label="CPU over the period, peak 100' . "\u{a0}" . '%"', $curve);
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,30 L120,2"', $this->extension->percentCurve([0.0, 250.0], 'CPU'), 'a load above the cores raises the scale to its peak');
        static::assertStringContainsString('<path class="jm-curve__line" d=""', $this->extension->percentCurve([null, null], 'CPU'));
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,30 L0,30 M120,16 L120,16"', $this->extension->percentCurve([0.0, null, 50.0], 'CPU'), 'a value alone is a dot');
        static::assertStringContainsString('aria-label="Memory &lt;b&gt; over the period', $this->extension->percentCurve([1.0], 'Memory <b>'));
    }

    public function testAPercentCurveIsFilledDownToZeroOverItsBaseline(): void
    {
        static::assertStringContainsString('<path class="jm-curve__area" d="M30,30 L30,16 L60,30 L60,30 Z"', $this->extension->percentCurve([null, 50.0, 0.0, null, 100.0], 'CPU'), 'a value alone has no area');
        static::assertStringContainsString('<path class="jm-curve__area" d="M0,30 L0,16 L30,16 L30,30 Z M90,30 L90,2 L120,2 L120,30 Z"', $this->extension->percentCurve([50.0, 50.0, null, 100.0, 100.0], 'CPU'));
        static::assertStringContainsString('<path class="jm-curve__area" d=""', $this->extension->percentCurve([null, null], 'CPU'));
        static::assertStringContainsString('<path class="jm-curve__base" d="M0,30 L120,30"', $this->extension->percentCurve([null, null], 'CPU'));
    }

    public function testARaisedToneColoursTheCurve(): void
    {
        static::assertStringStartsWith('<div class="jm-curve jm-curve--bad">', $this->extension->percentCurve([1.0], 'Disk', '1h', 'bad'));
        static::assertStringStartsWith('<div class="jm-curve jm-curve--warn">', $this->extension->percentCurve([1.0], 'Disk', '1h', 'warn'));
        static::assertStringStartsWith('<div class="jm-curve">', $this->extension->percentCurve([1.0], 'Disk', '1h', 'ok'));
        static::assertStringStartsWith('<div class="jm-curve">', $this->extension->percentCurve([1.0], 'Disk', '1h', 'info'));
        static::assertStringStartsWith('<div class="jm-curve">', $this->extension->percentCurve([1.0], 'Disk', '1h', '"><b>'));
    }

    public function testAPercentCurveSaysThePeriodItCoversWhenItIsGiven(): void
    {
        static::assertStringContainsString('<div class="jm-curve__axis" aria-hidden="true"><span>' . "\u{2212}" . '1h</span><span>now</span></div>', $this->extension->percentCurve([1.0], 'CPU', '1h'));
        static::assertStringContainsString('<span>' . "\u{2212}" . '&lt;b&gt;</span>', $this->extension->percentCurve([1.0], 'CPU', '<b>'));
        static::assertStringNotContainsString('jm-curve__axis', $this->extension->percentCurve([1.0], 'CPU'));
    }

    public function testFiltersAndFunctionsAreRegistered(): void
    {
        $filters = array_map(static fn($filter): string => $filter->getName(), $this->extension->getFilters());
        $functions = array_map(static fn($function): string => $function->getName(), $this->extension->getFunctions());

        static::assertSame(['jmonitor_number', 'jmonitor_period'], $filters);
        static::assertSame(['jmonitor_sparkline', 'jmonitor_percent_curve'], $functions);
    }
}
