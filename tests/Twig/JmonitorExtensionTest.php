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

        static::assertStringContainsString('<path d="M30,16 L60,30 M120,2 L120,2"', $curve);
        static::assertStringContainsString('aria-label="CPU over the period, peak 100' . "\u{a0}" . '%"', $curve);
        static::assertStringContainsString('<path d="M0,30 L120,2"', $this->extension->percentCurve([0.0, 250.0], 'CPU'), 'a load above the cores raises the scale to its peak');
        static::assertStringContainsString('<path d=""', $this->extension->percentCurve([null, null], 'CPU'));
        static::assertStringContainsString('<path d="M0,30 L0,30 M120,16 L120,16"', $this->extension->percentCurve([0.0, null, 50.0], 'CPU'), 'a value alone is a dot');
        static::assertStringContainsString('aria-label="Memory &lt;b&gt; over the period', $this->extension->percentCurve([1.0], 'Memory <b>'));
    }

    public function testFiltersAndFunctionsAreRegistered(): void
    {
        $filters = array_map(static fn($filter): string => $filter->getName(), $this->extension->getFilters());
        $functions = array_map(static fn($function): string => $function->getName(), $this->extension->getFunctions());

        static::assertSame(['jmonitor_number', 'jmonitor_period'], $filters);
        static::assertSame(['jmonitor_sparkline', 'jmonitor_percent_curve'], $functions);
    }
}
