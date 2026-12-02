<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpFailuresCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\KeyedCheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use PHPUnit\Framework\TestCase;

final class HttpFailuresCheckTest extends TestCase
{
    public function testTheCheckDeclaresItself(): void
    {
        $check = new HttpFailuresCheck();

        static::assertSame('http.failures', $check->id());
        static::assertSame(Severity::Critical, $check->severity());
        static::assertSame('cache-http', $check->screen());
        static::assertSame('Cache & HTTP', $check->screenLabel());
        static::assertSame([Metric::HTTP_FAILED], $check->metrics());
        static::assertNotInstanceOf(KeyedCheckInterface::class, $check);
    }
}
