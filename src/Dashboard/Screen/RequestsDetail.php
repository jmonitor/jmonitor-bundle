<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Percentile;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\HidingScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\Heading;
use Jmonitor\JmonitorBundle\Dashboard\View\Histogram;
use Jmonitor\JmonitorBundle\Dashboard\View\HistogramBar;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Dashboard\View\Plot;
use Jmonitor\JmonitorBundle\Dashboard\View\PlotSeries;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareBar;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareLine;
use Jmonitor\JmonitorBundle\Dashboard\View\ShareList;
use Jmonitor\JmonitorBundle\Dashboard\View\SharePart;
use Jmonitor\JmonitorBundle\Dashboard\View\Tile;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Storage\Read\ReportRow;
use Jmonitor\JmonitorBundle\Storage\Read\Series;
use Jmonitor\JmonitorBundle\Storage\Read\Timeline;

/**
 * @internal the cards of the Requests screen: the traffic, the responses by the family of their status and the response time
 *
 * @phpstan-type Sum array{requests: int, total: float, max: float, slow: int, statuses: array<string, int>, bounds: array<string, int>, sql: float, http: float, queries: float, measured: int, memory: float, highest: float}
 */
final class RequestsDetail
{
    /** The families of statuses, in the order they are drawn, each with what it means. */
    public const FAMILIES = ['2xx' => 'Success', '3xx' => 'Redirection', '4xx' => 'Client error', '5xx' => 'Server error'];
    private const SERVER_ERRORS = 'requests.server_errors';
    private const SLOW = 'requests.slow';
    private const FASTER = '95 % of the requests are faster.';

    /**
     * @param array<string, int> $slowRoutes    route name or pattern => its own threshold, in ms
     * @param list<string>       $ignoredRoutes route names or patterns not recorded
     */
    public function __construct(
        private readonly ApplicationChecks $checks,
        private readonly int $slowThresholdMs,
        private readonly array $slowRoutes,
        private readonly array $ignoredRoutes,
    ) {}

    /** @return non-empty-list<string> the metric types its plots read bucket by bucket */
    public static function metrics(): array
    {
        return [
            Metric::REQUEST_DURATION,
            ...array_map(static fn(string $family): string => Metric::REQUEST_STATUS_PREFIX . $family, array_keys(self::FAMILIES)),
            ...array_map(static fn(int|string $bound): string => Metric::REQUEST_DURATION_LE_PREFIX . $bound, [...Metric::DURATION_BOUNDS_MS, Metric::DURATION_OVERFLOW]),
        ];
    }

    /**
     * @param non-empty-list<ReportRow> $rows     every route of the period, the other ones included
     * @param ?Series                   $series   the requests of each bucket, as the report counted them
     * @param Timeline                  $timeline the values of metrics() in each bucket
     * @param list<string>              $hidden   the families left out of the plot of the responses
     *
     * @return list<Heading|DetailRow>
     */
    public function rows(array $rows, ?Series $series, Timeline $timeline, Period $period, array $hidden): array
    {
        $sum = self::sum($rows);
        $interval = self::interval($timeline->bucketSeconds);
        $errors = $sum['statuses']['5xx'] > 0 ? $this->checks->severity(self::SERVER_ERRORS) : null;
        $slow = $sum['slow'] > 0 ? $this->checks->severity(self::SLOW) : null;
        $series ??= new Series($timeline->counts(Metric::REQUEST_DURATION), $timeline->lastBucket, $timeline->bucketSeconds);

        return [
            new Heading('requests-traffic', 'Traffic'),
            new DetailRow([
                $this->traffic($sum, $series, $period, $interval),
                self::plotted('requests-traffic-plot', 'Requests per ' . $interval, new Plot(
                    'requests-traffic',
                    'Requests',
                    Plot::AREA,
                    [new PlotSeries('requests', 'Requests', $series->values, filled: true)],
                    $series->lastBucket,
                    $series->bucketSeconds,
                )),
            ]),
            new Heading('requests-responses', 'Responses', $errors === null ? null : new Mark($errors->tone(), $errors->label())),
            new DetailRow([
                self::responses($sum, $errors?->tone()),
                self::plotted('requests-responses-plot', 'Responses per ' . $interval, self::statusPlot($timeline, $hidden)),
            ]),
            new Heading('requests-time', 'Response time', $slow === null ? null : new Mark($slow->tone(), $slow->label())),
            new DetailRow([
                $this->time($sum, $slow?->tone()),
                self::plotted('requests-time-plot', 'Average and p95 per ' . $interval, $this->timePlot($timeline)),
            ]),
            new DetailRow([
                new DetailCard('requests-distribution', 'Distribution', [new DetailZone([$this->histogram($sum)])], weight: 2),
                new DetailCard('requests-average', 'An average request', [new DetailZone([self::split($sum), new FigureList(self::averageFigures($sum))])]),
                new DetailCard('requests-config', 'Config', [new DetailZone([new FigureList($this->settings())])], aside: true),
            ]),
        ];
    }

    /**
     * @param list<ReportRow> $rows
     *
     * @return Sum
     */
    private static function sum(array $rows): array
    {
        $sum = ['requests' => 0, 'total' => 0.0, 'max' => 0.0, 'slow' => 0, 'statuses' => array_fill_keys(array_keys(self::FAMILIES), 0), 'bounds' => [], 'sql' => 0.0, 'http' => 0.0, 'queries' => 0.0, 'measured' => 0, 'memory' => 0.0, 'highest' => 0.0];

        foreach ($rows as $row) {
            $sum['requests'] += $row->count(Metric::REQUEST_DURATION);
            $sum['total'] += $row->sum(Metric::REQUEST_DURATION);
            $sum['max'] = max($sum['max'], $row->max(Metric::REQUEST_DURATION));
            $sum['slow'] += $row->count(Metric::REQUEST_SLOW);
            $sum['sql'] += $row->sum(Metric::REQUEST_SQL_TIME);
            $sum['http'] += $row->sum(Metric::REQUEST_HTTP_TIME);
            $sum['queries'] += $row->sum(Metric::REQUEST_SQL_COUNT);
            $sum['measured'] += $row->count(Metric::REQUEST_MEMORY);
            $sum['memory'] += $row->sum(Metric::REQUEST_MEMORY);
            $sum['highest'] = max($sum['highest'], $row->max(Metric::REQUEST_MEMORY));

            foreach (array_keys(self::FAMILIES) as $family) {
                $sum['statuses'][$family] += $row->count(Metric::REQUEST_STATUS_PREFIX . $family);
            }

            foreach ($row->countsByPrefix(Metric::REQUEST_DURATION_LE_PREFIX) as $bound => $count) {
                $sum['bounds'][$bound] = ($sum['bounds'][$bound] ?? 0) + $count;
            }
        }

        return $sum;
    }

    /**
     * @param Sum    $sum
     * @param Series $series the requests of each bucket
     */
    private function traffic(array $sum, Series $series, Period $period, string $interval): DetailCard
    {
        $peak = max(0, ...array_map(static fn(int|float|null $value): float => (float) $value, $series->values));

        return new DetailCard('requests-traffic', 'Traffic', [new DetailZone([
            new BigValue('Requests', Format::number($sum['requests']), labelled: true),
            new FigureList([
                new Figure('Average rate', self::perMinute($sum['requests'] * 60 / $period->value), 'Over the whole period.'),
                new Figure('Peak', self::perMinute($peak * 60 / $series->bucketSeconds), 'The busiest ' . $interval . '.'),
            ]),
        ])], untitled: true);
    }

    /**
     * @param Sum               $sum
     * @param 'warn'|'bad'|null $errors the tone of the check the server errors raise
     */
    private static function responses(array $sum, ?string $errors): DetailCard
    {
        $counted = array_sum($sum['statuses']);
        $passed = $sum['statuses']['2xx'] + $sum['statuses']['3xx'];
        $rate = $counted > 0 ? $passed * 100 / $counted : null;
        $lines = [];

        foreach (self::FAMILIES as $family => $meaning) {
            $count = $sum['statuses'][$family];
            $percent = $counted > 0 ? $count * 100 / $counted : 0.0;
            $lines[] = new ShareLine($family, $family, $count, Format::number($count), $percent, self::share($percent), $family === '5xx' ? $errors : null, $meaning);
        }

        return new DetailCard('requests-responses', 'Responses', [new DetailZone([
            $rate === null
                ? new Gauge('Success rate', Tile::NO_VALUE, null, 'info', hint: 'No response with a status from 200 to 599.')
                : new Gauge('Success rate', Figures::percent($rate), $rate, 'info', detail: Format::number($passed) . ' / ' . Format::number($counted), hint: '2xx and 3xx responses.'),
            new ShareList('Responses by status', $lines),
        ])], untitled: true);
    }

    /**
     * @param Sum               $sum
     * @param 'warn'|'bad'|null $slow the tone of the check the slow requests raise
     */
    private function time(array $sum, ?string $slow): DetailCard
    {
        $quantile = static fn(float $share): string => Format::duration(Percentile::estimate($sum['bounds'], $share, $sum['max']));

        return new DetailCard('requests-time', 'Response time', [new DetailZone([
            new BigValue('Average', Format::duration($sum['total'] / max(1, $sum['requests'])), labelled: true, hint: 'The mean response time.'),
            new BigValue('p95', $quantile(0.95), labelled: true, hint: self::FASTER),
            new FigureList([
                new Figure('Median', $quantile(0.5), 'Half of the requests are faster.'),
                new Figure('p99', $quantile(0.99), '99 % of the requests are faster.'),
                new Figure('Slowest', Format::duration($sum['max'])),
                new Figure(
                    'Slow requests',
                    Format::number($sum['slow']),
                    SlowRequestsCheck::limit($this->slowThresholdMs, $this->slowRoutes),
                    badge: $slow,
                    detail: $sum['slow'] > 0 ? self::share($sum['slow'] * 100 / max(1, $sum['requests'])) : null,
                ),
            ]),
        ])], untitled: true);
    }

    /** @param list<string> $hidden */
    private static function statusPlot(Timeline $timeline, array $hidden): Plot
    {
        $series = [];

        foreach (self::FAMILIES as $family => $meaning) {
            $series[] = new PlotSeries($family, $family, $timeline->counts(Metric::REQUEST_STATUS_PREFIX . $family), hidden: \in_array($family, $hidden, true), hint: $meaning);
        }

        return new Plot('requests-responses', 'Responses by status', Plot::BARS, $series, $timeline->lastBucket, $timeline->bucketSeconds, parameter: HidingScreenInterface::PARAMETER);
    }

    private function timePlot(Timeline $timeline): Plot
    {
        $average = [];
        $p95 = [];

        for ($rank = 0; $rank < $timeline->length; ++$rank) {
            $duration = $timeline->at(Metric::REQUEST_DURATION, $rank);
            $bounds = $timeline->countsByPrefix(Metric::REQUEST_DURATION_LE_PREFIX, $rank);
            $average[] = $duration === null || $duration->count <= 0 ? null : $duration->sum / $duration->count;
            $p95[] = $duration === null || array_sum($bounds) <= 0 ? null : Percentile::estimate($bounds, 0.95, $duration->max);
        }

        return new Plot(
            'requests-time',
            'Response time',
            Plot::LINES,
            [new PlotSeries('average', 'Average', $average, filled: true), new PlotSeries('p95', 'p95', $p95, hint: self::FASTER)],
            $timeline->lastBucket,
            $timeline->bucketSeconds,
            'duration',
            (float) $this->slowThresholdMs,
            'slow, from ' . Format::duration($this->slowThresholdMs),
        );
    }

    /** @param Sum $sum */
    private function histogram(array $sum): Histogram
    {
        $bounds = [...Metric::DURATION_BOUNDS_MS, Metric::DURATION_OVERFLOW];
        $total = array_sum($sum['bounds']);
        $marks = ['median' => 0.5, 'p95' => 0.95];
        $bars = [];
        $cumulated = 0;
        $limitAfter = null;

        foreach ($bounds as $rank => $bound) {
            $count = $sum['bounds'][(string) $bound] ?? 0;
            $reached = [];

            foreach ($marks as $mark => $share) {
                if ($count > 0 && $cumulated + $count >= $share * $total) {
                    $reached[] = $mark;
                    unset($marks[$mark]);
                }
            }

            $cumulated += $count;
            $bars[] = new HistogramBar($bound === Metric::DURATION_OVERFLOW ? 'more' : self::bound((int) $bound), $count, Format::number($count), $reached);

            if ($bound === $this->slowThresholdMs) {
                $limitAfter = $rank;
            }
        }

        return new Histogram('Requests by response time', $bars, $limitAfter, 'slow', 'Requests by response time, up to each bound.');
    }

    /** @param Sum $sum */
    private static function split(array $sum): ShareBar
    {
        $requests = max(1, $sum['requests']);
        $sql = $sum['sql'] / $requests;
        $http = $sum['http'] / $requests;
        $php = max(0.0, $sum['total'] / $requests - $sql - $http);
        $part = static fn(string $kind, string $label, float $ms, string $hint): SharePart => new SharePart($kind, $label, (int) round($ms * 1000), $ms > 0 ? Format::duration($ms) : '0 ms', $hint);

        return new ShareBar('Where the average goes', [
            $part('php', 'PHP', $php, 'What SQL and outgoing HTTP leave.'),
            $part('sql', 'SQL', $sql, 'The queries of the request.'),
            $part('http', 'HTTP', $http, 'The outgoing HTTP calls of the request.'),
        ], 'info');
    }

    /**
     * @param Sum $sum
     *
     * @return list<Figure>
     */
    private static function averageFigures(array $sum): array
    {
        $figures = [new Figure('SQL queries', Format::number($sum['queries'] / max(1, $sum['requests']), 1), 'Per request, on average.')];

        if ($sum['measured'] > 0) {
            $figures[] = new Figure('Peak memory', Figures::bytes((int) round($sum['memory'] / $sum['measured'])), 'The peak memory of a request, on average.');
            $figures[] = new Figure('Highest peak', Figures::bytes((int) round($sum['highest'])), 'The peak memory of the request that used the most.');
        }

        return $figures;
    }

    /** @return list<Figure> */
    private function settings(): array
    {
        $routes = array_map(static fn(string $route, int $ms): string => $route . ' ' . Format::duration($ms), array_keys($this->slowRoutes), $this->slowRoutes);

        return [
            new Figure('slow_threshold', Format::duration($this->slowThresholdMs), setting: true),
            new Figure('slow_routes', $routes === [] ? 'none' : Format::count(\count($routes), 'route'), $routes === [] ? null : implode(', ', $routes), setting: true),
            new Figure('ignore_routes', $this->ignoredRoutes === [] ? 'none' : Format::count(\count($this->ignoredRoutes), 'route'), $this->ignoredRoutes === [] ? null : implode(', ', $this->ignoredRoutes), setting: true),
        ];
    }

    private static function plotted(string $key, string $title, Plot $plot): DetailCard
    {
        return new DetailCard($key, $title, [new DetailZone([$plot])], weight: 2);
    }

    private static function interval(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);

        return match (true) {
            $minutes <= 1 => 'minute',
            $minutes < 60 => $minutes . ' minutes',
            default => intdiv($minutes, 60) . ' h' . ($minutes % 60 === 0 ? '' : ' ' . $minutes % 60 . ' min'),
        };
    }

    private static function perMinute(float $rate): string
    {
        return Format::number($rate, $rate < 10 && round($rate, 1) !== round($rate) ? 1 : 0) . ' / min';
    }

    private static function share(float $percent): string
    {
        return $percent > 0 && $percent < 0.1 ? '<' . Figures::percent(0.1) : Figures::percent($percent);
    }

    private static function bound(int $ms): string
    {
        return $ms < 1000 ? $ms . ' ms' : rtrim(rtrim(number_format($ms / 1000, 1), '0'), '.') . ' s';
    }
}
