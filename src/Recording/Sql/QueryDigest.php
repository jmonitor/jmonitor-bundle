<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Recording\Sql;

use Jmonitor\JmonitorBundle\Recording\Entry;

final class QueryDigest
{
    /**
     * @param list<Entry>                                       $children
     * @param array<'select'|'insert'|'update'|'delete', int> $statements the executions of the queries of the children, by statement, without those of another statement or left unread
     */
    public function __construct(
        public readonly array $children,
        public readonly array $statements = [],
    ) {}
}
