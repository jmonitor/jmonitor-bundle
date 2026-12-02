<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use Jmonitor\JmonitorBundle\Dashboard\Check\SlowRequestsCheck;
use PHPUnit\Framework\TestCase;

final class SlowRequestsCheckTest extends TestCase
{
    public function testTheCheckDeclaresItself(): void
    {
        $check = new SlowRequestsCheck();

        static::assertSame('requests.slow', $check->id());
        static::assertSame(Severity::Warning, $check->severity());
        static::assertSame('requests', $check->screen());
        static::assertSame('Requests', $check->screenLabel());
        static::assertSame([Metric::REQUEST_SLOW], $check->metrics());
    }
}
