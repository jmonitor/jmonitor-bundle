<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * What a key did over a period: a bar on each bucket that holds a value, as high as that value against the highest of the row.
 */
final class Pulse
{
    public const WIDTH = 600;
    public const HEIGHT = 26;
    public const TOP = 19;
    public const FLAG = 3;
    public const FLOORS = ['plain' => 3, 'warn' => 10, 'bad' => self::TOP];
    private const BAR_SHARE = 0.8;

    /**
     * @param list<int|float>          $values what each bucket holds, the oldest first, 0 without an entry
     * @param array<int, 'warn'|'bad'> $tones  rank of the bucket => how bad what happened in it is
     * @param array<int, string>       $texts  rank of the bucket => what it holds, read on hover
     * @param string                   $spoken what it draws, read aloud
     */
    public function __construct(
        public readonly array $values,
        public readonly array $tones,
        public readonly array $texts,
        public readonly string $spoken,
    ) {}

    /** @return list<array{x: float, y: float, width: float, height: float, tone: 'warn'|'bad'|null, text: string}> a bar never lower than what its tone asks for */
    public function bars(): array
    {
        $slot = self::WIDTH / max(1, \count($this->values));
        $width = round($slot * self::BAR_SHARE, 2);
        $highest = max([0, ...$this->values]);
        $bars = [];

        foreach ($this->values as $rank => $value) {
            $tone = $this->tones[$rank] ?? null;

            if ($value <= 0 && $tone === null) {
                continue;
            }

            $height = (float) max(self::FLOORS[$tone ?? 'plain'], $highest > 0 ? round($value / $highest * self::TOP) : 0);
            $bars[] = [
                'x' => round($rank * $slot + ($slot - $width) / 2, 2),
                'y' => self::HEIGHT - 1 - $height,
                'width' => $width,
                'height' => $height,
                'tone' => $tone,
                'text' => $this->texts[$rank] ?? '',
            ];
        }

        return $bars;
    }
}
