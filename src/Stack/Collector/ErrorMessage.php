<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

use Jmonitor\JmonitorBundle\Log\Secrets;

final class ErrorMessage
{
    public const MAX_LENGTH = 500;

    private const ACCOUNTS = [
        '~\buser (?:\'[^\']*\'(?:@\'[^\']*\')?|"[^"]*")~iu' => 'user …',
        '~\brole (?:\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")~iu' => 'role …',
    ];

    /**
     * The message, followed by its cause when the message does not already say it.
     */
    public static function of(\Throwable $e): string
    {
        $message = $e->getMessage();
        $cause = $e->getPrevious()?->getMessage();

        if ($cause === null || $cause === '' || str_contains($message, $cause)) {
            return $message;
        }

        return sprintf('%s (%s)', $message, $cause);
    }

    /**
     * Drops the secrets a message carries and the account or role a database server names, and cuts it to MAX_LENGTH characters.
     */
    public static function clean(string $message): string
    {
        $message = preg_replace(array_keys(self::ACCOUNTS), array_values(self::ACCOUNTS), Secrets::redact($message)) ?? Secrets::UNREADABLE;

        return mb_strlen($message) > self::MAX_LENGTH ? mb_substr($message, 0, self::MAX_LENGTH - 1) . '…' : $message;
    }
}
