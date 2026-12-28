<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

use Jmonitor\JmonitorBundle\Aggregation\TaskKey;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Recording\Entry;

final class Cell
{
    public const SPLIT_WIDTH = 96;
    private const PARTS = ['php' => 'PHP', 'sql' => 'SQL', 'http' => 'HTTP out'];
    private const SPLIT_GAP = 2;
    private const SPLIT_MIN_PART = 1.0;
    private const TINTS = 8;

    /**
     * @param 'warn'|'bad'|'zero'|null                         $tone
     * @param 'text'|'code'|'route'|'sql'|'bar'|'split'|'tags'|'user'|'when'|'track'|'pulse' $kind
     * @param array<string, string>                            $data  for a code, `detail` is a line under it and `note` a word after it
     * @param array<string, float>                             $parts the parts of a split: the time of each in ms, or the count of each status
     * @param list<Tag>                                        $tags
     */
    public function __construct(
        public readonly string $text,
        public readonly ?string $tone = null,
        public readonly string $kind = 'text',
        public readonly array $data = [],
        public readonly array $parts = [],
        public readonly array $tags = [],
        public readonly ?Track $track = null,
        public readonly ?Pulse $pulse = null,
    ) {}

    /**
     * @param bool    $titled     whether the name is repeated as its title, for a column that cuts it
     * @param ?string $definition what the name means, read on hover in place of the repeated name
     */
    public static function route(string $methodAndName, bool $titled = false, ?string $definition = null): self
    {
        [$method, $name] = array_pad(explode(' ', $methodAndName, 2), 2, '');
        $title = $definition ?? ($titled ? $name : null);

        return new self($name, kind: 'route', data: ['method' => $method] + ($title === null ? [] : ['title' => $title]));
    }

    public static function entryPoint(string $unitType, string $unitKey): self
    {
        return match ($unitType) {
            Entry::TYPE_REQUEST => self::route($unitKey),
            Entry::TYPE_COMMAND => new self($unitKey, kind: 'route', data: ['method' => 'CLI']),
            Entry::TYPE_MESSAGE => new self($unitKey, kind: 'route', data: ['method' => 'MSG']),
            Entry::TYPE_TASK => new self(TaskKey::parse($unitKey)->label ?? $unitKey, kind: 'route', data: ['method' => 'TASK']),
            default => new self($unitKey, kind: 'route', data: ['method' => '']),
        };
    }

    /**
     * @param float             $share of the largest value shown, from 0 to 1
     * @param 'warn'|'bad'|null $tone  of its text, its bar keeping its colour
     * @param ?string           $title the word of its tone
     */
    public static function bar(string $text, float $share, ?string $tone = null, ?string $title = null): self
    {
        $share = is_finite($share) ? max(0.0, min(1.0, $share)) : 0.0;

        return new self($text, $tone, 'bar', ['share' => (string) (int) round($share * 100)] + ($title === null ? [] : ['title' => $title]));
    }

    /**
     * @param array{php: float, sql: float, http: float} $parts in ms
     */
    public static function split(array $parts, string $text): self
    {
        $kept = [];

        foreach (array_keys(self::PARTS) as $part) {
            $value = (float) $parts[$part];
            $kept[$part] = is_finite($value) && $value > 0 ? $value : 0.0;
        }

        $spoken = implode(', ', array_map(static fn(string $part, string $name): string => $name . ' ' . ($kept[$part] > 0 ? Format::duration($kept[$part]) : '0 ms'), array_keys(self::PARTS), self::PARTS));

        return new self($text, kind: 'split', data: ['spoken' => $spoken], parts: $kept);
    }

    /**
     * The responses of a route split by the family of their status, counted on hover.
     *
     * @param array<string, int> $counts family => responses, in the order they are drawn
     */
    public static function statuses(array $counts): self
    {
        $spoken = implode(', ', array_map(static fn(string $family, int $count): string => $family . ' ' . Format::number(max(0, $count)), array_keys($counts), $counts));

        return new self('', kind: 'split', data: ['spoken' => $spoken, 'title' => $spoken], parts: array_map(static fn(int $count): float => (float) max(0, $count), $counts));
    }

    /**
     * The split of an average run between PHP, SQL and outgoing HTTP, PHP being what SQL and HTTP leave; its text names the larger of SQL and HTTP.
     *
     * @param float $average in ms
     * @param float $sql     the SQL time of an average run, in ms
     * @param float $http    the outgoing HTTP time of an average run, in ms
     */
    public static function averageSplit(float $average, float $sql, float $http): self
    {
        $text = match (true) {
            $sql > 0 && $sql >= $http => 'SQL ' . Format::duration($sql),
            $http > 0 => 'HTTP ' . Format::duration($http),
            default => '',
        };

        return self::split(['php' => $average - $sql - $http, 'sql' => $sql, 'http' => $http], $text);
    }

    /**
     * A signed-in user after its avatar: its initial on one of the tints, chosen by its name; an email address also
     * carries the hash Gravatar knows it by.
     */
    public static function user(string $identifier): self
    {
        $name = trim($identifier);
        $data = ['initial' => mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8'), 'tint' => (string) (abs(crc32($name)) % self::TINTS)];
        $email = strtolower($name);

        if (filter_var($email, \FILTER_VALIDATE_EMAIL) !== false) {
            $data['gravatar'] = hash('sha256', $email);
        }

        return new self($identifier, kind: 'user', data: $data);
    }

    /** How long until an instant, whose time the browser writes before it, in its own time zone. */
    public static function when(int $timestamp, int $now): self
    {
        return new self(Format::in($timestamp, $now), kind: 'when', data: ['at' => (string) $timestamp]);
    }

    /**
     * How long ago a run was due, in place of the next one, read on hover.
     *
     * @param 'warn'|'bad' $tone
     */
    public static function late(int $due, int $now, ?int $next, string $tone): self
    {
        $tag = new Tag(Format::late($due, $now), $tone, hint: $next === null ? null : 'Next one due ' . Format::in($next, $now));

        return new self($tag->text, kind: 'when', data: ['at' => (string) $due], tags: [$tag]);
    }

    public static function track(Track $track): self
    {
        return new self($track->spoken, kind: 'track', track: $track);
    }

    public static function pulse(Pulse $pulse): self
    {
        return new self($pulse->spoken, kind: 'pulse', pulse: $pulse);
    }

    /** A name in code over a line that says more about it, such as when a task runs. */
    public static function named(string $name, ?string $detail): self
    {
        return new self($name, kind: 'code', data: $detail === null ? [] : ['detail' => $detail]);
    }

    /** @param list<Tag> $tags */
    public static function tags(array $tags): self
    {
        return new self('', kind: 'tags', tags: $tags);
    }

    /**
     * @return list<array{part: string, x: float, width: float}> the parts drawn on a split, filling a box SPLIT_WIDTH wide; the largest gives up what the others need to stay visible
     */
    public function segments(): array
    {
        $drawn = array_filter($this->parts, static fn(float $value): bool => $value > 0);
        $total = array_sum($drawn);

        if ($total <= 0) {
            return [];
        }

        $room = self::SPLIT_WIDTH - self::SPLIT_GAP * (\count($drawn) - 1);
        $widths = array_map(static fn(float $value): float => max(self::SPLIT_MIN_PART, round($room * $value / $total, 2)), $drawn);
        $largest = array_keys($drawn, max($drawn), true)[0];
        $widths[$largest] = round($room - array_sum($widths) + $widths[$largest], 2);
        $segments = [];
        $x = 0.0;

        foreach ($widths as $part => $width) {
            $segments[] = ['part' => $part, 'x' => round($x, 2), 'width' => $width];
            $x += $width + self::SPLIT_GAP;
        }

        return $segments;
    }
}
