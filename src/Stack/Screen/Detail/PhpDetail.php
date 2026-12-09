<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\Gauge;
use Jmonitor\JmonitorBundle\Dashboard\View\NameList;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\PhpReading;
use Jmonitor\JmonitorBundle\Stack\Reading\Values;
use Jmonitor\JmonitorBundle\Stack\Screen\Marks;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final class PhpDetail implements DetailInterface
{
    private const MEMORY_WORDS = ['Healthy', 'Almost full', 'Full'];
    private const STILL_FILLING = 'not judged while the cache fills';
    private const E_ALL = 32767;
    private const ERROR_LEVELS = [
        'E_ERROR' => 1, 'E_WARNING' => 2, 'E_PARSE' => 4, 'E_NOTICE' => 8, 'E_CORE_ERROR' => 16, 'E_CORE_WARNING' => 32,
        'E_COMPILE_ERROR' => 64, 'E_COMPILE_WARNING' => 128, 'E_USER_ERROR' => 256, 'E_USER_WARNING' => 512,
        'E_USER_NOTICE' => 1024, 'E_STRICT' => 2048, 'E_RECOVERABLE_ERROR' => 4096, 'E_DEPRECATED' => 8192,
        'E_USER_DEPRECATED' => 16384,
    ];

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        return Sections::of($snapshot, 'php', $now, $reading, function () use ($snapshot, $findings, $now): array {
            $php = PhpReading::of($snapshot, new \DateTimeImmutable('@' . $now));
            $data = $snapshot->data('php');

            return [
                new DetailRow([
                    new DetailColumn([
                        new DetailCard(DetailCard::VERSION, 'Version', [new DetailZone([new BigValue('Version', Sections::value($php->version))])], badges: self::support($php, $snapshot, $now)),
                        new DetailCard('sapi', 'Execution mode (SAPI)', [new DetailZone([new BigValue('SAPI', Sections::value($php->sapi))])]),
                    ], 2),
                    new DetailCard('config', 'Config', [new DetailZone([new FigureList($this->config($php, $data, $findings))])], bounded: true, weight: 3),
                    self::inventory($data),
                ]),
                new DetailRow([$this->opcache($php, $data, $findings, $snapshot)]),
                ...($php->apcuEnabled ? [new DetailRow([$this->apcu($php, $data, $findings, $snapshot)])] : []),
                new DetailRow([self::fpm($php, $findings, $snapshot)]),
            ];
        });
    }

    /**
     * @param array<mixed>  $data
     * @param list<Finding> $findings
     *
     * @return list<Figure>
     */
    private function config(PhpReading $php, array $data, array $findings): array
    {
        $displayErrors = Sections::mark($findings, 'php.display_errors');
        $logErrors = Values::bool($data['log_errors'] ?? null);

        return [
            match (true) {
                $php->memoryUnlimited => new Figure('memory_limit', 'unlimited', setting: true, badge: 'warn'),
                default => new Figure('memory_limit', $php->memoryLimit === null ? Sections::MISSING : Figures::bytes($php->memoryLimit), setting: true),
            },
            match ($php->maxExecutionTime) {
                0 => new Figure('max_execution_time', 'unlimited', setting: true, badge: 'warn'),
                null => new Figure('max_execution_time', Sections::MISSING, setting: true),
                default => new Figure('max_execution_time', Sections::unbroken($php->maxExecutionTime . ' s'), setting: true),
            },
            new Figure('display_errors', self::onOff($php->displayErrors), mark: $displayErrors, setting: true, badge: match (true) {
                $displayErrors !== null, $php->displayErrors === null => null,
                $php->displayErrors === false && $this->checks->judges('php.display_errors') => 'ok',
                default => 'neutral',
            }),
            new Figure('log_errors', self::onOff($logErrors), setting: true, badge: match ($logErrors) {
                true => 'ok',
                false => 'warn',
                null => null,
            }),
            new Figure('error_log', Sections::value(Values::string($data['error_log'] ?? null)), setting: true),
            new Figure('error_reporting', self::errorReporting(Values::int($data['error_reporting'] ?? null)), setting: true),
            new Figure('post_max_size', self::iniBytes($data['post_max_size'] ?? null), setting: true),
            new Figure('upload_max_filesize', self::iniBytes($data['upload_max_filesize'] ?? null), setting: true),
            new Figure('date.timezone', Sections::value(Values::string($data['date.timezone'] ?? null)), setting: true),
            new Figure(
                'realpath_cache_size',
                $php->realpathCacheSize === null ? Sections::MISSING : Figures::bytes($php->realpathCacheSize),
                mark: Sections::mark($findings, 'php.realpath_cache_size'),
                setting: true,
            ),
            new Figure(
                'realpath_cache_ttl',
                $php->realpathCacheTtl === null ? Sections::MISSING : Sections::unbroken($php->realpathCacheTtl . ' s'),
                mark: Sections::mark($findings, 'php.realpath_cache_ttl'),
                setting: true,
            ),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private static function inventory(array $data): DetailCard
    {
        $files = array_values(array_filter(
            [Values::string($data['ini_file'] ?? null), ...(is_array($data['ini_files'] ?? null) ? $data['ini_files'] : [])],
            static fn(mixed $file): bool => is_string($file) && $file !== '',
        ));
        $extensions = array_values(array_filter(is_array($data['loaded_extensions'] ?? null) ? $data['loaded_extensions'] : [], 'is_string'));
        usort($extensions, 'strcasecmp');

        return new DetailCard('inventory', 'INI files and extensions', tabs: [
            new DetailTab('INI files', [new NameList(array_map(static fn(string $file): string => (string) preg_replace('#^.*/(conf\.d/[^/]+)$#', '$1', $file), $files), mono: true)], count($files)),
            new DetailTab('Extensions', [new NameList($extensions, inline: true)], count($extensions)),
        ], bounded: true, weight: 3);
    }

    /**
     * @param array<mixed>  $data
     * @param list<Finding> $findings
     */
    private function opcache(PhpReading $php, array $data, array $findings, ComponentSnapshot $snapshot): DetailCard
    {
        if (!$php->opcacheEnabled) {
            $mark = Sections::mark($findings, 'php.opcache_disabled');

            return new DetailCard('opcache', 'OPcache', badges: [new ValueBadge(
                match (true) {
                    $php->opcacheAbsent => 'Not available',
                    $php->opcacheRunning === false => 'Disabled',
                    default => Sections::MISSING,
                },
                $mark?->tone === 'warn' ? 'warn' : null,
            )]);
        }

        $directives = is_array($data['opcache']['config']['directives'] ?? null) ? $data['opcache']['config']['directives'] : [];
        $memory = is_array($data['opcache']['status']['memory_usage'] ?? null) ? $data['opcache']['status']['memory_usage'] : [];
        $hitRate = $php->opcacheHitRate;
        $hitRateChecked = $this->checks->judges('php.opcache_hit_rate');
        $hitRateJudged = $hitRateChecked && StackChecks::judgesOpcacheHitRate($php);
        $taken = $php->opcacheUsed === null || $php->opcacheWasted === null ? null : $php->opcacheUsed + $php->opcacheWasted;
        $preload = Values::string($directives['opcache.preload'] ?? null);
        $files = Values::int($directives['opcache.max_accelerated_files'] ?? null);

        return new DetailCard('opcache', 'OPcache', [
            new DetailZone([
                Sections::gauge(
                    'Memory usage',
                    $php->opcacheMemoryPercent,
                    $this->checks->judges('php.opcache_memory'),
                    Sections::mark($findings, 'php.opcache_memory'),
                    self::MEMORY_WORDS,
                    Sections::usedOf($taken, $php->opcacheTotal),
                ),
                new FigureList([
                    self::bytes('Used', $php->opcacheUsed),
                    self::bytes('Available', Values::int($memory['free_memory'] ?? null)),
                    self::bytes('Wasted', $php->opcacheWasted),
                ]),
            ], 3),
            new DetailZone([Sections::gauge(
                'Hit rate',
                $hitRate->value,
                $hitRateJudged,
                Sections::mark($findings, 'php.opcache_hit_rate'),
                ['Optimal', 'Inefficient', 'Inefficient'],
                hint: implode(', ', array_filter([
                    Sections::span($hitRate, $snapshot, 'php'),
                    $hitRateChecked && !$hitRateJudged && $hitRate->value !== null ? self::STILL_FILLING : null,
                ])) ?: null,
            )], 2),
            new DetailZone([new FigureList([
                self::bytes('memory_consumption', Values::int($directives['opcache.memory_consumption'] ?? null), true),
                new Figure('preload', $preload === null ? 'Disabled' : 'Active', $preload, setting: true, badge: $preload === null ? 'neutral' : 'ok'),
                match (Values::bool($directives['opcache.validate_timestamps'] ?? null)) {
                    false => new Figure('revalidate_freq', 'Disabled', 'opcache.validate_timestamps is off', setting: true, badge: 'ok'),
                    default => new Figure('revalidate_freq', Sections::value(self::seconds(Values::int($directives['opcache.revalidate_freq'] ?? null))), setting: true),
                },
                new Figure('max_accelerated_files', $files === null ? Sections::MISSING : Figures::count($files), setting: true),
            ], 'Config')], 3),
        ], badges: [
            new ValueBadge('Enabled', 'ok'),
            Values::bool($directives['opcache.enable_cli'] ?? null) === true ? new ValueBadge('CLI: enabled', 'ok') : new ValueBadge('CLI: disabled'),
        ]);
    }

    /**
     * @param array<mixed>  $data
     * @param list<Finding> $findings
     */
    private function apcu(PhpReading $php, array $data, array $findings, ComponentSnapshot $snapshot): DetailCard
    {
        $config = is_array($data['apcu']['config'] ?? null) ? $data['apcu']['config'] : [];
        $ttl = Values::int($config['apc.ttl'] ?? null);

        return new DetailCard('apcu', 'APCu', [
            new DetailZone([Sections::gauge(
                'Memory usage',
                $php->apcuMemoryPercent,
                $this->checks->judges('php.apcu_memory'),
                Sections::mark($findings, 'php.apcu_memory'),
                ['Enough cache', 'Almost full', 'Full'],
                Sections::usedOf($php->apcuUsed, $php->apcuTotal),
            )], 2),
            new DetailZone([Sections::gauge('Hit rate', $php->apcuHitRate->value, false, null, self::MEMORY_WORDS, hint: Sections::span($php->apcuHitRate, $snapshot, 'php'))], 2),
            new DetailZone([new FigureList([
                new Figure('shm_size', self::iniBytes($config['apc.shm_size'] ?? null), setting: true),
                new Figure('segments', Sections::value(self::count(Values::int($data['apcu']['sma_info']['num_seg'] ?? null))), setting: true),
                new Figure('ttl', $ttl === 0 ? '0' : Sections::value(self::seconds($ttl)), setting: true),
            ], 'Config')], 3),
        ], badges: [
            new ValueBadge('Enabled', 'ok'),
            Values::bool($config['apc.enable_cli'] ?? null) === true ? new ValueBadge('CLI: enabled', 'warn') : new ValueBadge('CLI: disabled'),
        ]);
    }

    /**
     * @param list<Finding> $findings
     */
    private static function fpm(PhpReading $php, array $findings, ComponentSnapshot $snapshot): DetailCard
    {
        if (!$php->fpm) {
            return new DetailCard('fpm', 'PHP-FPM', badges: [new ValueBadge('Not detected')]);
        }

        $requests = $php->fpmRequestsPerSecond;

        return new DetailCard('fpm', 'PHP-FPM', [
            new DetailZone([new Gauge(
                'Busy workers',
                $php->fpmActive === null || $php->fpmTotal === null ? Sections::MISSING : Sections::fraction($php->fpmActive, $php->fpmTotal),
                Values::percent($php->fpmActive, $php->fpmTotal),
                'info',
            )], 2),
            new DetailZone([new FigureList([
                new Figure('Pool', Sections::value($php->fpmPool)),
                new Figure('Process manager', Sections::value($php->fpmProcessManager)),
                new Figure(
                    'Requests',
                    $requests->value === null ? Sections::MISSING : Sections::unbroken(Sections::decimal($requests->value, 1) . ' ' . $requests->unit),
                    Sections::span($requests, $snapshot, 'php'),
                ),
            ])], 3),
            new DetailZone([new FigureList([
                new Figure('Queue', Sections::value($php->fpmQueue === null ? null : (string) $php->fpmQueue), mark: Sections::mark($findings, 'php.fpm_queue')),
                self::maxChildren($php, $findings, $snapshot->delta('php')?->elapsed),
                new Figure(
                    'Slow requests',
                    Sections::value($php->fpmSlowRequests === null ? null : (string) $php->fpmSlowRequests),
                    $php->fpmSlowRequests === null ? null : PhpReading::SINCE_FPM_START,
                ),
            ])], 3),
        ]);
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

    /**
     * @return list<ValueBadge>
     */
    private static function support(PhpReading $php, ComponentSnapshot $snapshot, int $now): array
    {
        $badge = Sections::support($php->support, EndOfLife::dates($snapshot->data('eol.php'), $php->version), $now);

        return $badge === null ? [] : [$badge];
    }

    /**
     * Such as "E_ALL & ~E_DEPRECATED", or the levels it holds when more than three are left out.
     */
    private static function errorReporting(?int $level): string
    {
        if ($level === null) {
            return Sections::MISSING;
        }

        $all = $level & self::E_ALL;
        $missing = array_keys(array_filter(self::ERROR_LEVELS, static fn(int $bit): bool => ($all & $bit) === 0));

        if (count($missing) <= 3) {
            return implode(' & ~', ['E_ALL', ...$missing]);
        }

        return implode(' | ', array_keys(array_filter(self::ERROR_LEVELS, static fn(int $bit): bool => ($all & $bit) !== 0))) ?: '0';
    }

    private static function iniBytes(mixed $value): string
    {
        $bytes = Values::iniBytes($value);

        return match (true) {
            $bytes === false => 'unlimited',
            $bytes === null => Sections::MISSING,
            default => Figures::bytes($bytes),
        };
    }

    private static function bytes(string $label, ?int $bytes, bool $setting = false): Figure
    {
        return new Figure($label, $bytes === null ? Sections::MISSING : Figures::bytes($bytes), setting: $setting);
    }


    private static function seconds(?int $seconds): ?string
    {
        return $seconds === null ? null : $seconds . Sections::NBSP . 's';
    }

    private static function count(?int $count): ?string
    {
        return $count === null ? null : (string) $count;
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
