<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Dashboard\Check;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Dashboard\Check\FailedMessagesCheck;
use Jmonitor\JmonitorBundle\Dashboard\Check\KeyedCheckInterface;
use Jmonitor\JmonitorBundle\Dashboard\Check\Severity;
use PHPUnit\Framework\TestCase;

final class FailedMessagesCheckTest extends TestCase
{
    public function testTheCheckDeclaresItself(): void
    {
        $check = new FailedMessagesCheck();

        static::assertSame('messages.failed', $check->id());
        static::assertSame(Severity::Critical, $check->severity());
        static::assertSame('background', $check->screen());
        static::assertSame('Background', $check->screenLabel());
        static::assertSame([Metric::MESSAGE_FAILED], $check->metrics());
        static::assertNotInstanceOf(KeyedCheckInterface::class, $check);
    }
}
