<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\View;

/**
 * One part of a share bar, named and counted in its legend.
 */
final class SharePart
{
    /**
     * @param 'used'|'spare'|'free'|'php'|'sql'|'http'|'first'|'second'|'third'|'fourth' $kind used takes the tone of the bar, spare is a second share, such as what is ready and not used, free is the rest; php, sql and http are the parts of an average run; first to fourth are the kinds of a whole, by their rank
     * @param string                $value what its legend counts, as it is written
     * @param ?string               $hint  read on hover
     * @param bool                  $bare  only its value is written, at the end of the legend, such as the limit a bar ends on; its label is read aloud
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $label,
        public readonly int $count,
        public readonly string $value,
        public readonly ?string $hint = null,
        public readonly bool $bare = false,
    ) {}
}
