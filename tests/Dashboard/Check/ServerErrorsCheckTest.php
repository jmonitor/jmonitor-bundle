<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\ServerErrorsCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use PHPUnit\Framework\TestCase;

final class ServerErrorsCheckTest extends TestCase
{
    private const METRIC = Metric::REQUEST_STATUS_PREFIX . '5xx';

    public function testTheCheckDeclaresItself(): void
    {
        $check = new ServerErrorsCheck();

        static::assertSame('requests.server_errors', $check->id());
        static::assertSame(Severity::Critical, $check->severity());
        static::assertSame('requests', $check->screen());
        static::assertSame('Requests', $check->screenLabel());
        static::assertSame([self::METRIC], $check->metrics());
    }
}
