<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\BigValue;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailTab;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureList;
use Jmonitor\JmonitorBundle\Dashboard\View\NameList;
use Jmonitor\JmonitorBundle\Dashboard\View\Notice;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\ValueBadge;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Metric\EndOfLife;
use Jmonitor\JmonitorBundle\Stack\Metric\Figures;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\SymfonyReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;

final class SymfonyDetail implements DetailInterface
{
    private const FLEX = 'symfony.flex';

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $symfony = SymfonyReading::of($snapshot, new \DateTimeImmutable('@' . $now));
        $application = Sections::of($snapshot, 'symfony', $now, $reading, static fn(): array => [self::application($symfony, $snapshot, $findings, $now)]);
        $recipes = match ($snapshot->result(self::FLEX)?->state) {
            null => [],
            ResultState::Failed => [new DetailRow([new DetailCard('flex', 'Flex recipes', badges: [new ValueBadge('Not checked')], weight: 3)])],
            default => Sections::of($snapshot, self::FLEX, $now, $reading, static fn(): array => self::recipes($symfony)),
        };

        return self::besides($application, $recipes);
    }

    /**
     * @param list<Finding> $findings
     */
    private static function application(SymfonyReading $symfony, ComponentSnapshot $snapshot, array $findings, int $now): DetailRow
    {
        $support = Sections::support($symfony->support, EndOfLife::dates($snapshot->data('eol.symfony'), $symfony->version), $now);
        $debug = match ($symfony->debug) {
            true => new ValueBadge('Debug on', Sections::mark($findings, 'symfony.debug_in_prod') === null ? null : 'bad'),
            false => new ValueBadge('Debug off'),
            null => null,
        };

        return new DetailRow([
            new DetailColumn([
                new DetailCard(DetailCard::VERSION, 'Symfony version', [new DetailZone([new BigValue('Version', Sections::value($symfony->version))])], badges: $support === null ? [] : [$support]),
                new DetailCard('environment', 'Environment', [new DetailZone([new BigValue('Environment', Sections::value($symfony->environment))])], badges: $debug === null ? [] : [$debug]),
            ], 2),
            new DetailCard('application', 'Recommendations and bundles', tabs: [
                new DetailTab('Recommendations', [
                    new FigureList([
                        self::enabled('OPcache', $symfony->opcacheEnabled, 'bad'),
                        self::enabled('APCu', $symfony->apcuEnabled, 'warn'),
                    ]),
                    new FigureList([
                        self::recommended(
                            'realpath_cache_size',
                            $symfony->realpathCacheSize,
                            StackChecks::REALPATH_CACHE_SIZE,
                            static fn(int $bytes): string => Figures::bytes($bytes),
                            'Symfony recommends 4096K or more',
                        ),
                        self::recommended(
                            'realpath_cache_ttl',
                            $symfony->realpathCacheTtl,
                            StackChecks::REALPATH_CACHE_TTL,
                            static fn(int $seconds): string => Sections::unbroken($seconds . ' s'),
                            'Symfony recommends ' . StackChecks::REALPATH_CACHE_TTL . ' s or more',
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
                weight: 3,
            )])],
            $symfony->recipesUpToDate === true => [new DetailRow([new DetailCard('flex', 'Flex recipes', badges: [new ValueBadge('Up to date', 'ok')], weight: 3)])],
            default => [],
        };
    }

    /**
     * The card of the recipes set in the row of the application, when both have one.
     *
     * @param list<FigureBox|Notice|Table|DetailRow> $application
     * @param list<FigureBox|Notice|Table|DetailRow> $recipes
     *
     * @return list<FigureBox|Notice|Table|DetailRow>
     */
    private static function besides(array $application, array $recipes): array
    {
        if (($application[0] ?? null) instanceof DetailRow && ($recipes[0] ?? null) instanceof DetailRow) {
            return [new DetailRow([...$application[0]->items, ...$recipes[0]->items]), ...array_slice($application, 1), ...array_slice($recipes, 1)];
        }

        return [...$application, ...$recipes];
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
     * @param \Closure(int): string $written
     */
    private static function recommended(string $name, ?int $value, int $least, \Closure $written, string $hint): Figure
    {
        return $value === null
            ? new Figure($name, setting: true)
            : new Figure($name, $written($value), $hint, setting: true, badge: $value >= $least ? 'ok' : 'warn');
    }
}
