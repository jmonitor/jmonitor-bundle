<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Log;

use Jmonitor\JmonitorBundle\Log\RedactedException;
use Jmonitor\JmonitorBundle\Log\RedactingLogger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class RedactingLoggerTest extends TestCase
{
    public function testNothingThatMonologWritesCarriesThePassword(): void
    {
        $handler = new TestHandler();
        $e = self::thrown('mysql://app:s3cret@db/x');

        (new RedactingLogger(new Logger('jmonitor', [$handler])))->error('JMonitor could not flush its buffer: ' . $e->getMessage(), ['exception' => $e, 'reason' => 'auth=s3cret']);

        [$record] = $handler->getRecords();
        $line = new LineFormatter();
        $line->includeStacktraces();
        $json = new JsonFormatter();
        $json->includeStacktraces();

        foreach ([$line->format($record), $json->format($record)] as $written) {
            self::assertStringNotContainsString('s3cret', $written);
            self::assertStringContainsString('LogicException', $written);
            self::assertStringContainsString('RuntimeException', $written);
            self::assertStringContainsString(basename(__FILE__), $written);
        }
        self::assertTrue($handler->hasErrorThatContains('JMonitor could not flush its buffer: The DSN'));
    }

    public function testTheStandInKeepsWhatHelpsToFindTheFailure(): void
    {
        $e = self::thrown('mysql://app:s3cret@db/x');
        $logged = self::logged($e);

        self::assertInstanceOf(RedactedException::class, $logged);
        self::assertSame('LogicException: The DSN "mysql://db/x" cannot be used.', $logged->getMessage());
        self::assertSame($e->getCode(), $logged->getCode());
        self::assertSame($e->getFile(), $logged->getFile());
        self::assertSame($e->getLine(), $logged->getLine());
        self::assertSame(array_column($e->getTrace(), 'function'), array_column($logged->getTrace(), 'function'));
        self::assertSame([], array_column($logged->getTrace(), 'args'));
        self::assertSame('RuntimeException: Cannot reach mysql://db/x', $logged->getPrevious()?->getMessage());
    }

    public function testASecretInACauseAloneIsDropped(): void
    {
        $logged = self::logged(new \LogicException('The flush failed.', 0, new \RuntimeException('Cannot reach mysql://app:s3cret@db/x')));

        self::assertSame('LogicException: The flush failed.', $logged->getMessage());
        self::assertSame('RuntimeException: Cannot reach mysql://db/x', $logged->getPrevious()?->getMessage());
    }

    public function testACodeThatIsNotAnIntegerIsKept(): void
    {
        $e = new class ('Cannot reach mysql://app:s3cret@db/x') extends \PDOException {
            protected $code = 'HY000';
        };

        self::assertSame('HY000', self::logged($e)->getCode());
    }

    public function testAnExceptionWithoutSecretIsLoggedItself(): void
    {
        $e = new \LogicException('The flush failed.', 0, new \RuntimeException('Connection refused'));

        self::assertSame($e, self::logged($e));
    }

    public function testTheRestOfTheContextIsLeftAlone(): void
    {
        $inner = new BufferingLogger();
        $context = ['count' => 3, 'what' => 'the value', 'missing' => null];

        (new RedactingLogger($inner))->notice('JMonitor flushes its buffer again.', $context);

        self::assertSame([['notice', 'JMonitor flushes its buffer again.', $context]], $inner->cleanLogs());
    }

    public function testALogThatCannotBeWrittenIsLost(): void
    {
        $inner = new class extends AbstractLogger {
            public int $calls = 0;

            public function log($level, $message, array $context = []): void
            {
                ++$this->calls;

                throw new \UnexpectedValueException('The stream or file "/var/log/prod.log" could not be opened in append mode.');
            }
        };

        (new RedactingLogger($inner))->error('JMonitor could not flush its buffer.', ['exception' => new \RuntimeException('Connection refused')]);

        self::assertSame(1, $inner->calls);
    }

    public function testWithoutALoggerNothingIsLogged(): void
    {
        $this->expectNotToPerformAssertions();

        (new RedactingLogger(null))->error('JMonitor could not flush its buffer.');
    }

    private static function thrown(string $dsn): \LogicException
    {
        try {
            throw new \LogicException(sprintf('The DSN "%s" cannot be used.', $dsn), 12, new \RuntimeException('Cannot reach ' . $dsn));
        } catch (\LogicException $e) {
            return $e;
        }
    }

    private static function logged(\Throwable $e): \Throwable
    {
        $inner = new BufferingLogger();
        (new RedactingLogger($inner))->error('JMonitor failed.', ['exception' => $e]);

        return $inner->cleanLogs()[0][2]['exception'];
    }
}
