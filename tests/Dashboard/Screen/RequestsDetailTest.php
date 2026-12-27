<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Screen\RequestsDetail;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Heading;
use Jmonitor\JmonitorBundle\Dashboard\View\Histogram;
use Jmonitor\JmonitorBundle\Dashboard\View\HistogramBar;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotKey;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareList;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Storage\Read\MetricValue;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;
use PHPUnit\Framework\TestCase;

final class RequestsDetailTest extends TestCase
{
    private const NOW = 1800000000;
    private const NBSP = "\u{00A0}";
    private const MB = 1048576;

    public function testThreeSectionsComeUnderTheirHeadingThenTheDistributionAndTheSettings(): void
    {
        $parts = $this->rows();

        static::assertSame(
            [['requests-traffic', 'Traffic'], null, ['requests-responses', 'Responses'], null, ['requests-time', 'Response time'], null, null],
            array_map(static fn(Heading|DetailRow $part): ?array => $part instanceof Heading ? [$part->id, $part->title] : null, $parts),
        );
        static::assertSame(
            [
                [['requests-traffic', 'Traffic', 1, true, false], ['requests-traffic-plot', 'Requests per minute', 2, false, false]],
                [['requests-responses', 'Responses', 1, true, false], ['requests-responses-plot', 'Responses per minute', 2, false, false]],
                [['requests-time', 'Response time', 1, true, false], ['requests-time-plot', 'Average and p95 per minute', 2, false, false]],
                [['requests-distribution', 'Distribution', 2, false, false], ['requests-average', 'An average request', 1, false, false], ['requests-config', 'Config', 1, false, true]],
            ],
            array_map(
                static fn(DetailRow $row): array => array_map(static fn(DetailCard $card): array => [$card->key, $card->title, $card->weight, $card->untitled, $card->aside], $row->items),
                array_values(array_filter($parts, static fn(Heading|DetailRow $part): bool => $part instanceof DetailRow)),
            ),
        );
    }

    public function testTheMetricsOfThePlotsAreTheRequestsTheirStatusesAndTheirBounds(): void
    {
        static::assertSame([
            'request.duration',
            'request.status.2xx', 'request.status.3xx', 'request.status.4xx', 'request.status.5xx',
            'request.duration_le.10', 'request.duration_le.25', 'request.duration_le.50', 'request.duration_le.100', 'request.duration_le.250', 'request.duration_le.500',
            'request.duration_le.1000', 'request.duration_le.2500', 'request.duration_le.5000', 'request.duration_le.10000', 'request.duration_le.inf',
        ], RequestsDetail::metrics());
    }

    public function testTheTrafficCountsEveryRouteAndGivesItsRatesPerMinute(): void
    {
        $card = $this->card($this->rows(), 'requests-traffic');
        [$total, $rates] = $card->zones[0]->parts;

        static::assertInstanceOf(BigValue::class, $total);
        static::assertSame(['Requests', '100', true], [$total->label, $total->value, $total->labelled]);
        static::assertInstanceOf(FigureList::class, $rates);
        static::assertSame(
            [['Average rate', '1.7 / min', 'Over the whole period.'], ['Peak', '30 / min', 'The busiest minute.']],
            array_map(static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->hint], $rates->figures),
        );

        $plot = self::plot($this->card($this->rows(), 'requests-traffic-plot'));
        static::assertSame([Plot::AREA, 'count', self::NOW, 60], [$plot->kind, $plot->unit, $plot->lastBucket, $plot->bucketSeconds]);
        static::assertSame(30, $plot->series[0]->values[59]);
        static::assertSame([], $plot->keys());
    }

    public function testALongerPeriodNamesTheLengthOfItsBucketsAndKeepsItsRatesPerMinute(): void
    {
        $parts = $this->rows(period: Period::SixHours);
        $rates = $this->card($parts, 'requests-traffic')->zones[0]->parts[1];

        static::assertInstanceOf(FigureList::class, $rates);
        static::assertSame(['0.3 / min', '5 / min', 'The busiest 6 minutes.'], [$rates->figures[0]->value, $rates->figures[1]->value, $rates->figures[1]->hint]);
        static::assertSame(
            ['Requests per 6 minutes', 'Responses per 6 minutes', 'Average and p95 per 6 minutes'],
            [$this->card($parts, 'requests-traffic-plot')->title, $this->card($parts, 'requests-responses-plot')->title, $this->card($parts, 'requests-time-plot')->title],
        );
        static::assertSame('Requests per 2 h 48 min', $this->card($this->rows(period: Period::SevenDays), 'requests-traffic-plot')->title);
        static::assertSame('Requests per 24 minutes', $this->card($this->rows(period: Period::OneDay), 'requests-traffic-plot')->title);
    }

    public function testWithoutTheSeriesOfTheReportTheTrafficIsReadInTheTimeline(): void
    {
        $plot = self::plot($this->card($this->rows(series: false), 'requests-traffic-plot'));

        static::assertSame(4, $plot->series[0]->values[59]);
        static::assertSame(self::NOW, $plot->lastBucket);
    }

    public function testTheResponsesShareTheFourFamiliesAndTheSuccessRateCountsTheFirstTwo(): void
    {
        $parts = $this->rows();
        [$gauge, $list] = $this->card($parts, 'requests-responses')->zones[0]->parts;

        static::assertInstanceOf(Gauge::class, $gauge);
        static::assertSame(['Success rate', '94' . self::NBSP . '%', 94.0, 'info', '94 / 100'], [$gauge->label, $gauge->value, $gauge->percent, $gauge->tone, $gauge->detail]);
        static::assertInstanceOf(ShareList::class, $list);
        static::assertSame(
            [
                ['2xx', '2xx', 90, '90', 90.0, '90' . self::NBSP . '%', null, 'Success'],
                ['3xx', '3xx', 4, '4', 4.0, '4' . self::NBSP . '%', null, 'Redirection'],
                ['4xx', '4xx', 4, '4', 4.0, '4' . self::NBSP . '%', null, 'Client error'],
                ['5xx', '5xx', 2, '2', 2.0, '2' . self::NBSP . '%', 'bad', 'Server error'],
            ],
            array_map(static fn(ShareLine $line): array => [$line->kind, $line->name, $line->count, $line->value, $line->percent, $line->share, $line->tone, $line->hint], $list->lines),
        );
        $heading = $parts[2];
        static::assertInstanceOf(Heading::class, $heading);
        static::assertSame(['bad', 'Critical'], [$heading->mark?->tone, $heading->mark?->label]);
    }

    public function testAFamilyThatCountsLessThanATenthOfAPercentSaysSo(): void
    {
        $rows = [self::route('GET app_a', [Metric::REQUEST_DURATION => [5000, 5000.0, 10.0], Metric::REQUEST_STATUS_PREFIX . '2xx' => [4999, 0.0, 0.0], Metric::REQUEST_STATUS_PREFIX . '4xx' => [1, 0.0, 0.0]])];
        $list = $this->card($this->rows($rows), 'requests-responses')->zones[0]->parts[1];

        static::assertInstanceOf(ShareList::class, $list);
        static::assertSame(['99.9' . self::NBSP . '%', '0' . self::NBSP . '%', '<0.1' . self::NBSP . '%', '0' . self::NBSP . '%'], array_map(static fn(ShareLine $line): string => $line->share, $list->lines));
    }

    public function testWithoutAStatusTheSuccessRateHasNoValue(): void
    {
        $gauge = $this->card($this->rows([self::route('GET app_a', [Metric::REQUEST_DURATION => [3, 30.0, 10.0]])]), 'requests-responses')->zones[0]->parts[0];

        static::assertInstanceOf(Gauge::class, $gauge);
        static::assertSame([Tile::NO_VALUE, null, null], [$gauge->value, $gauge->percent, $gauge->detail]);
    }

    public function testThePlotOfTheResponsesStacksTheFourFamiliesAndLeavesOutTheHiddenOnes(): void
    {
        $plot = self::plot($this->card($this->rows(hidden: ['2xx']), 'requests-responses-plot'));

        static::assertSame([Plot::BARS, 'hide'], [$plot->kind, $plot->parameter]);
        static::assertSame(
            [['2xx', 3, true, 'Success'], ['3xx', 0, false, 'Redirection'], ['4xx', 0, false, 'Client error'], ['5xx', 1, false, 'Server error']],
            array_map(static fn(PlotSeries $series): array => [$series->kind, $series->values[59], $series->hidden, $series->hint], $plot->series),
        );
        static::assertSame(1.0, $plot->top());
        static::assertSame(['', '2xx,3xx', '2xx,4xx', '2xx,5xx'], array_map(static fn(PlotKey $key): ?string => $key->toggle, $plot->keys()));
    }

    public function testTheResponseTimeGivesTheAverageAndThePercentilesOfEveryRoute(): void
    {
        $parts = $this->rows();
        [$average, $p95, $list] = $this->card($parts, 'requests-time')->zones[0]->parts;

        static::assertInstanceOf(BigValue::class, $average);
        static::assertInstanceOf(BigValue::class, $p95);
        static::assertSame([['Average', '120 ms'], ['p95', '375 ms']], [[$average->label, $average->value], [$p95->label, $p95->value]]);
        static::assertInstanceOf(FigureList::class, $list);
        static::assertSame(
            [['Median', '50 ms', null, null], ['p99', '1.8 s', null, null], ['Slowest', '2.0 s', null, null], ['Slow requests', '2', 'warn', '2' . self::NBSP . '%']],
            array_map(static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->badge, $figure->detail], $list->figures),
        );
        static::assertSame('1.0 s or more.', $list->figures[3]->hint);
        $heading = $parts[4];
        static::assertInstanceOf(Heading::class, $heading);
        static::assertSame(['warn', 'Warning'], [$heading->mark?->tone, $heading->mark?->label]);
    }

    public function testAnIgnoredCheckLeavesItsFigureWithoutToneNorMark(): void
    {
        $parts = $this->rows(checks: new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck()], ['requests.server_errors', 'requests.slow']));
        $list = $this->card($parts, 'requests-responses')->zones[0]->parts[1];
        $figures = $this->card($parts, 'requests-time')->zones[0]->parts[2];

        static::assertInstanceOf(ShareList::class, $list);
        static::assertInstanceOf(FigureList::class, $figures);
        static::assertSame([2, null], [$list->lines[3]->count, $list->lines[3]->tone]);
        static::assertSame(['2', null], [$figures->figures[3]->value, $figures->figures[3]->badge]);
        static::assertSame([null, null], array_map(static fn(Heading|DetailRow $part): ?object => $part instanceof Heading ? $part->mark : null, [$parts[2], $parts[4]]));
    }

    public function testThePlotOfTheResponseTimeAveragesEachBucketAndEstimatesItsP95(): void
    {
        $plot = self::plot($this->card($this->rows(), 'requests-time-plot'));

        static::assertSame([Plot::LINES, 'duration', 1000.0, 'slow, from 1.0 s'], [$plot->kind, $plot->unit, $plot->limit, $plot->limitLabel]);
        static::assertSame(['average', 'p95'], array_map(static fn(PlotSeries $series): string => $series->kind, $plot->series));
        static::assertSame([null, 200.0], [$plot->series[0]->values[58], $plot->series[0]->values[59]]);
        static::assertSame([null, 600.0], [$plot->series[1]->values[58], $plot->series[1]->values[59]], 'an estimate never exceeds the slowest request of its bucket');
        static::assertNull($plot->parameter);
    }

    public function testTheDistributionCountsTheRequestsUpToEachBoundAndMarksTheMedianTheP95AndTheThreshold(): void
    {
        $histogram = $this->card($this->rows(), 'requests-distribution')->zones[0]->parts[0];

        static::assertInstanceOf(Histogram::class, $histogram);
        static::assertSame(
            ['10 ms' => 0, '25 ms' => 0, '50 ms' => 50, '100 ms' => 30, '250 ms' => 12, '500 ms' => 6, '1 s' => 0, '2.5 s' => 2, '5 s' => 0, '10 s' => 0, 'more' => 0],
            array_combine(array_map(static fn(HistogramBar $bar): string => $bar->bound, $histogram->bars), array_map(static fn(HistogramBar $bar): int => $bar->count, $histogram->bars)),
        );
        static::assertSame([2 => ['median'], 5 => ['p95']], array_filter(array_map(static fn(HistogramBar $bar): array => $bar->marks, $histogram->bars)));
        static::assertSame([6, 'slow'], [$histogram->limitAfter, $histogram->limitLabel]);
    }

    public function testAThresholdThatIsNoBoundIsNotMarkedOnTheDistribution(): void
    {
        $histogram = $this->card($this->rows(threshold: 800), 'requests-distribution')->zones[0]->parts[0];

        static::assertInstanceOf(Histogram::class, $histogram);
        static::assertNull($histogram->limitAfter);
    }

    public function testOneBoundCanHoldTheMedianAndTheP95(): void
    {
        $rows = [self::route('GET app_a', [Metric::REQUEST_DURATION => [10, 100.0, 10.0], Metric::REQUEST_DURATION_LE_PREFIX . '10' => [10, 0.0, 0.0]])];
        $histogram = $this->card($this->rows($rows), 'requests-distribution')->zones[0]->parts[0];

        static::assertInstanceOf(Histogram::class, $histogram);
        static::assertSame(['median', 'p95'], $histogram->bars[0]->marks);
    }

    public function testAnAverageRequestSplitsItsTimeAndGivesItsQueriesAndItsMemory(): void
    {
        [$split, $list] = $this->card($this->rows(), 'requests-average')->zones[0]->parts;

        static::assertInstanceOf(ShareBar::class, $split);
        static::assertSame(
            [['php', 'PHP', 80000, '80 ms'], ['sql', 'SQL', 30000, '30 ms'], ['http', 'HTTP', 10000, '10 ms']],
            array_map(static fn(SharePart $part): array => [$part->kind, $part->label, $part->count, $part->value], $split->parts),
        );
        static::assertInstanceOf(FigureList::class, $list);
        static::assertSame(
            [['SQL queries', '2.5'], ['Peak memory', '2' . self::NBSP . 'MB'], ['Highest peak', '8' . self::NBSP . 'MB']],
            array_map(static fn(Figure $figure): array => [$figure->label, $figure->value], $list->figures),
        );
    }

    public function testARequestWithoutSqlNorHttpIsAllPhpAndItsMemoryIsLeftOutWhenNotMeasured(): void
    {
        [$split, $list] = $this->card($this->rows([self::route('GET app_a', [Metric::REQUEST_DURATION => [2, 40.0, 30.0]])]), 'requests-average')->zones[0]->parts;

        static::assertInstanceOf(ShareBar::class, $split);
        static::assertSame(['20 ms', '0 ms', '0 ms'], array_map(static fn(SharePart $part): string => $part->value, $split->parts));
        static::assertInstanceOf(FigureList::class, $list);
        static::assertSame([['SQL queries', '0.0']], array_map(static fn(Figure $figure): array => [$figure->label, $figure->value], $list->figures));
    }

    public function testTheSettingsOfTheRecordingAreListedAside(): void
    {
        $figures = static fn(DetailCard $card): array => array_map(
            static fn(Figure $figure): array => [$figure->label, $figure->value, $figure->hint, $figure->setting],
            $card->zones[0]->parts[0] instanceof FigureList ? $card->zones[0]->parts[0]->figures : [],
        );

        static::assertSame(
            [['slow_threshold', '1.0 s', null, true], ['slow_routes', 'none', null, true], ['ignore_routes', 'none', null, true]],
            $figures($this->card($this->rows(), 'requests-config')),
        );
        static::assertSame(
            [['slow_threshold', '250 ms', null, true], ['slow_routes', '2 routes', 'app_export 3.0 s, api_* 500 ms', true], ['ignore_routes', '1 route', '_wdt', true]],
            $figures($this->card($this->rows(threshold: 250, slowRoutes: ['app_export' => 3000, 'api_*' => 500], ignored: ['_wdt']), 'requests-config')),
        );
    }

    /**
     * @param ?non-empty-list<ReportRow> $rows
     * @param list<string>               $hidden
     * @param array<string, int>         $slowRoutes
     * @param list<string>               $ignored
     *
     * @return list<Heading|DetailRow>
     */
    private function rows(?array $rows = null, Period $period = Period::OneHour, array $hidden = [], bool $series = true, int $threshold = 1000, array $slowRoutes = [], array $ignored = [], ?ApplicationChecks $checks = null): array
    {
        $rows ??= [
            self::route('GET app_a', [
                Metric::REQUEST_DURATION => [60, 6000.0, 2000.0],
                Metric::REQUEST_STATUS_PREFIX . '2xx' => [50, 0.0, 0.0],
                Metric::REQUEST_STATUS_PREFIX . '3xx' => [4, 0.0, 0.0],
                Metric::REQUEST_STATUS_PREFIX . '4xx' => [4, 0.0, 0.0],
                Metric::REQUEST_STATUS_PREFIX . '5xx' => [2, 0.0, 0.0],
                Metric::REQUEST_DURATION_LE_PREFIX . '50' => [10, 0.0, 0.0],
                Metric::REQUEST_DURATION_LE_PREFIX . '100' => [30, 0.0, 0.0],
                Metric::REQUEST_DURATION_LE_PREFIX . '250' => [12, 0.0, 0.0],
                Metric::REQUEST_DURATION_LE_PREFIX . '500' => [6, 0.0, 0.0],
                Metric::REQUEST_DURATION_LE_PREFIX . '2500' => [2, 0.0, 0.0],
                Metric::REQUEST_SLOW => [2, 0.0, 0.0],
                Metric::REQUEST_SQL_TIME => [60, 3000.0, 200.0],
                Metric::REQUEST_SQL_COUNT => [60, 250.0, 12.0],
                Metric::REQUEST_MEMORY => [60, 120.0 * self::MB, 8.0 * self::MB],
            ]),
            self::route('GET app_b', [
                Metric::REQUEST_DURATION => [40, 6000.0, 900.0],
                Metric::REQUEST_STATUS_PREFIX . '2xx' => [40, 0.0, 0.0],
                Metric::REQUEST_DURATION_LE_PREFIX . '50' => [40, 0.0, 0.0],
                Metric::REQUEST_HTTP_TIME => [40, 1000.0, 90.0],
                Metric::REQUEST_MEMORY => [40, 80.0 * self::MB, 3.0 * self::MB],
            ]),
        ];
        $last = $period->bucketFor(self::NOW);
        $timeline = new Timeline([
            Metric::REQUEST_DURATION => [59 => new MetricValue(4, 800.0, 600.0)],
            Metric::REQUEST_STATUS_PREFIX . '2xx' => [59 => new MetricValue(3, 0.0, 0.0)],
            Metric::REQUEST_STATUS_PREFIX . '5xx' => [59 => new MetricValue(1, 0.0, 0.0)],
            Metric::REQUEST_DURATION_LE_PREFIX . '250' => [59 => new MetricValue(3, 0.0, 0.0)],
            Metric::REQUEST_DURATION_LE_PREFIX . '1000' => [59 => new MetricValue(1, 0.0, 0.0)],
        ], $last, $period->bucketSeconds(), 60);
        $detail = new RequestsDetail($checks ?? new ApplicationChecks([new ServerErrorsCheck(), new SlowRequestsCheck()]), $threshold, $slowRoutes, $ignored);

        return $detail->rows($rows, $series ? new Series([...array_fill(0, 59, 1), 30], $last, $period->bucketSeconds()) : null, $timeline, $period, $hidden);
    }

    /** @param array<string, array{int, float, float}> $metrics metric type => its count, its sum and its maximum */
    private static function route(string $key, array $metrics): ReportRow
    {
        return new ReportRow(md5($key), $key, null, array_map(static fn(array $value): MetricValue => new MetricValue(...$value), $metrics));
    }

    /** @param list<Heading|DetailRow> $parts */
    private function card(array $parts, string $key): DetailCard
    {
        foreach ($parts as $part) {
            foreach ($part instanceof DetailRow ? $part->items : [] as $card) {
                if ($card instanceof DetailCard && $card->key === $key) {
                    return $card;
                }
            }
        }

        static::fail(sprintf('No card "%s".', $key));
    }

    private static function plot(DetailCard $card): Plot
    {
        $plot = $card->zones[0]->parts[0];
        static::assertInstanceOf(Plot::class, $plot);

        return $plot;
    }
}
