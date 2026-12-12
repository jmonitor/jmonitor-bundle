<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class StackGlance
{
    private const RANKS = ['ok' => 0, 'unknown' => 1, 'warn' => 2, 'bad' => 3];

    /**
     * @param ?ServerCard           $server  null when the server is not read
     * @param list<ComponentPill>   $pills   one per other component read or in error
     * @param ?Notice               $notice  shown above the pills, or in their place when there is none
     * @param ?string               $more    what was left out, as a sentence
     * @param ?string               $node    the name of the web server that answered
     * @param list<AbsentComponent> $absent  the components looked for and not found
     * @param bool                  $reading a value is awaited: the page asks for its rest
     * @param ?string               $read    when its pills were last read, such as "read just now"
     * @param list<Alert>           $alerts  its critical and warning checks, one per check of a component
     */
    public function __construct(
        public readonly ?ServerCard $server = null,
        public readonly array $pills = [],
        public readonly ?Notice $notice = null,
        public readonly ?string $more = null,
        public readonly ?string $node = null,
        public readonly array $absent = [],
        public readonly bool $reading = false,
        public readonly ?string $read = null,
        public readonly array $alerts = [],
    ) {}

    public function withServer(ServerCard $server): self
    {
        return new self($server, $this->pills, $this->notice, $this->more, $this->node, $this->absent, $this->reading, $this->read, $this->alerts);
    }

    /** @return 'ok'|'warn'|'bad'|'unknown' the worst tone of its pills */
    public function tone(): string
    {
        $worst = 'ok';

        foreach ($this->pills as $pill) {
            if (self::RANKS[$pill->tone] > self::RANKS[$worst]) {
                $worst = $pill->tone;
            }
        }

        return $worst;
    }
}
