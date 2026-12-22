<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Rate;
use Jmonitor\JmonitorBundle\Stack\Metric\RateSource;
use Jmonitor\JmonitorBundle\Stack\Metric\Ratios;
use Jmonitor\JmonitorBundle\Stack\Metric\SupportStatus;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final readonly class ApacheReading
{
    private const SINCE_START = 'since Apache started';

    /** What a worker does in each busy state of the scoreboard of mod_status, in the order of its legend. */
    private const BUSY_STATES = [
        'S' => 'Starting up',
        'R' => 'Reading request',
        'W' => 'Sending reply',
        'K' => 'Keepalive',
        'D' => 'DNS lookup',
        'C' => 'Closing connection',
        'L' => 'Logging',
        'G' => 'Gracefully finishing',
        'I' => 'Idle cleanup',
    ];

    private const IDLE = '_';
    private const OPEN = '.';

    /**
     * @param ?string            $version   the number, or the server string when ServerTokens hides it
     * @param ?string            $openssl   the version of OpenSSL that mod_ssl adds to the server string
     * @param ?int               $usedSlots the slots neither waiting for a connection nor open
     * @param ?int               $idleSlots the slots of the workers waiting for a connection
     * @param ?int               $openSlots the slots without a process
     * @param array<string, int> $states    label => slots, for the busy states holding at least one
     */
    private function __construct(
        public ?string $version,
        public ?string $openssl,
        public ?SupportStatus $support,
        public ?string $mpm,
        public ?int $uptime,
        public ?int $busyWorkers,
        public ?int $idleWorkers,
        public ?int $usedSlots,
        public ?int $idleSlots,
        public ?int $openSlots,
        public ?int $slots,
        public ?float $slotsPercent,
        public array $states,
        public ?int $requests,
        public ?int $bytes,
        public Rate $requestsPerSecond,
        public Rate $bytesPerSecond,
        public Rate $bytesPerRequest,
        public Rate $secondsPerRequest,
    ) {}

    /**
     * The workers at work: the used slots of the scoreboard, else what mod_status counts as busy. The two differ while
     * workers start or stop, and a page that shows the scoreboard counts on it alone.
     */
    public function busy(): ?int
    {
        return $this->usedSlots ?? $this->busyWorkers;
    }

    /**
     * The workers waiting for a connection, counted as the busy ones are.
     */
    public function idle(): ?int
    {
        return $this->slots === null ? $this->idleWorkers : $this->idleSlots;
    }

    /**
     * Whether every started worker is busy: a new request waits for one, or for Apache to start more.
     */
    public function hasNoIdleWorker(): bool
    {
        return $this->idle() === 0 && $this->busy() !== null && $this->busy() >= 1;
    }

    public static function of(ComponentSnapshot $snapshot, \DateTimeImmutable $today): self
    {
        $data = $snapshot->data('apache');
        $delta = $snapshot->delta('apache');

        $serverVersion = Values::string($data['server_version'] ?? null);
        $number = $serverVersion !== null && preg_match('~\bApache/(\d+(?:\.\d+){1,3})\b~i', $serverVersion, $matches) === 1 ? $matches[1] : null;
        $number ??= Values::string($snapshot->data('apache.software')['version'] ?? null);

        $slots = [];

        foreach (is_array($data['scoreboard'] ?? null) ? $data['scoreboard'] : [] as $state => $count) {
            $count = Values::int($count);

            if ($count !== null && $count >= 0) {
                $slots[$state] = $count;
            }
        }

        $states = [];

        foreach (self::BUSY_STATES as $state => $label) {
            if (($slots[$state] ?? 0) > 0) {
                $states[$label] = $slots[$state];
            }
        }

        $allSlots = $slots === [] ? null : Values::int(array_sum($slots));
        $idleSlots = $allSlots === null ? null : $slots[self::IDLE] ?? 0;
        $openSlots = $allSlots === null ? null : $slots[self::OPEN] ?? 0;
        $usedSlots = $allSlots === null ? null : $allSlots - $idleSlots - $openSlots;

        $accesses = Values::int($data['total_accesses'] ?? null);
        $bytes = Values::int($data['total_bytes'] ?? null);
        $duration = Ratios::average($delta, 'total_duration', 'total_accesses', Values::float($data['total_duration'] ?? null), $accesses, 's', self::SINCE_START);
        $millisecondsPerRequest = Values::float($data['duration_per_request'] ?? null);

        return new self(
            $number ?? $serverVersion,
            $serverVersion !== null && preg_match('~\bOpenSSL/(\d[\w.+-]*)~', $serverVersion, $matches) === 1 ? $matches[1] : null,
            EndOfLife::status($snapshot->data('eol.apache-http-server'), $number, $today),
            Values::string($data['server_mpm'] ?? null),
            Values::int($data['uptime'] ?? null),
            Values::int($data['workers']['busy'] ?? null),
            Values::int($data['workers']['idle'] ?? null),
            $usedSlots,
            $idleSlots,
            $openSlots,
            $allSlots,
            Values::percent($usedSlots, $allSlots),
            $states,
            $accesses,
            $bytes,
            Ratios::perSecond($delta, 'total_accesses', 'req/s', $accesses),
            Ratios::perSecond($delta, 'total_bytes', 'B/s', $bytes),
            Ratios::average($delta, 'total_bytes', 'total_accesses', $bytes, $accesses, 'B', self::SINCE_START),
            !$duration->isUnavailable() || $millisecondsPerRequest === null ? $duration : new Rate($millisecondsPerRequest / 1000, RateSource::SinceStart, 's', since: self::SINCE_START),
        );
    }
}
