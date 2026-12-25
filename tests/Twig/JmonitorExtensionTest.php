<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use Jmonitor\JmonitorBundle\Storage\Read\OtherSeries;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Twig\JmonitorExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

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

        static::assertStringContainsString('<path class="jm-curve__line" d="M0,32 L40,20 L80,2 L120,26"', $curve);
        static::assertStringContainsString('aria-label="Requests over the period, peak 5 per interval"', $curve);
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,32 L60,32 L120,32"', $this->curve([0, 0, 0], 'Requests', 'count'), 'a curve at zero lies on the bottom edge');
        static::assertStringContainsString('aria-label="Queries &lt;b&gt; over the period', $this->curve([1], 'Queries <b>', 'count'));
    }

    public function testAPercentCurveIsScaledToAHundredAndBrokenWhereABucketHasNoValue(): void
    {
        $curve = $this->curve([null, 50.0, 0.0, null, 100.0]);

        static::assertStringContainsString('<path class="jm-curve__line" d="M30,17 L60,32 M120,2 L120,2"', $curve);
        static::assertStringContainsString('aria-label="CPU over the period, peak 100' . "\u{a0}" . '%"', $curve);
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,32 L120,2"', $this->curve([0.0, 250.0]), 'a load above the cores raises the scale to its peak');
        static::assertStringContainsString('<path class="jm-curve__line" d=""', $this->curve([null, null]));
        static::assertStringContainsString('<path class="jm-curve__line" d="M0,32 L0,32 M120,17 L120,17"', $this->curve([0.0, null, 50.0]), 'a value alone is a dot');
        static::assertStringContainsString('aria-label="Memory &lt;b&gt; over the period', $this->curve([1.0], 'Memory <b>'));
    }

    public function testACurveIsFilledDownToZeroAtTheBottomEdge(): void
    {
        static::assertStringContainsString('<path class="jm-curve__area" d="M30,32 L30,17 L60,32 L60,32 Z"', $this->curve([null, 50.0, 0.0, null, 100.0]), 'a value alone has no area');
        static::assertStringContainsString('<path class="jm-curve__area" d="M0,32 L0,17 L30,17 L30,32 Z M90,32 L90,2 L120,2 L120,32 Z"', $this->curve([50.0, 50.0, null, 100.0, 100.0]));
        static::assertStringContainsString('<path class="jm-curve__area" d=""', $this->curve([null, null]));
        static::assertStringNotContainsString('jm-curve__base', $this->curve([null, null]));
        static::assertStringContainsString('<path class="jm-curve__area" d="M0,32 L0,32 L40,20 L80,2 L120,26 L120,32 Z"', $this->curve([0, 2, 5, 1], 'Requests', 'count'));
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
        static::assertStringStartsWith('<div class="jm-curve" data-jm-curve-last="1765000000" data-jm-curve-step="60" data-jm-curve-points="[[28.3,&quot;12.3' . "\u{a0}" . '%&quot;],null,[17,&quot;50' . "\u{a0}" . '%&quot;]]">', $this->curve([12.34, null, 50.0]));
        static::assertStringContainsString('data-jm-curve-points="[[32,&quot;0&quot;],[2,&quot;1,204&quot;]]"', $this->curve([0, 1204], 'Requests', 'count'));
    }

    public function testTheOtherServersAreDrawnBehindAndTellTheirValueAndNameWhereTheServerHasNone(): void
    {
        $curve = $this->extension->curve(new Series([null, null, 50.0], 1_765_000_000, 60, [
            new OtherSeries('web<1>', [null, 100.0, 100.0]),
            new OtherSeries(null, [0.0, 0.0, null]),
        ]), 'CPU', 'percent');

        static::assertStringContainsString('<path class="jm-curve__area" d=""/><path class="jm-curve__other" d="M60,2 L120,2" fill="none" vector-effect="non-scaling-stroke"/><path class="jm-curve__other" d="M0,32 L60,32" fill="none" vector-effect="non-scaling-stroke"/><path class="jm-curve__line" d="M120,17 L120,17"', $curve);
        static::assertStringContainsString('aria-label="CPU over the period, peak 50' . "\u{a0}" . '%, with 2 other servers"', $curve);
        static::assertSame([[32, "0\u{a0}%", 'Another server'], [2, "100\u{a0}%", 'web<1>'], [17, "50\u{a0}%"]], json_decode((string) (new Crawler($curve))->filter('.jm-curve')->attr('data-jm-curve-points'), true));

        $older = $this->extension->curve(new Series([null, null], 1_765_000_000, 60, [new OtherSeries('web1', [200.0, 100.0])]), 'CPU', 'percent');
        static::assertStringContainsString('<path class="jm-curve__other" d="M0,2 L120,17"', $older, 'another server raises the scale to its peak');
        static::assertStringContainsString('aria-label="CPU over the period, with 1 other server"', $older, 'without a measure of its own, no peak is told');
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
