<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\HttpErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\KeyedCheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use PHPUnit\Framework\TestCase;

final class HttpErrorsCheckTest extends TestCase
{
    private const CLIENT = Metric::HTTP_STATUS_PREFIX . '4xx';
    private const SERVER = Metric::HTTP_STATUS_PREFIX . '5xx';

    public function testTheCheckDeclaresItself(): void
    {
        $check = new HttpErrorsCheck();

        static::assertSame('http.errors', $check->id());
        static::assertSame(Severity::Warning, $check->severity());
        static::assertSame('cache-http', $check->screen());
        static::assertSame('Cache & HTTP', $check->screenLabel());
        static::assertSame([self::CLIENT, self::SERVER], $check->metrics());
        static::assertNotInstanceOf(KeyedCheckInterface::class, $check);
    }
}
