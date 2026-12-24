<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Buffer;

use Jmonitor\JmonitorBundle\Recording\Entry;

interface BufferInterface
{
    public function append(Entry $entry): void;

    /**
     * The consumer is called once per batch of entries, several times when much waits. What a call returned from is
     * not handed again, even when a later call throws. It may call its second argument once it has read the entries
     * through: what stops it after that is not blamed on them.
     *
     * @param callable(iterable<Entry>, callable(): void): void $consumer
     * @param bool $includeCurrent also drain the slot still being written
     *
     * @return int number of entries handed to the consumer
     */
    public function drain(callable $consumer, bool $includeCurrent = false): int;

    /**
     * Whether the slot being written is filling up fast enough that recorders should shed detail.
     *
     * @return bool|null null when nothing can be appended
     */
    public function isUnderPressure(): ?bool;
}
