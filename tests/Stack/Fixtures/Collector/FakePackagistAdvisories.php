<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector;

use Jmonitor\JmonitorBundle\Stack\Collector\PackagistAdvisories;

/**
 * Answers with the same advisories whatever the packages, or fails like a closed port when there is none.
 */
final class FakePackagistAdvisories extends PackagistAdvisories
{
    /** @var list<list<string>> */
    public array $calls = [];

    /**
     * @param ?array<mixed> $advisories
     */
    public function __construct(
        private readonly ?array $advisories = null,
    ) {}

    public function of(array $packages): array
    {
        $this->calls[] = $packages;

        return $this->advisories ?? throw new \RuntimeException('Failed to fetch "https://packagist.org/api/security-advisories/": Connection refused');
    }
}
