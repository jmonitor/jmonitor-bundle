<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Log;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Every line the bundle logs goes through it, without the passwords and the keys an exception may carry.
 */
final class RedactingLogger extends AbstractLogger
{
    public function __construct(private readonly ?LoggerInterface $logger) {}

    public function log($level, $message, array $context = []): void
    {
        $this->logger?->log($level, Secrets::redact((string) $message), array_map(
            static fn(mixed $value): mixed => match (true) {
                \is_string($value) => Secrets::redact($value),
                $value instanceof \Throwable => RedactedException::of($value),
                default => $value,
            },
            $context,
        ));
    }
}
