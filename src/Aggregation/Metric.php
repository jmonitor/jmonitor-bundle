<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Aggregation;

final class Metric
{
    public const REQUEST_DURATION = 'request.duration';
    public const REQUEST_MEMORY = 'request.memory';
    public const REQUEST_SLOW = 'request.slow';
    public const REQUEST_STATUS_PREFIX = 'request.status.';
    public const REQUEST_DURATION_LE_PREFIX = 'request.duration_le.';
    public const REQUEST_SQL_TIME = 'request.sql_time';
    public const REQUEST_SQL_COUNT = 'request.sql_count';
    public const REQUEST_HTTP_TIME = 'request.http_time';
    public const QUERY_DURATION = 'query.duration';
    public const QUERY_SLOW = 'query.slow';
    public const STATEMENT_PREFIX = 'statement.';
    public const NPLUS1_CALLS = 'nplus1.calls';
    public const NPLUS1_DURATION = 'nplus1.duration';
    public const EXCEPTION_COUNT = 'exception.count';
    public const EXCEPTION_WHERE_COUNT = 'exception_where.count';
    public const USER_DURATION = 'user.duration';
    public const USER_SLOW = 'user.slow';
    public const USER_ERROR = 'user.error';
    public const HTTP_DURATION = 'http.duration';
    public const HTTP_STATUS_PREFIX = 'http.status.';
    public const HTTP_FAILED = 'http.failed';
    public const CACHE_HIT = 'cache.hit';
    public const CACHE_MISS = 'cache.miss';
    public const CACHE_WRITE = 'cache.write';
    public const CACHE_DELETE = 'cache.delete';
    public const COMMAND_DURATION = 'command.duration';
    public const COMMAND_FAILED = 'command.failed';
    public const COMMAND_MEMORY = 'command.memory';
    public const COMMAND_LAST_RUN = 'command.last_run';
    public const COMMAND_SQL_TIME = 'command.sql_time';
    public const COMMAND_SQL_COUNT = 'command.sql_count';
    public const COMMAND_HTTP_TIME = 'command.http_time';
    public const MESSAGE_DURATION = 'message.duration';
    public const MESSAGE_DURATION_LE_PREFIX = 'message.duration_le.';
    public const MESSAGE_FAILED = 'message.failed';
    public const MESSAGE_RETRIED = 'message.retried';
    public const MESSAGE_MEMORY = 'message.memory';
    public const MESSAGE_LAST_RUN = 'message.last_run';
    public const MESSAGE_SENT = 'message.sent';
    public const MESSAGE_SQL_TIME = 'message.sql_time';
    public const MESSAGE_SQL_COUNT = 'message.sql_count';
    public const MESSAGE_HTTP_TIME = 'message.http_time';
    public const TASK_DURATION = 'task.duration';
    public const TASK_FAILED = 'task.failed';
    public const TASK_LAST_RUN = 'task.last_run';
    public const SYSTEM_CPU = 'system.cpu';
    public const SYSTEM_MEMORY = 'system.memory';
    public const SYSTEM_DISK = 'system.disk';

    /** @var list<int> */
    public const DURATION_BOUNDS_MS = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000];
    public const DURATION_OVERFLOW = 'inf';

    public static function durationBound(float $durationMs): string
    {
        foreach (self::DURATION_BOUNDS_MS as $bound) {
            if ($durationMs <= $bound) {
                return (string) $bound;
            }
        }

        return self::DURATION_OVERFLOW;
    }
}
