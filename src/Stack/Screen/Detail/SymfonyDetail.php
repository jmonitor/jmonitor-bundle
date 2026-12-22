<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailNote;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\NameList;
use Jmonitor\JmonitorBundle\Dashboard\View\Reference;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\PackageAdvisory;
use Jmonitor\JmonitorBundle\Stack\Reading\SymfonyReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;

final class SymfonyDetail implements DetailInterface
{
    private const FLEX = 'symfony.flex';
    private const ADVISORIES = 'symfony.advisories';
    private const FLEX_FAILED = 'Setting stack.symfony.flex to false hides this card.';
    private const PERFORMANCE = 'https://symfony.com/doc/current/performance.html';

    /** megabytes, as is the buffer of the strings */
    private const OPCACHE_MEMORY = 256;
    private const OPCACHE_STRINGS = 32;
    private const OPCACHE_FILES = 32_531;

    /** the sizes OPcache gives its table of scripts: the first one that holds opcache.max_accelerated_files */
    private const OPCACHE_SIZES = [223, 463, 983, 1_979, 3_907, 7_963, 16_229, 32_531, 65_407, 130_987, 262_237, 524_521, 1_048_793];

    /** past this many, the enabled locales are counted */
    private const LOCALES_NAMED = 3;

    public function __construct(
        private readonly StackChecks $checks,
    ) {}

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $symfony = SymfonyReading::of($snapshot, new \DateTimeImmutable('@' . $now));
        $application = Sections::of($snapshot, 'symfony', $now, $reading, fn(): array => $this->application($symfony, $snapshot, $findings, $now));
        $recipes = match ($snapshot->result(self::FLEX)?->state) {
            null => [],
            ResultState::Failed => [new DetailRow([new DetailCard(
                'flex',
                'Flex recipes',
                [new DetailZone([new DetailNote(self::FLEX_FAILED, $snapshot->result(self::FLEX)->error)])],
                badges: [new ValueBadge('Not checked')],
                aside: true,
            )])],
            default => Sections::of($snapshot, self::FLEX, $now, $reading, static fn(): array => self::recipes($symfony)),
        };

        $packages = $snapshot->result(self::ADVISORIES) === null ? [] : Sections::of($snapshot, self::ADVISORIES, $now, $reading, static fn(): array => self::packages($symfony));

        return [...$application, ...$recipes, ...$packages];
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<DetailRow>
     */
    private function application(SymfonyReading $symfony, ComponentSnapshot $snapshot, array $findings, int $now): array
    {
        $dates = EndOfLife::dates($snapshot->data('eol.symfony'), $symfony->version);
        $support = Sections::support($symfony->support, $dates, $now);
        $supported = Sections::supportFigures($dates, $now);
        $debug = match ($symfony->debug) {
            true => new Figure('Debug', 'On', badge: Sections::mark($findings, 'symfony.debug_in_prod') === null ? 'neutral' : 'bad'),
            false => new Figure('Debug', 'Off', badge: 'ok'),
            null => new Figure('Debug'),
        };
        $built = $symfony->builtAt;

        return [
            new DetailRow([
                new DetailCard(
                    DetailCard::VERSION,
                    'Version',
                    [new DetailZone([new BigValue('Version', Sections::value($symfony->version)), ...($supported === [] ? [] : [new FigureList($supported)])])],
                    badges: $support === null ? [] : [new ValueBadge($support->text, $support->tone)],
                ),
                new DetailCard('environment', 'Environment', [new DetailZone([new BigValue('Environment', Sections::value($symfony->environment)), new FigureList([$debug])])]),
                new DetailCard('deploy', 'Last deploy', [new DetailZone([
                    new BigValue('Last deploy', $built === null ? Sections::MISSING : Sections::unbroken(Format::ago($built, $now))),
                    ...($built === null ? [] : [new FigureList([new Figure('Container built', Sections::unbroken(gmdate(gmdate('Y', $built) === gmdate('Y', $now) ? 'j M, H:i' : 'j M Y, H:i', $built) . ' UTC'))])]),
                ])]),
            ]),
            new DetailRow([$this->recommendations($symfony)]),
            new DetailRow([new DetailCard('bundles', 'Bundles', [new DetailZone([new NameList($symfony->bundles, inline: true)])], badges: [new ValueBadge((string) count($symfony->bundles))])]),
        ];
    }

    /**
     * What the performance page of Symfony recommends, each beside what the application has: in green when it follows
     * the recommendation, in orange when it does not, the same in every environment.
     */
    private function recommendations(SymfonyReading $symfony): DetailCard
    {
        $megabytes = static fn(int $megabytes): string => Figures::bytes($megabytes * 1024 * 1024);
        $locales = $symfony->locales ?? [];
        $files = $symfony->opcacheFiles === null ? null : self::scripts($symfony->opcacheFiles);
        $application = array_values(array_filter([
            self::followed('OPcache', $symfony->opcacheEnabled, 'Enabled', 'Disabled'),
            $symfony->deepclone === null ? null : self::followed('deepclone extension', $symfony->deepclone, 'Installed', 'Polyfill', 'pie install symfony/deepclone'),
            self::followed('Composer autoloader', $symfony->authoritative, 'Authoritative', 'Not authoritative', 'composer dump-autoload --no-dev --classmap-authoritative'),
            self::followed('Service container', $symfony->singleFile, 'Single file', 'Many files', '.container.dumper.inline_factories: true'),
            $symfony->locales === null ? null : new Figure(
                'Enabled locales',
                match (true) {
                    $locales === [] => 'All',
                    count($locales) > self::LOCALES_NAMED => count($locales) . ' locales',
                    default => implode(', ', $locales),
                },
                $locales === [] ? 'framework.enabled_locales' : implode(', ', $locales),
                badge: $locales === [] ? 'warn' : 'ok',
                recommended: 'Restricted',
            ),
        ]));
        $ini = [
            self::least('opcache.memory_consumption', $symfony->opcacheMemory, self::OPCACHE_MEMORY, $megabytes),
            self::least('opcache.interned_strings_buffer', $symfony->opcacheStrings, self::OPCACHE_STRINGS, $megabytes),
            self::least(
                'opcache.max_accelerated_files',
                $files,
                self::OPCACHE_FILES,
                Figures::count(...),
                hint: $files === null || $files === $symfony->opcacheFiles ? null : sprintf('set to %s, which OPcache rounds up to %s', Figures::count($symfony->opcacheFiles ?? 0), Figures::count($files)),
            ),
            self::followed('opcache.validate_timestamps', $symfony->opcacheValidates === null ? null : !$symfony->opcacheValidates, 'Off', 'On', setting: true),
            self::followed('opcache.preload', $symfony->preloads, 'Set', 'Not set', 'config/preload.php', true),
            self::least(
                'realpath_cache_size',
                $symfony->realpathCacheSize,
                StackChecks::REALPATH_CACHE_SIZE,
                Figures::bytes(...),
                Figures::bytes(4096 * 1024),
                $this->checks->judges('php.realpath_cache_size'),
            ),
            self::least(
                'realpath_cache_ttl',
                $symfony->realpathCacheTtl,
                StackChecks::REALPATH_CACHE_TTL,
                static fn(int $seconds): string => Sections::unbroken($seconds . ' s'),
                judged: $this->checks->judges('php.realpath_cache_ttl'),
            ),
        ];
        $review = count(array_filter([...$application, ...$ini], static fn(Figure $figure): bool => $figure->badge === 'warn'));

        return new DetailCard(
            'recommendations',
            'Recommendations',
            [new DetailZone([new FigureList($application, 'Application', compared: true)]), new DetailZone([new FigureList($ini, 'php.ini', compared: true)])],
            badges: $review === 0 ? [] : [new ValueBadge($review . ' to review', 'warn')],
            reference: new Reference('symfony.com/doc/performance', self::PERFORMANCE),
        );
    }

    /**
     * @return list<DetailRow>
     */
    private static function recipes(SymfonyReading $symfony): array
    {
        $outdated = count($symfony->outdatedRecipes);

        return match (true) {
            $outdated > 0 => [new DetailRow([new DetailCard(
                'flex',
                'Flex recipes',
                [new DetailZone([new NameList($symfony->outdatedRecipes, mono: true)])],
                badges: [new ValueBadge($outdated . ' outdated', 'warn')],
                bounded: true,
                aside: true,
            )])],
            $symfony->recipesUpToDate === true => [new DetailRow([new DetailCard('flex', 'Flex recipes', badges: [new ValueBadge('Up to date', 'ok')], aside: true)])],
            default => [],
        };
    }

    /**
     * @return list<DetailRow|Table>
     */
    private static function packages(SymfonyReading $symfony): array
    {
        $sections = [];

        if ($symfony->abandoned !== []) {
            $names = array_map(
                static fn(string $package, ?string $replacement): string => $replacement === null ? $package : sprintf('%s (use %s)', $package, $replacement),
                array_keys($symfony->abandoned),
                $symfony->abandoned,
            );
            $sections[] = new DetailRow([new DetailCard('abandoned', 'Abandoned packages', [new DetailZone([new NameList($names, mono: true)])], bounded: true, aside: true)]);
        }

        if ($symfony->advisories !== []) {
            $byPackage = [];

            foreach ($symfony->advisories as $advisory) {
                $byPackage[$advisory->package][] = $advisory;
            }

            $count = count($symfony->advisories);
            $sections[] = new Table(
                'symfony-advisories',
                'Security advisories',
                [
                    new Column('package', 'Package', false),
                    new Column('installed', 'Installed', false),
                    new Column('advisories', 'Advisories', false),
                ],
                array_map(static fn(string $package, array $advisories): Row => new Row(hash('xxh128', $package), [
                    'package' => new Cell($package, kind: 'code'),
                    'installed' => new Cell(Sections::value($advisories[0]->version === null ? null : preg_replace('/^v(?=\d)/', '', $advisories[0]->version))),
                    'advisories' => Cell::tags(array_map(self::advisory(...), $advisories)),
                ]), array_keys($byPackage), $byPackage),
                noun: 'package',
                hint: 'published for the versions installed, the packages only required for development left out',
                badge: new ValueBadge($count === 1 ? '1 advisory' : $count . ' advisories', $symfony->advisories[0]->isSevere() ? 'bad' : 'warn'),
            );
        }

        return $sections;
    }

    /**
     * An advisory under its identifier, with its severity when it is rated, leading to its page.
     */
    private static function advisory(PackageAdvisory $advisory): Tag
    {
        $title = $advisory->cve === null ? $advisory->title : preg_replace('/^' . preg_quote($advisory->cve, '/') . '\s*:\s*/', '', $advisory->title) ?? $advisory->title;
        $name = $advisory->cve ?? $advisory->id ?? 'Advisory';

        return new Tag(
            $advisory->severity === null ? $name : $name . ' · ' . $advisory->severity,
            $advisory->isSevere() ? 'bad' : 'warn',
            href: $advisory->link,
            hint: $title,
        );
    }

    /**
     * A recommendation that is followed or not.
     *
     * @param ?bool   $followed null while it is not read
     * @param ?string $how      what makes it followed, on hover
     */
    private static function followed(string $label, ?bool $followed, string $yes, string $no, ?string $how = null, bool $setting = false): Figure
    {
        return match ($followed) {
            true => new Figure($label, $yes, setting: $setting, badge: 'ok', recommended: $yes),
            false => new Figure($label, $no, $how, setting: $setting, badge: 'warn', recommended: $yes),
            null => new Figure($label, setting: $setting, recommended: $yes),
        };
    }

    /**
     * How many scripts OPcache can hold for a value of opcache.max_accelerated_files: the first of its sizes that
     * holds it, 20,000 giving the 32,531 that Symfony recommends.
     */
    private static function scripts(int $setting): int
    {
        foreach (self::OPCACHE_SIZES as $size) {
            if ($size >= $setting) {
                return $size;
            }
        }

        return self::OPCACHE_SIZES[array_key_last(self::OPCACHE_SIZES)];
    }

    /**
     * A setting of PHP that Symfony recommends a least value for.
     *
     * @param \Closure(int): string $written
     * @param ?string               $recommended as Symfony writes it, when it is not the least value itself
     * @param bool                  $judged      false for a setting whose check is ignored: it is neither fine nor to review
     * @param ?string               $hint        what the value written is not, on hover
     */
    private static function least(string $name, ?int $value, int $least, \Closure $written, ?string $recommended = null, bool $judged = true, ?string $hint = null): Figure
    {
        $recommended ??= $written($least);

        if ($value === null) {
            return new Figure($name, setting: true, recommended: $recommended);
        }

        return new Figure($name, $written($value), $hint, setting: true, badge: match (true) {
            !$judged => 'neutral',
            $value >= $least => 'ok',
            default => 'warn',
        }, recommended: $recommended);
    }
}
