<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Check;

use Jmonitor\JmonitorBundle\Stack\Component;

final readonly class Finding
{
    public string $headline;

    /**
     * @param string  $id          "php.opcache_memory", the name to ignore it by
     * @param string  $sentence    short, with the value
     * @param string  $explanation why it matters and what to do
     * @param ?int    $age         in seconds, when the value judged is outdated
     * @param ?string $headline    the sentence without its cause; the sentence itself when not given
     * @param ?string $cause       the technical reason of a failure
     */
    public function __construct(
        public string $id,
        public Component $component,
        public ?string $instance,
        public Severity $severity,
        public string $sentence,
        public string $explanation,
        public ?int $age = null,
        ?string $headline = null,
        public ?string $cause = null,
    ) {
        $this->headline = $headline ?? $sentence;
    }

    /**
     * A finding whose sentence is its headline followed by its cause.
     */
    public static function failure(string $id, Component $component, ?string $instance, Severity $severity, string $headline, string $cause, string $explanation, ?int $age = null): self
    {
        return new self($id, $component, $instance, $severity, $headline . ': ' . $cause, $explanation, $age, $headline, $cause);
    }
}
