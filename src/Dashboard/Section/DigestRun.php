<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Section;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;

/** A message, a command or a task, as a row of the digest of its screen. */
final class DigestRun
{
    /**
     * @param float     $avg  in ms, meaningless without a run
     * @param list<Tag> $tags
     */
    public function __construct(
        public readonly string $key,
        public readonly Cell $name,
        public readonly int $runs,
        public readonly float $avg,
        public readonly array $tags,
        public readonly int $failed,
        public readonly int $retried = 0,
    ) {}

    public function row(bool $other = false): Row
    {
        return new Row($this->key, [
            'name' => $this->name,
            'runs' => new Cell(Format::number($this->runs), $this->runs === 0 ? 'zero' : null),
            'avg' => $this->runs === 0 ? new Cell('—', 'zero') : new Cell(Format::duration($this->avg)),
            'problems' => Cell::tags($this->tags),
        ], muted: $other);
    }

    /**
     * @param list<self> $runs
     * @param string     $sort runs, avg or problems
     *
     * @return list<self> in the order of the sort, the most runs first on a tie
     */
    public static function sorted(array $runs, string $sort, bool $descending): array
    {
        $sign = $descending ? -1 : 1;

        usort($runs, static fn(self $a, self $b): int => $sign * match ($sort) {
            'avg' => ($a->runs === 0 ? -1.0 : $a->avg) <=> ($b->runs === 0 ? -1.0 : $b->avg),
            'problems' => [$a->failed, $a->retried] <=> [$b->failed, $b->retried],
            default => $a->runs <=> $b->runs,
        } ?: $b->runs <=> $a->runs ?: strcmp($a->name->text, $b->name->text) ?: strcmp($a->key, $b->key));

        return $runs;
    }
}
