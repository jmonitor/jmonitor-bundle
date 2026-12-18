<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Log;

final class Secrets
{
    public const UNREADABLE = 'The reason cannot be shown.';

    private const MAX_LENGTH = 8000;

    /** Names that only ever hold a secret, whatever comes before them: "client_secret", "apiKey". */
    private const NAMES = '(?<![a-z0-9_])[a-z0-9_]*(?:password|passwd|secret|(?:api|access|secret|private|account)[_-]?key|(?:access|api|auth|bearer|refresh|session)[_-]?token)|(?<![a-z0-9])pwd';

    /** Names that also are ordinary words, read as a secret only where a parameter or a quoted key stands. */
    private const PARAMETERS = '(?<![a-z0-9])(?:pass|auth|token|key)';

    private const QUOTED = '\'(?:[^\'\\\\]|\\\\.|\'\')*(?:\'|\z)|"(?:[^"\\\\]|\\\\.|"")*(?:"|\z)';

    private const RULES = [
        '~(' . self::NAMES . '|' . self::PARAMETERS . ')=(?!>)(?:' . self::QUOTED . '|[^&;"\'\s]*)~isu' => '$1=…',
        '~((["\'])(?:' . self::NAMES . '|' . self::PARAMETERS . ')\2\s*(?:=>|:)\s*)(?:' . self::QUOTED . '|[^\s,;)\]}]+)~isu' => '$1…',
        '~(' . self::NAMES . ')(\]?\s*=>\s*|:\s*)(?!(?:YES|NO)\b)(?:' . self::QUOTED . '|[^\s,;)\]}"\'…]+)~isu' => '$1$2…',
        '~(["\'])((?:[a-z][a-z0-9+.-]*:)?//)[^"\']*@~iu' => '$1$2',
        '~((?:[a-z][a-z0-9+.-]*:|(?<![\w+.:/-]))//)\S*@~iu' => '$1',
        '~([a-z][a-z0-9+.-]*://)[^\s/?#@:\[]*:(?!\d+(?:[\s/?#,;)\]]|[:.](?:\s|\z)|\z))[^\s@]*(?:[ \t]+[^\s@]*){1,3}@~iu' => '$1',
        '~Invalid option\(s\) ".*?" passed to~su' => 'Invalid option(s) passed to',
        '~Unknown option found( in DSN)?: \[.*?\]\.(?=\s+Allowed options are \[|\z)~su' => 'Unknown option found$1.',
    ];

    /** The end of a text that was cut, where an address may have lost the "@" that tells its credentials. */
    private const CUT_ADDRESS = '~([a-z][a-z0-9+.-]*://)[^\s/@:]*:[^\s@]*\z~iu';

    /**
     * Drops the credentials of an address, the value of a password or key parameter and the option names a transport copies.
     */
    public static function redact(string $text): string
    {
        $text = mb_scrub($text);
        $rules = self::RULES;

        if (mb_strlen($text) > self::MAX_LENGTH) {
            $text = mb_substr($text, 0, self::MAX_LENGTH);
            $rules[self::CUT_ADDRESS] = '$1…';
        }

        return preg_replace(array_keys($rules), array_values($rules), $text) ?? self::UNREADABLE;
    }
}
