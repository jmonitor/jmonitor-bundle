<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class StackGlance
{
    /**
     * @param list<CardRow> $rows   one per instance read or in error, each with the critical and warning points under its name
     * @param ?Notice       $notice shown above the rows, or in their place when there is none
     * @param ?string       $more   what was left out, as a sentence
     * @param ?string       $node   the name of the web server that answered
     * @param list<AbsentComponent> $absent the components looked for and not found
     */
    public function __construct(
        public readonly array $rows = [],
        public readonly ?Notice $notice = null,
        public readonly ?string $more = null,
        public readonly ?string $node = null,
        public readonly array $absent = [],
    ) {}
}
