<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\PhpReading;
use Jmonitor\JmonitorBundle\Stack\Screen\Marks;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class PhpDetail implements DetailInterface
{
    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'php', $now, $reading, static function () use ($snapshot, $findings, $now): array {
            $php = PhpReading::of($snapshot, new \DateTimeImmutable('@' . $now));
            $boxes = [self::opcache($php, $findings, $snapshot)];

            if ($php->apcuEnabled) {
                $boxes[] = FigureBox::ofFigures('APCu', [
                    Sections::percentage('Memory', $php->apcuMemoryPercent, Sections::mark($findings, 'php.apcu_memory'), Sections::share($php->apcuUsed, $php->apcuTotal)),
                    self::hitRate($php->apcuHitRate, null, $snapshot),
                ]);
            }

            if ($php->fpm) {
                $boxes[] = FigureBox::ofFigures('PHP-FPM', self::fpm($php, $findings, $snapshot));
            }

            $boxes[] = FigureBox::ofFigures('Runtime', self::runtime($php, $findings));

            return $boxes;
        });
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<Figure>
     */
    private static function runtime(PhpReading $php, array $findings): array
    {
        return [
            new Figure('SAPI', Sections::value($php->sapi)),
            new Figure('memory_limit', match (true) {
                $php->memoryUnlimited => 'unlimited',
                $php->memoryLimit === null => Sections::MISSING,
                default => Figures::bytes($php->memoryLimit),
            }, setting: true),
            new Figure('max_execution_time', match ($php->maxExecutionTime) {
                null => Sections::MISSING,
                0 => 'unlimited',
                default => Sections::unbroken($php->maxExecutionTime . ' s'),
            }, setting: true),
            new Figure('display_errors', self::onOff($php->displayErrors), mark: Sections::mark($findings, 'php.display_errors'), setting: true),
            new Figure(
                'realpath_cache_size',
                $php->realpathCacheSize === null ? Sections::MISSING : Figures::bytes($php->realpathCacheSize),
                mark: Sections::mark($findings, 'php.realpath_cache_size'),
                setting: true,
            ),
        ];
    }

    /**
     * @param list<Finding> $findings
     */
    private static function opcache(PhpReading $php, array $findings, ComponentSnapshot $snapshot): FigureBox
    {
        if (!$php->opcacheEnabled) {
            return FigureBox::ofFigures('OPcache', [new Figure('Status', match (true) {
                $php->opcacheAbsent => 'not available',
                $php->opcacheRunning === false => 'off',
                default => Sections::MISSING,
            }, mark: Sections::mark($findings, 'php.opcache_disabled'))]);
        }

        $wasted = $php->opcacheUsed === null || $php->opcacheWasted === null || $php->opcacheTotal === null
            ? null
            : sprintf('%s used and %s wasted, of %s', Figures::bytes($php->opcacheUsed), Figures::bytes($php->opcacheWasted), Figures::bytes($php->opcacheTotal));

        return FigureBox::ofFigures('OPcache', [
            Sections::percentage('Memory', $php->opcacheMemoryPercent, Sections::mark($findings, 'php.opcache_memory'), $wasted),
            self::hitRate($php->opcacheHitRate, Sections::mark($findings, 'php.opcache_hit_rate'), $snapshot),
        ]);
    }

    private static function hitRate(Rate $rate, ?Mark $mark, ComponentSnapshot $snapshot): Figure
    {
        return Sections::percentage('Hit rate', $rate->value, $mark, Sections::span($rate, $snapshot, 'php'));
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<Figure>
     */
    private static function fpm(PhpReading $php, array $findings, ComponentSnapshot $snapshot): array
    {
        $requests = $php->fpmRequestsPerSecond;

        return [
            new Figure('Busy workers', $php->fpmActive === null || $php->fpmTotal === null ? Sections::MISSING : Sections::fraction($php->fpmActive, $php->fpmTotal)),
            new Figure('Pool', Sections::value($php->fpmPool)),
            new Figure('Process manager', Sections::value($php->fpmProcessManager)),
            new Figure(
                'Requests',
                $requests->value === null ? Sections::MISSING : Sections::unbroken(Sections::decimal($requests->value, 1) . ' ' . $requests->unit),
                Sections::span($requests, $snapshot, 'php'),
            ),
            new Figure('Queue', Sections::value($php->fpmQueue === null ? null : (string) $php->fpmQueue), mark: Sections::mark($findings, 'php.fpm_queue')),
            self::maxChildren($php, $findings, $snapshot->delta('php')?->elapsed),
            new Figure(
                'Slow requests',
                Sections::value($php->fpmSlowRequests === null ? null : (string) $php->fpmSlowRequests),
                $php->fpmSlowRequests === null ? null : PhpReading::SINCE_FPM_START,
            ),
        ];
    }

    /**
     * @param list<Finding> $findings
     */
    private static function maxChildren(PhpReading $php, array $findings, ?int $elapsed): Figure
    {
        $finding = Sections::finding($findings, 'php.fpm_max_children');
        $recent = $finding?->severity === Severity::Warning && $elapsed !== null && $php->fpmMaxChildrenReachedRecently !== null;
        $count = $recent ? (int) $php->fpmMaxChildrenReachedRecently : $php->fpmMaxChildrenReached;

        return new Figure(
            'pm.max_children reached',
            match ($count) {
                null => Sections::MISSING,
                0 => 'never',
                default => Sections::unbroken(Figures::times($count)),
            },
            match (true) {
                $count === null => null,
                $recent => Figures::lastSeconds((int) $elapsed),
                default => PhpReading::SINCE_FPM_START,
            },
            $finding === null ? null : Marks::severity($finding->severity),
            setting: true,
        );
    }

    private static function onOff(?bool $value): string
    {
        return match ($value) {
            true => 'on',
            false => 'off',
            null => Sections::MISSING,
        };
    }
}
