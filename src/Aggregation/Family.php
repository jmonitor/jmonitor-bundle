<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Aggregation;

enum Family: string
{
    case Request = 'request';
    case Query = 'query';
    case Statement = 'statement';
    case NPlusOne = 'nplus1';
    case Exception = 'exception';
    case ExceptionWhere = 'exception_where';
    case User = 'user';
    case Http = 'http';
    case Cache = 'cache';
    case Command = 'command';
    case Message = 'message';
    case Task = 'task';

    public function isOpen(): bool
    {
        return match ($this) {
            self::Request, self::Statement, self::Exception, self::ExceptionWhere, self::Cache, self::Command, self::Message, self::Task => false,
            self::Query, self::NPlusOne, self::User, self::Http => true,
        };
    }

    public function cap(): int
    {
        return match ($this) {
            self::Request => 300,
            self::Query, self::User => 200,
            self::NPlusOne, self::ExceptionWhere, self::Command, self::Message, self::Task => 100,
            self::Exception, self::Http => 50,
            self::Cache => 20,
            self::Statement => 1,
        };
    }

    public function weightMetric(): string
    {
        return match ($this) {
            self::Request => Metric::REQUEST_DURATION,
            self::Query => Metric::QUERY_DURATION,
            self::Statement => Metric::STATEMENT_PREFIX . 'select',
            self::NPlusOne => Metric::NPLUS1_DURATION,
            self::Exception => Metric::EXCEPTION_COUNT,
            self::ExceptionWhere => Metric::EXCEPTION_WHERE_COUNT,
            self::User => Metric::USER_DURATION,
            self::Http => Metric::HTTP_DURATION,
            self::Cache => Metric::CACHE_HIT,
            self::Command => Metric::COMMAND_DURATION,
            self::Message => Metric::MESSAGE_DURATION,
            self::Task => Metric::TASK_DURATION,
        };
    }

    /**
     * @param array<string, array{int, float, float}> $counters count, sum and max of each metric type of a key
     */
    public function weight(array $counters): float
    {
        if ($this === self::User) {
            return ($counters[Metric::USER_DURATION][0] ?? 0)
                + 10 * (($counters[Metric::USER_SLOW][0] ?? 0) + ($counters[Metric::USER_ERROR][0] ?? 0));
        }

        if ($this === self::Cache) {
            return ($counters[Metric::CACHE_HIT][0] ?? 0) + ($counters[Metric::CACHE_MISS][0] ?? 0)
                + ($counters[Metric::CACHE_WRITE][0] ?? 0) + ($counters[Metric::CACHE_DELETE][0] ?? 0);
        }

        if ($this === self::Message) {
            return ($counters[Metric::MESSAGE_DURATION][0] ?? 0) + ($counters[Metric::MESSAGE_SENT][0] ?? 0);
        }

        $measure = $counters[$this->weightMetric()] ?? null;
        if ($measure === null) {
            return 0.0;
        }

        return $this->isOpen() ? $measure[1] : (float) $measure[0];
    }

    public static function ofMetric(string $metricType): ?self
    {
        return self::tryFrom(strstr($metricType, '.', true) ?: $metricType);
    }
}
