<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Buffer;

use Jmonitor\JmonitorBundle\Recording\Entry;
use Psr\Clock\ClockInterface;

final class FileBuffer implements BufferInterface
{
    private const STOPPED_DRAIN = 'draining';
    private const PRESSURE_SHARE = 4;

    public function __construct(
        private readonly BufferDirectory $directory,
        private readonly int $slotSeconds,
        private readonly ClockInterface $clock,
        private readonly int $maxSlotBytes = 16_777_216,
        private readonly int $maxSlotAge = 3600,
        private readonly int $maxSlotsPerDrain = 60,
        private readonly int $graceSeconds = 1,
    ) {}

    public function append(Entry $entry): void
    {
        $line = $entry->toLine() . "\n";
        $directory = $this->directory->path();
        if ($directory === null) {
            return;
        }

        $path = $this->currentSlot($directory);

        BufferDirectory::quietly(fn() => $this->write($path, $line));
    }

    public function isUnderPressure(): ?bool
    {
        $directory = $this->directory->path();
        if ($directory === null) {
            return null;
        }

        $path = $this->currentSlot($directory);

        return BufferDirectory::quietly(static function () use ($path): int {
            clearstatcache(true, $path);

            return filesize($path) ?: 0;
        }) >= intdiv($this->maxSlotBytes, self::PRESSURE_SHARE);
    }

    /** @return ?int the size of the entries not stored yet, null when nothing can be appended */
    public function pendingBytes(): ?int
    {
        $directory = $this->directory->path();
        if ($directory === null) {
            return null;
        }

        $bytes = 0;
        foreach ($this->slotFiles($directory) as ['path' => $path]) {
            $bytes += BufferDirectory::quietly(static function () use ($path): int {
                clearstatcache(true, $path);

                return filesize($path) ?: 0;
            });
        }

        return $bytes;
    }

    /** Throws away the entries not stored yet. */
    public function discardPending(): void
    {
        $this->drain(static function (): void {}, true);
    }

    public function drain(callable $consumer, bool $includeCurrent = false): int
    {
        $directory = $this->directory->path();
        if ($directory === null) {
            return 0;
        }

        $now = $this->clock->now()->getTimestamp();
        $slots = $this->slotFiles($directory);

        $stopped = $this->stoppedDrain($directory);
        if ($stopped !== null) {
            $slots = $this->afterStoppedDrain($slots, $stopped, $now);
        }

        $files = [];
        foreach ($slots as ['start' => $start, 'path' => $path, 'taken' => $taken]) {
            if (\count($files) === $this->maxSlotsPerDrain) {
                break;
            }

            // An append that resolved its path just before the slot ended may still be writing.
            if ($taken || $start + $this->slotSeconds + $this->graceSeconds <= $now) {
                $files[] = $path;

                continue;
            }

            if ($includeCurrent) {
                $path = $this->take($directory, $start, $path);
                if ($path !== null) {
                    $files[] = $path;
                }
            }
        }

        if ($files === []) {
            return 0;
        }

        $count = 0;
        $handed = [];
        $witness = $directory . '/' . self::STOPPED_DRAIN;

        try {
            foreach ($this->batches($files, $stopped !== null && !self::stoppedOnItsFile($stopped)) as $alone => $batch) {
                $trace = ['alone' => $alone === 1, 'files' => array_map(basename(...), $batch)];
                $mark = static function (bool $reading) use ($witness, $trace): void {
                    BufferDirectory::quietly(static fn(): int|false => file_put_contents($witness, json_encode(['reading' => $reading] + $trace)));
                };

                $mark(false);
                $consumer($this->read($batch, $count, static fn() => $mark(true)), static fn() => $mark(false));

                foreach ($batch as $file) {
                    self::discard($file);
                    $handed[$file] = true;
                }
            }
        } catch (\Throwable $e) {
            foreach ($slots as ['start' => $start, 'path' => $path]) {
                if (!isset($handed[$path]) && $this->isTooOld($start, $now)) {
                    self::discard($path);
                }
            }

            throw $e;
        } finally {
            BufferDirectory::quietly(static fn(): bool => unlink($witness));
        }

        return $count;
    }

    /**
     * The files a drain was reading when PHP stopped it, on a memory or time limit or a kill: nothing ran after it,
     * so only the file it left tells.
     *
     * @return ?array{alone: bool, reading: bool, files: list<string>} null when the last drain ended
     */
    private function stoppedDrain(string $directory): ?array
    {
        $witness = $directory . '/' . self::STOPPED_DRAIN;
        $content = BufferDirectory::quietly(static fn(): string|false => is_file($witness) ? file_get_contents($witness) : false);
        if ($content === false) {
            return null;
        }

        BufferDirectory::quietly(static fn(): bool => unlink($witness));

        $data = json_decode($content, true);
        if (!\is_array($data) || !\is_bool($data['alone'] ?? null) || !\is_bool($data['reading'] ?? null) || !\is_array($data['files'] ?? null)) {
            return ['alone' => false, 'reading' => false, 'files' => []];
        }

        return ['alone' => $data['alone'], 'reading' => $data['reading'], 'files' => array_values(array_filter($data['files'], \is_string(...)))];
    }

    /**
     * Only a stop while its entries were read is blamed on a file: one that came before, or once the consumer said
     * it had read them through, has another cause, a database that does not answer for one.
     *
     * @param array{alone: bool, reading: bool, files: list<string>} $stopped
     */
    private static function stoppedOnItsFile(array $stopped): bool
    {
        return $stopped['alone'] && $stopped['reading'];
    }

    /**
     * A stopped drain is a failed one: the slots older than the maximum age go. A file that stopped a drain it was
     * alone in, while it was read, goes too, or every drain to come would stop on it.
     *
     * @param list<array{start: int, path: string, taken: bool}>     $slots
     * @param array{alone: bool, reading: bool, files: list<string>} $stopped
     *
     * @return list<array{start: int, path: string, taken: bool}>
     */
    private function afterStoppedDrain(array $slots, array $stopped, int $now): array
    {
        $fatal = self::stoppedOnItsFile($stopped) ? array_flip($stopped['files']) : [];
        $kept = [];

        foreach ($slots as $slot) {
            if (isset($fatal[basename($slot['path'])])) {
                $bytes = BufferDirectory::quietly(static fn(): int => filesize($slot['path']) ?: 0);
                self::discard($slot['path']);
                $this->directory->warn(\sprintf('JMonitor threw away %d bytes of buffered measures: PHP stopped the flush twice while it read them, the second time on that file alone. A memory or time limit of PHP too low for the traffic is the usual cause.', $bytes));

                continue;
            }

            if ($this->isTooOld($slot['start'], $now)) {
                self::discard($slot['path']);

                continue;
            }

            $kept[] = $slot;
        }

        return $kept;
    }

    /**
     * What one call of the consumer reads is bounded, whatever waits: a backlog is handed batch by batch, each one
     * discarded once its call returned. After a stopped drain that threw no file away, the first file is handed alone.
     *
     * @param non-empty-list<string> $files
     *
     * @return \Generator<int, non-empty-list<string>> the batches, under the key 1 for the file handed alone
     */
    private function batches(array $files, bool $firstAlone): \Generator
    {
        if ($firstAlone) {
            yield 1 => [array_shift($files)];
        }

        $budget = intdiv($this->maxSlotBytes, self::PRESSURE_SHARE);
        $batch = [];
        $bytes = 0;

        foreach ($files as $file) {
            $size = BufferDirectory::quietly(static function () use ($file): int {
                clearstatcache(true, $file);

                return filesize($file) ?: 0;
            });

            if ($batch !== [] && $bytes + $size > $budget) {
                yield 0 => $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $file;
            $bytes += $size;
        }

        if ($batch !== []) {
            yield 0 => $batch;
        }
    }

    private function isTooOld(int $start, int $now): bool
    {
        return $now - $start - $this->slotSeconds > $this->maxSlotAge;
    }

    private function currentSlot(string $directory): string
    {
        return sprintf('%s/%d.ndjson', $directory, intdiv($this->clock->now()->getTimestamp(), $this->slotSeconds) * $this->slotSeconds);
    }

    private static function discard(string $file): void
    {
        BufferDirectory::quietly(static fn(): bool => unlink($file) || file_put_contents($file, '') === 0);
    }

    /**
     * A drain takes a slot by renaming it: a writer that opened it before then finds, once it holds the lock,
     * that its path leads to another file, and starts over on the one replacing it.
     */
    private function write(string $path, string $line): void
    {
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            clearstatcache(true, $path);
            if (is_file($path) && (filesize($path) ?: 0) >= $this->maxSlotBytes) {
                return;
            }

            $handle = fopen($path, 'a');
            if ($handle === false) {
                $this->directory->invalidate();

                return;
            }

            try {
                if (!flock($handle, \LOCK_EX)) {
                    return;
                }

                clearstatcache(true, $path);
                $current = stat($path);
                $opened = fstat($handle);
                if ($current !== false && $opened !== false && $current['ino'] === $opened['ino']) {
                    if (($opened['mode'] & 0o077) !== 0) {
                        chmod($path, 0o600);
                    }
                    fwrite($handle, $line);

                    return;
                }
            } finally {
                flock($handle, \LOCK_UN);
                fclose($handle);
            }
        }
    }

    private function take(string $directory, int $start, string $path): ?string
    {
        $taken = sprintf('%s/%d-%s.ndjson', $directory, $start, bin2hex(random_bytes(4)));

        return BufferDirectory::quietly(static fn(): bool => rename($path, $taken)) ? $taken : null;
    }

    /**
     * @return list<array{start: int, path: string, taken: bool}> oldest first, taken slots before the one of the same start
     */
    private function slotFiles(string $directory): array
    {
        $files = [];

        foreach (new \DirectoryIterator($directory) as $item) {
            if ($item->isFile() && preg_match('/^(\d+)(-[0-9a-f]{8})?\.ndjson$/', $item->getFilename(), $matches) === 1) {
                $files[] = ['start' => (int) $matches[1], 'path' => $item->getPathname(), 'taken' => isset($matches[2])];
            }
        }

        usort($files, static fn(array $a, array $b): int => [$a['start'], $a['path']] <=> [$b['start'], $b['path']]);

        return $files;
    }

    /**
     * @param list<string>     $files
     * @param \Closure(): void $started called when the first entry is asked for
     *
     * @return \Generator<int, Entry>
     */
    private function read(array $files, int &$count, \Closure $started): \Generator
    {
        $started();

        foreach ($files as $file) {
            $handle = BufferDirectory::quietly(static fn(): mixed => fopen($file, 'r'));
            if ($handle === false) {
                continue;
            }

            try {
                flock($handle, \LOCK_SH);
                while (($line = fgets($handle)) !== false) {
                    $entry = Entry::fromLine(rtrim($line, "\r\n"));
                    if ($entry !== null) {
                        ++$count;

                        yield $entry;
                    }
                }
            } finally {
                fclose($handle);
            }
        }
    }
}
