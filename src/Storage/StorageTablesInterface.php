<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Storage;

/**
 * The tables the metrics are stored in, as the database sees them.
 */
interface StorageTablesInterface
{
    /** @return list<TableUsage> the tables that exist */
    public function usage(): array;

    /** Whether emptying the tables gives their room back to the disk. */
    public function freesSpace(): bool;

    /**
     * Deletes every metric and every label, and keeps the version of the schema.
     *
     * @return bool false when the metrics were deleted row by row, which gives no room back
     */
    public function clear(): bool;
}
