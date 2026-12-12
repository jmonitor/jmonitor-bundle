<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

final class ComponentHead
{
    /**
     * @param string                      $id          "mysql.main", the component and its instance
     * @param 'ok'|'warn'|'bad'|'unknown' $verdict
     * @param list<string>                $notes       shown after the address, such as the age of an older value
     * @param bool                        $reading     it was never read yet
     * @param ?int                        $readAt      Unix timestamp of the data shown
     * @param ?string                     $address     the address of its server, when it is not its name
     * @param ?string                     $node        the name of the web server that answered
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $verdict,
        public readonly ?string $version = null,
        public readonly array $notes = [],
        public readonly bool $reading = false,
        public readonly ?int $readAt = null,
        public readonly ?string $address = null,
        public readonly ?string $node = null,
    ) {}
}
