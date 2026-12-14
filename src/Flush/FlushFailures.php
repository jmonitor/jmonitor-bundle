<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Flush;

use Jmonitor\JmonitorBundle\Buffer\BufferDirectory;
use Psr\Clock\ClockInterface;

/**
 * Remembers in the buffer directory since when the flush fails, so that every process of the
 * server logs the same failure once, then once per reminder.
 */
final class FlushFailures
{
    public const REMINDER_SECONDS = 3600;

    private const MARKER = 'flush-failures';

    private bool $toldUnsaved = false;

    public function __construct(
        private readonly BufferDirectory $directory,
        private readonly ClockInterface $clock,
    ) {}

    public static function first(\Throwable $e): string
    {
        return 'JMonitor could not flush its buffer: ' . $e->getMessage();
    }

    /**
     * @return string|null the line to log, null while a failure of the same cause was logged within the reminder
     */
    public function failed(\Throwable $e): ?string
    {
        $first = self::first($e);

        try {
            $now = $this->clock->now()->getTimestamp();
            $line = BufferDirectory::quietly(fn(): string|false|null => $this->record($e, $now, $first));
        } catch (\Throwable) {
            $line = false;
        }

        if ($line !== false) {
            return $line;
        }

        if ($this->toldUnsaved) {
            return null;
        }
        $this->toldUnsaved = true;

        return $first;
    }

    /**
     * @return string|null the line to log when the flush works again, null when it had not failed
     */
    public function recovered(): ?string
    {
        try {
            $streak = BufferDirectory::quietly(fn(): ?array => $this->end());
        } catch (\Throwable) {
            return null;
        }

        if ($streak === null) {
            return null;
        }

        return sprintf(
            'JMonitor flushes its buffer again, after %s since %s.',
            $streak['count'] === 1 ? '1 failed flush' : $streak['count'] . ' failed flushes',
            self::date($streak['since']),
        );
    }

    /** @return ?int since when the flush fails, null while it works or when the buffer directory cannot tell */
    public function failingSince(): ?int
    {
        $marker = $this->marker();
        if ($marker === null) {
            return null;
        }

        $content = BufferDirectory::quietly(static function () use ($marker): string|false {
            clearstatcache(true, $marker);

            return is_file($marker) ? file_get_contents($marker) : false;
        });

        return $content === false ? null : self::decode($content)['since'] ?? null;
    }

    /**
     * @return string|false|null false when the failure could not be saved
     */
    private function record(\Throwable $e, int $now, string $first): string|false|null
    {
        $handle = $this->open();
        if (!\is_resource($handle)) {
            return $handle;
        }

        try {
            $streak = self::read($handle);
            $line = null;

            if ($streak === null) {
                $streak = ['since' => $now, 'count' => 1, 'logged' => $now, 'cause' => $e::class];
                $line = $first;
            } else {
                ++$streak['count'];
                $elapsed = $now - $streak['logged'];

                if ($streak['cause'] !== $e::class || $elapsed < 0 || $elapsed >= self::REMINDER_SECONDS) {
                    $streak['logged'] = $now;
                    $streak['cause'] = $e::class;
                    $line = sprintf(
                        'JMonitor still cannot flush its buffer, %d flushes failed since %s: %s',
                        $streak['count'],
                        self::date($streak['since']),
                        $e->getMessage(),
                    );
                }
            }

            return self::write($handle, json_encode($streak, \JSON_THROW_ON_ERROR)) ? $line : false;
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array{since: int, count: int, logged: int, cause: string}|null
     */
    private function end(): ?array
    {
        $marker = $this->marker();
        if ($marker === null) {
            return null;
        }

        clearstatcache(true, $marker);
        if ((int) filesize($marker) === 0) {
            return null;
        }

        $handle = $this->open();
        if (!\is_resource($handle)) {
            return null;
        }

        try {
            $streak = self::read($handle);

            return self::write($handle, '') ? $streak : null;
        } finally {
            flock($handle, \LOCK_UN);
            fclose($handle);
        }
    }

    private function marker(): ?string
    {
        $directory = $this->directory->path();

        return $directory === null ? null : $directory . '/' . self::MARKER;
    }

    /**
     * @return resource|false|null the marker, locked; false when it cannot be opened, null while another process holds it
     */
    private function open()
    {
        $marker = $this->marker();
        if ($marker === null) {
            return false;
        }

        $handle = fopen($marker, 'c+');
        if ($handle === false) {
            return false;
        }

        if (!flock($handle, \LOCK_EX | \LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * @param resource $handle
     *
     * @return array{since: int, count: int, logged: int, cause: string}|null
     */
    private static function read($handle): ?array
    {
        return self::decode((string) stream_get_contents($handle, null, 0));
    }

    /** @return array{since: int, count: int, logged: int, cause: string}|null */
    private static function decode(string $content): ?array
    {
        $streak = json_decode($content, true);

        if (!\is_array($streak)
            || !\is_int($streak['since'] ?? null)
            || !\is_int($streak['count'] ?? null)
            || !\is_int($streak['logged'] ?? null)
            || !\is_string($streak['cause'] ?? null)
        ) {
            return null;
        }

        return ['since' => $streak['since'], 'count' => $streak['count'], 'logged' => $streak['logged'], 'cause' => $streak['cause']];
    }

    /**
     * @param resource $handle
     */
    private static function write($handle, string $content): bool
    {
        return ftruncate($handle, 0) && rewind($handle) && fwrite($handle, $content) === \strlen($content) && fflush($handle);
    }

    private static function date(int $timestamp): string
    {
        return gmdate('Y-m-d H:i', $timestamp) . ' UTC';
    }
}
