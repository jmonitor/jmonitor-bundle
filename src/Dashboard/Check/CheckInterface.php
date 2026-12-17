<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Check;

interface CheckInterface
{
    public function id(): string;

    public function severity(): Severity;

    /** the id of the screen that details it, whose tab carries its badge */
    public function screen(): string;

    /** What it found, as one line: the count of what raised it, then what that is. */
    public function headline(int $count): string;

    /** @return list<string> raised when one of these metric types counts an entry in the period; none when its screen raises it alone */
    public function metrics(): array;
}
