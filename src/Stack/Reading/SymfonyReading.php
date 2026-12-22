<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\SupportStatus;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;

final readonly class SymfonyReading
{
    /**
     * @param list<string>           $bundles
     * @param ?bool                  $recipesUpToDate null until the recipes are read, or when their check is turned off
     * @param list<string>           $outdatedRecipes
     * @param list<PackageAdvisory>  $advisories      the most severe first
     * @param array<string, ?string> $abandoned       the abandoned packages by their name, with the package that replaces each
     * @param ?bool                  $opcacheEnabled  of the PHP that runs the application, as are the seven after it
     * @param ?int                   $opcacheMemory   in megabytes, as is the buffer of the strings
     * @param ?bool                  $preloads        whether OPcache preloads a file
     * @param ?bool                  $authoritative   whether the autoloader of Composer only knows the classes of its map
     * @param ?bool                  $singleFile      whether the container was dumped into one file
     * @param ?list<string>          $locales         the locales the application enables, none for all of them; null when it
     *                                                translates nothing
     * @param ?bool                  $deepclone       whether the deepclone extension is loaded; null when Symfony does not use it
     * @param ?int                   $builtAt         when the container was compiled
     */
    private function __construct(
        public ?string $version,
        public ?SupportStatus $support,
        public ?string $environment,
        public ?bool $debug,
        public array $bundles,
        public ?bool $recipesUpToDate,
        public array $outdatedRecipes,
        public array $advisories,
        public array $abandoned,
        public ?bool $opcacheEnabled,
        public ?int $opcacheMemory,
        public ?int $opcacheStrings,
        public ?int $opcacheFiles,
        public ?bool $opcacheValidates,
        public ?bool $preloads,
        public ?int $realpathCacheSize,
        public ?int $realpathCacheTtl,
        public ?bool $authoritative,
        public ?bool $singleFile,
        public ?array $locales,
        public ?bool $deepclone,
        public ?int $builtAt,
    ) {}

    public static function of(ComponentSnapshot $snapshot, \DateTimeImmutable $today): self
    {
        $data = $snapshot->data('symfony');
        $flex = $snapshot->has('symfony.flex') ? $snapshot->data('symfony.flex') : [];
        $packages = $snapshot->has('symfony.advisories') ? $snapshot->data('symfony.advisories') : [];
        $version = Values::string($data['version'] ?? null);
        $php = is_array($data['php'] ?? null) ? $data['php'] : [];
        $application = is_array($data['application'] ?? null) ? $data['application'] : [];
        $preload = $php['opcache.preload'] ?? null;
        $realpathCacheSize = Values::iniBytes($php['realpath_cache_size'] ?? null);

        return new self(
            $version,
            EndOfLife::status($snapshot->data('eol.symfony'), $version, $today),
            Values::string($data['env'] ?? null),
            Values::bool($data['debug'] ?? null),
            self::strings($data['bundles'] ?? null),
            Values::bool($flex['up_to_date'] ?? null),
            self::strings($flex['outdated_recipes'] ?? null),
            self::advisories($packages['advisories'] ?? null),
            self::abandoned($packages['abandoned'] ?? null),
            Values::bool($php['opcache'] ?? null),
            self::megabytes($php['opcache.memory_consumption'] ?? null),
            self::megabytes($php['opcache.interned_strings_buffer'] ?? null),
            Values::int($php['opcache.max_accelerated_files'] ?? null),
            Values::bool($php['opcache.validate_timestamps'] ?? null),
            is_string($preload) ? $preload !== '' : null,
            is_int($realpathCacheSize) ? $realpathCacheSize : null,
            Values::int($php['realpath_cache_ttl'] ?? null),
            Values::bool($application['authoritative'] ?? null),
            Values::bool($application['single_file'] ?? null),
            is_array($application['locales'] ?? null) ? self::strings($application['locales']) : null,
            Values::bool($application['deepclone'] ?? null),
            Values::int($application['built_at'] ?? null),
        );
    }

    /**
     * @return list<PackageAdvisory>
     */
    private static function advisories(mixed $values): array
    {
        $advisories = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $package = is_array($value) ? Values::string($value['package'] ?? null) : null;
            $title = is_array($value) ? Values::string($value['title'] ?? null) : null;

            if ($package === null || $title === null) {
                continue;
            }

            $advisories[] = new PackageAdvisory(
                $package,
                Values::string($value['version'] ?? null),
                Values::string($value['id'] ?? null),
                $title,
                Values::string($value['cve'] ?? null),
                Values::string($value['link'] ?? null),
                Values::string($value['severity'] ?? null),
            );
        }

        usort($advisories, static fn(PackageAdvisory $a, PackageAdvisory $b): int => [$a->rank(), $a->package, $a->cve ?? $a->id, $a->title] <=> [$b->rank(), $b->package, $b->cve ?? $b->id, $b->title]);

        return $advisories;
    }

    /**
     * @return array<string, ?string>
     */
    private static function abandoned(mixed $values): array
    {
        $abandoned = [];

        foreach (is_array($values) ? $values : [] as $package => $replacement) {
            if (is_string($package)) {
                $abandoned[$package] = Values::string($replacement);
            }
        }

        ksort($abandoned);

        return $abandoned;
    }

    /**
     * A setting OPcache counts in megabytes: as OPcache does, only its leading digits are read, "256M" being 256.
     */
    private static function megabytes(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^\s*(\d{1,9})/', $value, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }
}
