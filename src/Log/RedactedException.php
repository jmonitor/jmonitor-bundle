<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Log;

/**
 * Stands in the logs for an exception whose message, or the one of a cause, carries a secret.
 */
final class RedactedException extends \RuntimeException
{
    private function __construct(\Throwable $e, ?\Throwable $previous)
    {
        parent::__construct(sprintf('%s: %s', get_debug_type($e), Secrets::redact($e->getMessage())), 0, $previous);

        $this->code = $e->getCode();
        $this->file = $e->getFile();
        $this->line = $e->getLine();

        (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($this, array_map(
            static fn(array $frame): array => array_diff_key($frame, ['args' => true, 'object' => true]),
            $e->getTrace(),
        ));
    }

    /**
     * The exception itself when neither its message nor the one of a cause carries a secret.
     */
    public static function of(\Throwable $e): \Throwable
    {
        $previous = $e->getPrevious();
        $redacted = $previous === null ? null : self::of($previous);

        if ($redacted === $previous && Secrets::redact($e->getMessage()) === $e->getMessage()) {
            return $e;
        }

        return new self($e, $redacted);
    }
}
