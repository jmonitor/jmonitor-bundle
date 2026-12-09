<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Collector;

class PackagistAdvisories
{
    private const URL = 'https://packagist.org/api/security-advisories/';

    public function __construct(
        private readonly int $timeout = 5,
    ) {}

    /**
     * Every advisory published for the packages, whatever the version it affects.
     *
     * @param list<string> $packages
     *
     * @return array<mixed> the advisories of each package, by its name
     *
     * @throws MissingPrerequisiteException allow_url_fopen is off
     * @throws \RuntimeException            no answer, or one that is not the list of the advisories
     */
    public function of(array $packages): array
    {
        if (!filter_var(ini_get('allow_url_fopen'), \FILTER_VALIDATE_BOOL)) {
            throw new MissingPrerequisiteException(sprintf('PHP cannot read %s: allow_url_fopen is off.', self::URL));
        }

        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'timeout' => $this->timeout,
            'header' => "User-Agent: jmonitor-bundle\r\nContent-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
            'content' => http_build_query(['packages' => $packages]),
        ]]);

        error_clear_last();
        $content = @file_get_contents(self::URL, false, $context);

        if ($content === false) {
            throw new \RuntimeException(sprintf('Failed to fetch "%s": %s', self::URL, error_get_last()['message'] ?? 'unknown error'));
        }

        $response = json_decode($content, true);

        if (!is_array($response) || !is_array($response['advisories'] ?? null)) {
            throw new \RuntimeException(sprintf('No advisories in the response of "%s".', self::URL));
        }

        return $response['advisories'];
    }
}
