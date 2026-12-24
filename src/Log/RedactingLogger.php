<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Log;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Every line the bundle logs goes through it, without the passwords and the keys an exception may carry.
 *
 * A log that cannot be written is lost: the bundle logs from the requests, the commands and the messages of
 * the application, which a failing logger must not stop.
 */
final class RedactingLogger extends AbstractLogger
{
    public function __construct(private readonly ?LoggerInterface $logger) {}

    /**
     * @param string|\Stringable $message
     */
    public function log($level, $message, array $context = []): void
    {
        try {
            $this->logger?->log($level, Secrets::redact((string) $message), array_map(
                static fn(mixed $value): mixed => match (true) {
                    \is_string($value) => Secrets::redact($value),
                    $value instanceof \Throwable => RedactedException::of($value),
                    default => $value,
                },
                $context,
            ));
        } catch (\Throwable) {
        }
    }
}
