<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailNote;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\NameList;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Screen\Marks;
use Jmonitor\JmonitorBundle\Stack\Reading\PackageAdvisory;
use Jmonitor\JmonitorBundle\Stack\Reading\SymfonyReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;

final class SymfonyDetail implements DetailInterface
{
    private const FLEX = 'symfony.flex';
    private const ADVISORIES = 'symfony.advisories';
    private const FLEX_FAILED = 'Runs composer recipes in the project directory: composer must be available to the web server. Setting stack.symfony.flex to false hides this card.';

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
        $application = Sections::of($snapshot, 'symfony', $now, $reading, fn(): array => [$this->application($symfony, $snapshot, $findings, $now)]);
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

        return self::besides($application, $recipes, $packages);
    }

    /**
     * @param list<Finding> $findings
     */
    private function application(SymfonyReading $symfony, ComponentSnapshot $snapshot, array $findings, int $now): DetailRow
    {
        $support = Sections::support($symfony->support, EndOfLife::dates($snapshot->data('eol.symfony'), $symfony->version), $now);
        $debug = match ($symfony->debug) {
            true => new ValueBadge('Debug on', Sections::mark($findings, 'symfony.debug_in_prod') === null ? null : 'bad'),
            false => new ValueBadge('Debug off'),
            null => null,
        };

        return new DetailRow([
            new DetailColumn([
                new DetailCard(DetailCard::VERSION, 'Version', [new DetailZone([new BigValue('Version', Sections::value($symfony->version))])], badges: $support === null ? [] : [$support]),
                new DetailCard('environment', 'Environment', [new DetailZone([new BigValue('Environment', Sections::value($symfony->environment))])], badges: $debug === null ? [] : [$debug]),
            ], 2),
            new DetailCard('application', 'Recommendations and bundles', tabs: [
                new DetailTab('Recommendations', [
                    new FigureList([
                        self::enabled('OPcache', $symfony->opcacheEnabled, 'bad'),
                        self::enabled('APCu', $symfony->apcuEnabled, 'warn'),
                    ]),
                    new FigureList([
                        $this->recommended(
                            'realpath_cache_size',
                            $symfony->realpathCacheSize,
                            StackChecks::REALPATH_CACHE_SIZE,
                            static fn(int $bytes): string => Figures::bytes($bytes),
                            'at least ' . Format::number(StackChecks::REALPATH_CACHE_SIZE) . ' bytes, as Symfony recommends',
                        ),
                        $this->recommended(
                            'realpath_cache_ttl',
                            $symfony->realpathCacheTtl,
                            StackChecks::REALPATH_CACHE_TTL,
                            static fn(int $seconds): string => Sections::unbroken($seconds . ' s'),
                            'at least ' . Sections::unbroken(StackChecks::REALPATH_CACHE_TTL . ' s') . ', as Symfony recommends',
                        ),
                    ], 'php.ini'),
                ]),
                new DetailTab('Bundles', [new NameList($symfony->bundles, inline: true)], count($symfony->bundles)),
            ], bounded: true, weight: 3),
        ]);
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
            $sections[] = new DetailRow([new DetailCard('abandoned', 'Abandoned packages', [new DetailZone([new NameList($names, mono: true)])], bounded: true, weight: 3)]);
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
     * The cards that open the sets, set in the row of the application: stacked in one column when there are several.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> $application
     * @param list<FigureBox|Notice|Table|DetailRow> ...$sets
     *
     * @return list<FigureBox|Notice|Table|DetailRow>
     */
    private static function besides(array $application, array ...$sets): array
    {
        $cards = [];
        $rest = [];

        foreach ($sets as $set) {
            if (($set[0] ?? null) instanceof DetailRow) {
                array_push($cards, ...array_filter($set[0]->items, static fn(DetailCard|DetailColumn $item): bool => $item instanceof DetailCard));
                $set = array_slice($set, 1);
            }

            array_push($rest, ...$set);
        }

        $side = count($cards) > 1 ? [new DetailColumn($cards, 3)] : $cards;

        if ($side === []) {
            return [...$application, ...$rest];
        }

        if (($application[0] ?? null) instanceof DetailRow) {
            return [new DetailRow([...$application[0]->items, ...$side]), ...array_slice($application, 1), ...$rest];
        }

        return [...$application, new DetailRow($side), ...$rest];
    }

    /**
     * @param 'bad'|'warn' $tone when it is disabled
     */
    private static function enabled(string $label, ?bool $enabled, string $tone): Figure
    {
        return match ($enabled) {
            true => new Figure($label, 'Enabled', badge: 'ok'),
            false => new Figure($label, 'Disabled', badge: $tone),
            null => new Figure($label),
        };
    }

    /**
     * A setting of PHP that a check of PHP judges: in the tag of that check below its threshold.
     *
     * @param \Closure(int): string $written
     */
    private function recommended(string $name, ?int $value, int $least, \Closure $written, string $hint): Figure
    {
        if ($value === null) {
            return new Figure($name, setting: true);
        }

        $judged = $this->checks->judges('php.' . $name);

        return new Figure(
            $name,
            $written($value),
            $hint,
            $judged && $value < $least ? Marks::severity(Severity::Info) : null,
            setting: true,
            badge: $judged && $value >= $least ? 'ok' : null,
        );
    }
}
