<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Symfony\Component\HttpFoundation\Request;

/**
 * The tabs a browser pinned, which its cookie lists by their ids, separated by dots.
 */
final class Pins
{
    public const COOKIE = 'jmonitor_tabs';

    /** @return list<string> */
    public static function of(Request $request): array
    {
        $value = $request->cookies->all()[self::COOKIE] ?? null;

        if (!\is_string($value)) {
            return [];
        }

        return array_values(array_unique(preg_grep('/\A[a-z][a-z-]*\z/', explode('.', $value)) ?: []));
    }
}
