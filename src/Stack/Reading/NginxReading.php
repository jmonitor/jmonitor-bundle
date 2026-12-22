<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Metric\Ratios;
use Jmonitor\JmonitorBundle\Stack\Metric\SupportStatus;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final readonly class NginxReading
{
    private const SINCE_START = 'since Nginx started';

    /** What Nginx takes for a directive its configuration does not write, whatever the way it was built. */
    private const DEFAULTS = [
        'worker_processes' => '1',
        'worker_connections' => 512,
        'sendfile' => 'off',
        'tcp_nopush' => 'off',
        'tcp_nodelay' => 'on',
        'keepalive_timeout' => 75,
        'gzip' => 'off',
        'server_tokens' => 'on',
        'ssl_prefer_server_ciphers' => 'off',
    ];

    /**
     * @param ?int         $maxConnections  worker_processes × worker_connections, null when either is unknown
     * @param ?int         $refused         connections accepted and not handled, since Nginx started
     * @param ?int         $refusedRecently between the last two samples
     * @param ?string      $workerProcesses "auto" followed by the CPU count it stands for, when known
     * @param ?string      $accessLog       the file of access_log, without the name of its format
     * @param ?string      $errorLogLevel   the level given after the file of error_log, or "error", the level Nginx takes without one
     * @param list<string> $defaults        the directives the configuration does not write, whose value is the default of Nginx
     */
    private function __construct(
        public ?string $version,
        public ?SupportStatus $support,
        public ?int $active,
        public ?int $reading,
        public ?int $writing,
        public ?int $waiting,
        public ?int $maxConnections,
        public ?float $connectionsPercent,
        public Rate $requestsPerSecond,
        public Rate $requestsPerConnection,
        public ?int $refused,
        public ?int $refusedRecently,
        public ?int $accepted,
        public ?int $handled,
        public ?int $requests,
        public ?string $workerProcesses,
        public ?int $workerConnections,
        public ?int $keepaliveTimeout,
        public ?string $gzip,
        public ?string $serverTokens,
        public ?string $sslProtocols,
        public ?string $configPath,
        public ?string $user,
        public ?string $accessLog,
        public ?string $errorLog,
        public ?string $errorLogLevel,
        public ?string $sendfile,
        public ?string $tcpNopush,
        public ?string $tcpNodelay,
        public ?string $sslPreferServerCiphers,
        public array $defaults = [],
    ) {}

    public function isDefault(string $directive): bool
    {
        return in_array($directive, $this->defaults, true);
    }

    public static function of(ComponentSnapshot $snapshot, \DateTimeImmutable $today): self
    {
        $data = $snapshot->data('nginx.config');
        $config = is_array($data['config'] ?? null) ? $data['config'] : [];
        $status = $snapshot->data('nginx')['status'] ?? null;
        $status = is_array($status) ? $status : [];
        $delta = $snapshot->delta('nginx');

        $version = Values::string($data['version'] ?? null);
        $defaults = [];

        if (Values::string($config['config_path'] ?? null) !== null) {
            foreach (self::DEFAULTS + ['ssl_protocols' => self::defaultProtocols($version)] as $directive => $default) {
                if (($config[$directive] ?? null) === null && $default !== null) {
                    $config[$directive] = $default;
                    $defaults[] = $directive;
                }
            }
        }

        $processes = Values::string($config['worker_processes'] ?? null);
        $cpus = Values::int($data['cpu_count'] ?? null);
        $processCount = $processes === 'auto' ? $cpus : Values::int($processes);
        $workerConnections = Values::int($config['worker_connections'] ?? null);
        $maxConnections = $processCount === null || $workerConnections === null ? null : Values::int($processCount * $workerConnections);

        $active = Values::int($status['active'] ?? null);
        $accepts = Values::int($status['accepts'] ?? null);
        $handled = Values::int($status['handled'] ?? null);
        $requests = Values::int($status['requests'] ?? null);
        $accessLog = Values::string($config['access_log'] ?? null);
        $accessLogParts = $accessLog === null ? [] : preg_split('/\s+/', $accessLog, 2);
        $errorLog = Values::string($config['error_log'] ?? null);
        $errorLogParts = $errorLog === null ? [] : preg_split('/\s+/', $errorLog, 2);
        $acceptedLately = $delta?->getValue('status.accepts');
        $handledLately = $delta?->getValue('status.handled');

        return new self(
            $version,
            EndOfLife::status($snapshot->data('eol.nginx'), $version, $today),
            $active,
            Values::int($status['reading'] ?? null),
            Values::int($status['writing'] ?? null),
            Values::int($status['waiting'] ?? null),
            $maxConnections,
            Values::percent($active, $maxConnections),
            Ratios::perSecond($delta, 'status.requests', 'req/s', $requests),
            Ratios::average($delta, 'status.requests', 'status.handled', $requests, $handled, '', self::SINCE_START),
            $accepts === null || $handled === null ? null : Values::int(max(0, $accepts - $handled)),
            $acceptedLately === null || $handledLately === null ? null : Values::int(max(0, $acceptedLately - $handledLately)),
            $accepts,
            $handled,
            $requests,
            $processes === 'auto' && $cpus !== null ? sprintf('auto (%d %s)', $cpus, $cpus === 1 ? 'CPU' : 'CPUs') : $processes,
            $workerConnections,
            Values::int($config['keepalive_timeout'] ?? null),
            Values::string($config['gzip'] ?? null),
            Values::string($config['server_tokens'] ?? null),
            Values::string($config['ssl_protocols'] ?? null),
            Values::string($config['config_path'] ?? null),
            Values::string($config['user'] ?? null),
            $accessLogParts === false || $accessLogParts === [] ? null : $accessLogParts[0],
            $errorLogParts === false || $errorLogParts === [] ? null : $errorLogParts[0],
            $errorLogParts === false || $errorLogParts === [] ? null : $errorLogParts[1] ?? 'error',
            Values::string($config['sendfile'] ?? null),
            Values::string($config['tcp_nopush'] ?? null),
            Values::string($config['tcp_nodelay'] ?? null),
            Values::string($config['ssl_prefer_server_ciphers'] ?? null),
            $defaults,
        );
    }

    /**
     * The protocols Nginx accepts without ssl_protocols: TLSv1.3 came with 1.23.4, TLSv1 and TLSv1.1 left with 1.27.3.
     */
    private static function defaultProtocols(?string $version): ?string
    {
        if ($version === null || preg_match('/^\d+\.\d+\.\d+/', $version) !== 1) {
            return null;
        }

        return match (true) {
            version_compare($version, '1.27.3', '>=') => 'TLSv1.2 TLSv1.3',
            version_compare($version, '1.23.4', '>=') => 'TLSv1 TLSv1.1 TLSv1.2 TLSv1.3',
            default => 'TLSv1 TLSv1.1 TLSv1.2',
        };
    }
}
