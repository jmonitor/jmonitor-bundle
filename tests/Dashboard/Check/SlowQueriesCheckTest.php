<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowQueriesCheck;
use PHPUnit\Framework\TestCase;

final class SlowQueriesCheckTest extends TestCase
{
    public function testTheCheckDeclaresItself(): void
    {
        $check = new SlowQueriesCheck();

        static::assertSame('queries.slow', $check->id());
        static::assertSame(Severity::Warning, $check->severity());
        static::assertSame('queries', $check->screen());
        static::assertSame('Queries', $check->screenLabel());
        static::assertSame([Metric::QUERY_SLOW], $check->metrics());
    }
}
