<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailZone;
use Jmonitor\JmonitorBundle\Dashboard\View\Row;
use Jmonitor\JmonitorBundle\Dashboard\View\Table;
use Jmonitor\JmonitorBundle\Dashboard\View\Tag;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\StackChecks;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\SymfonyDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class SymfonyDetailTest extends TestCase
{
    use DescribesSections;

    private const OUTDATED = ['up_to_date' => false, 'outdated_recipes' => ['doctrine/doctrine-bundle', 'symfony/framework-bundle']];

    private const BUNDLES = ['FrameworkBundle', 'TwigBundle', 'JmonitorBundle'];

    /** the rows of the application: its three values, what Symfony recommends, its bundles */
    private const APPLICATION = ['cards: version, environment, deploy', 'cards: recommendations', 'cards: bundles'];

    private const PACKAGES = [
        'advisories' => [
            ['package' => 'twig/twig', 'version' => 'v3.31.0', 'id' => 'PKSA-abcd', 'title' => 'Sandbox bypass', 'cve' => null, 'link' => null, 'severity' => null],
            ['package' => 'twig/twig', 'version' => 'v3.31.0', 'id' => null, 'title' => 'Sandbox escape', 'cve' => null, 'link' => 'https://example.org/escape', 'severity' => null],
            ['package' => 'symfony/http-kernel', 'version' => 'v7.4.2', 'id' => 'PKSA-1', 'title' => 'CVE-2026-1001: Profiler left open', 'cve' => 'CVE-2026-1001', 'link' => 'https://symfony.com/cve-2026-1001', 'severity' => 'high'],
            ['package' => 'symfony/routing', 'version' => null, 'id' => 'PKSA-2', 'title' => 'CVE-2026-1002 : Loose match', 'cve' => 'CVE-2026-1002', 'link' => 'https://symfony.com/cve-2026-1002', 'severity' => 'medium'],
        ],
        'abandoned' => ['swiftmailer/swiftmailer' => 'symfony/mailer', 'acme/left-alone' => null],
    ];

    public function testSymfonyShowsItsVersionEnvironmentDeployRecommendationsBundlesAndOutdatedRecipes(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, [
            'symfony' => ['version' => '6.4.20'] + Snapshots::symfony(),
            'symfony.flex' => self::OUTDATED,
            'eol.symfony' => Snapshots::cycles(),
        ]);

        $findings = self::findings($snapshot);
        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame([...self::APPLICATION, 'cards: flex'], self::titles($sections));
        self::assertSame([
            DetailCard::VERSION => ['Version', ['Security fixes only {warn}'], ['Version' => '6.4.20', 'Active support' => 'ended 30 Nov 2025', 'Security fixes' => 'until 30 Nov 2027']],
            'environment' => ['Environment', [], ['Environment' => 'prod', 'Debug' => 'Off {ok}']],
            'deploy' => ['Last deploy', [], ['Last deploy' => '2 h ago', 'Container built' => '28 May, 18:26 UTC']],
            'recommendations' => ['Recommendations', ['1 to review {warn}'], [
                'OPcache' => 'Enabled {ok} → Enabled',
                'deepclone extension' => 'Installed {ok} → Installed',
                'Composer autoloader' => 'Authoritative {ok} → Authoritative',
                'Service container' => 'Single file {ok} → Single file',
                'Enabled locales' => 'fr, en {ok} → Restricted',
                'opcache.memory_consumption' => '256 MB {ok} → 256 MB',
                'opcache.interned_strings_buffer' => '32 MB {ok} → 32 MB',
                'opcache.max_accelerated_files' => '32,531 {ok} → 32,531',
                'opcache.validate_timestamps' => 'Off {ok} → Off',
                'opcache.preload' => 'Set {ok} → Set',
                'realpath_cache_size' => '4 MB {ok} → 4 MB',
                'realpath_cache_ttl' => '120 s {warn} → 600 s',
            ]],
            'bundles' => ['Bundles', ['3'], ['names' => self::BUNDLES]],
            'flex' => ['Flex recipes', ['2 outdated {warn}'], ['names' => ['doctrine/doctrine-bundle', 'symfony/framework-bundle']]],
        ], self::plain(self::cards($sections)));
        self::assertContains('symfony.security_only', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame([], self::ages($sections));

        $recommendations = self::detailCards($sections)[3];
        self::assertSame(['recommendations', 'https://symfony.com/doc/current/performance.html'], [$recommendations->key, $recommendations->reference?->href]);
        self::assertSame(
            [['Application', true], ['php.ini', true]],
            array_map(static fn(DetailZone $zone): array => [$zone->parts[0]->title, $zone->parts[0]->compared], $recommendations->zones),
            'each list is written beside what Symfony recommends',
        );
    }

    public function testARecommendationIsFollowedFromItsThresholdOn(): void
    {
        $values = static function (array $php): array {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['php' => $php + Snapshots::symfony()['php']] + Snapshots::symfony()]);

            return array_slice(self::plain(self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['recommendations'][2]), 5);
        };

        self::assertSame(
            [
                'opcache.memory_consumption' => '256 MB {ok} → 256 MB',
                'opcache.interned_strings_buffer' => '32 MB {ok} → 32 MB',
                'opcache.max_accelerated_files' => '32,531 {ok} → 32,531',
                'opcache.validate_timestamps' => 'Off {ok} → Off',
                'opcache.preload' => 'Set {ok} → Set',
                'realpath_cache_size' => '3.9 MB {ok} → 4 MB',
                'realpath_cache_ttl' => '600 s {ok} → 600 s',
            ],
            $values(['realpath_cache_size' => '4096000', 'realpath_cache_ttl' => '600']),
        );
        self::assertSame(
            [
                'opcache.memory_consumption' => '255 MB {warn} → 256 MB',
                'opcache.interned_strings_buffer' => '31 MB {warn} → 32 MB',
                'opcache.max_accelerated_files' => '16,229 {warn} → 32,531',
                'opcache.validate_timestamps' => 'On {warn} → Off',
                'opcache.preload' => 'Not set {warn} → Set',
                'realpath_cache_size' => '3.9 MB {warn} → 4 MB',
                'realpath_cache_ttl' => '599 s {warn} → 600 s',
            ],
            $values([
                'opcache.memory_consumption' => '255',
                'opcache.interned_strings_buffer' => '31',
                'opcache.max_accelerated_files' => '16229',
                'opcache.validate_timestamps' => '1',
                'opcache.preload' => '',
                'realpath_cache_size' => '4095999',
                'realpath_cache_ttl' => '599',
            ]),
        );
    }

    public function testTheScriptsOpcacheHoldsAreTheSizeItRoundsItsSettingUpTo(): void
    {
        $files = static function (string $setting): array {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['php' => ['opcache.max_accelerated_files' => $setting] + Snapshots::symfony()['php']] + Snapshots::symfony()]);
            $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

            return [self::plain(self::cards($sections))['recommendations'][2]['opcache.max_accelerated_files'], self::plain(self::cardHints($sections))['recommendations / opcache.max_accelerated_files']];
        };

        self::assertSame(['32,531 {ok} → 32,531', 'set to 20,000, which OPcache rounds up to 32,531'], $files('20000'), 'what Symfony recommended for years gives what it recommends now');
        self::assertSame(['32,531 {ok} → 32,531', 'set to 16,230, which OPcache rounds up to 32,531'], $files('16230'));
        self::assertSame(['16,229 {warn} → 32,531', null], $files('16229'));
        self::assertSame(['16,229 {warn} → 32,531', 'set to 10,000, which OPcache rounds up to 16,229'], $files('10000'));
        self::assertSame(['32,531 {ok} → 32,531', null], $files('32531'));
        self::assertSame(['65,407 {ok} → 32,531', 'set to 32,532, which OPcache rounds up to 65,407'], $files('32532'));
        self::assertSame(['1,048,793 {ok} → 32,531', 'set to 1,000,000, which OPcache rounds up to 1,048,793'], $files('1000000'));
    }

    public function testWhatTheApplicationDoesNotFollowIsToReview(): void
    {
        $application = ['built_at' => null, 'single_file' => false, 'locales' => [], 'authoritative' => false, 'deepclone' => false];
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['php' => ['opcache' => false] + Snapshots::symfony()['php'], 'application' => $application] + Snapshots::symfony()]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);
        $card = self::plain(self::cards($sections))['recommendations'];

        self::assertSame(['6 to review {warn}'], $card[1]);
        self::assertSame(
            [
                'OPcache' => 'Disabled {warn} → Enabled',
                'deepclone extension' => 'Polyfill {warn} → Installed',
                'Composer autoloader' => 'Not authoritative {warn} → Authoritative',
                'Service container' => 'Many files {warn} → Single file',
                'Enabled locales' => 'All {warn} → Restricted',
            ],
            array_slice($card[2], 0, 5),
        );
        self::assertSame(
            ['pie install symfony/deepclone', 'composer dump-autoload --no-dev --classmap-authoritative', '.container.dumper.inline_factories: true', 'framework.enabled_locales'],
            array_map(static fn(string $label): ?string => self::cardHints($sections)['recommendations / ' . $label], ['deepclone extension', 'Composer autoloader', 'Service container', 'Enabled locales']),
            'what makes each one followed, on hover',
        );
    }

    public function testTheRecommendationsAreJudgedTheSameInEveryEnvironment(): void
    {
        $recommendations = static function (array $symfony): array {
            $php = ['opcache.validate_timestamps' => '1', 'opcache.preload' => ''] + Snapshots::symfony()['php'];
            $application = ['authoritative' => false, 'single_file' => false] + Snapshots::symfony()['application'];
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => $symfony + ['php' => $php, 'application' => $application] + Snapshots::symfony()]);

            return self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['recommendations'];
        };

        $production = $recommendations(['env' => 'prod', 'debug' => false]);

        self::assertSame(['5 to review {warn}'], $production[1]);
        self::assertSame($production, $recommendations(['env' => 'dev', 'debug' => true]), 'development shows what production would show in the same state');
    }

    public function testManyLocalesAreCountedAndNamedOnHover(): void
    {
        $locales = static function (array $locales): array {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['application' => ['locales' => $locales] + Snapshots::symfony()['application']] + Snapshots::symfony()]);
            $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

            return [self::cards($sections)['recommendations'][2]['Enabled locales'], self::cardHints($sections)['recommendations / Enabled locales']];
        };

        self::assertSame(['fr, en, de {ok} → Restricted', 'fr, en, de'], $locales(['fr', 'en', 'de']));
        self::assertSame(['4 locales {ok} → Restricted', 'fr, en, de, es'], $locales(['fr', 'en', 'de', 'es']));
    }

    public function testWhatDoesNotApplyHasNoLine(): void
    {
        $application = ['locales' => null, 'deepclone' => null] + Snapshots::symfony()['application'];
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['application' => $application] + Snapshots::symfony()]);

        $values = self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['recommendations'][2];

        self::assertSame(['OPcache', 'Composer autoloader', 'Service container'], array_slice(array_keys($values), 0, 3));
        self::assertArrayNotHasKey('Enabled locales', $values, 'an application that translates nothing');
        self::assertArrayNotHasKey('deepclone extension', $values, 'a Symfony that does not use it');
    }

    public function testRecommendationsLeftOutOfTheChecksAreNeitherFineNorToReview(): void
    {
        $php = ['realpath_cache_size' => '4095999', 'realpath_cache_ttl' => '600'] + Snapshots::symfony()['php'];
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['php' => $php] + Snapshots::symfony()]);
        $detail = new SymfonyDetail(new StackChecks(['php.realpath_cache_size', 'php.realpath_cache_ttl'], false, new MockClock('@' . Snapshots::NOW)));

        $card = self::plain(self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW))['recommendations']);

        self::assertSame(['3.9 MB {neutral} → 4 MB', '600 s {neutral} → 600 s'], [$card[2]['realpath_cache_size'], $card[2]['realpath_cache_ttl']]);
        self::assertSame([], $card[1], 'nothing to review');
    }

    public function testRecommendationsNotReadYetAreMissingBesideWhatIsRecommended(): void
    {
        $symfony = Snapshots::symfony();
        unset($symfony['php'], $symfony['application']);
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => $symfony]);

        $cards = self::plain(self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));

        self::assertSame(['Recommendations', [], [
            'OPcache' => '— → Enabled',
            'Composer autoloader' => '— → Authoritative',
            'Service container' => '— → Single file',
            'opcache.memory_consumption' => '— → 256 MB',
            'opcache.interned_strings_buffer' => '— → 32 MB',
            'opcache.max_accelerated_files' => '— → 32,531',
            'opcache.validate_timestamps' => '— → Off',
            'opcache.preload' => '— → Set',
            'realpath_cache_size' => '— → 4 MB',
            'realpath_cache_ttl' => '— → 600 s',
        ]], $cards['recommendations']);
        self::assertSame(['Last deploy', [], ['Last deploy' => '—']], $cards['deploy'], 'a container that does not say when it was built');
    }

    public function testTheLastDeployIsWhenTheContainerWasBuilt(): void
    {
        $deploy = static function (int $builtAt): array {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['application' => ['built_at' => $builtAt] + Snapshots::symfony()['application']] + Snapshots::symfony()]);

            return self::plain(self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['deploy'][2]);
        };

        self::assertSame(['Last deploy' => '3 d ago', 'Container built' => '25 May, 20:26 UTC'], $deploy(Snapshots::NOW - 3 * 86_400));
        self::assertSame(['Last deploy' => '178 d ago', 'Container built' => '1 Dec 2025, 12:00 UTC'], $deploy(1_764_590_400), 'the year of another year is written');
    }

    public function testRecipesUpToDateAreABadgeWithoutAList(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => ['up_to_date' => true, 'outdated_recipes' => []]]);

        $cards = self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(['Flex recipes', ['Up to date {ok}'], []], $cards['flex']);
    }

    public function testWithoutTheRecipeCheckThereIsNoFlexCard(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]);

        self::assertSame(self::APPLICATION, self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
    }

    public function testTheAdvisoriesAreATableAndTheAbandonedPackagesACard(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED, 'symfony.advisories' => self::PACKAGES]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame([...self::APPLICATION, 'cards: flex', 'cards: abandoned', 'Security advisories'], self::titles($sections));
        self::assertSame(['Abandoned packages', [], ['names' => ['acme/left-alone', 'swiftmailer/swiftmailer (use symfony/mailer)']]], self::cards($sections)['abandoned']);
        self::assertSame(
            ['flex', 'abandoned'],
            array_values(array_map(static fn(DetailCard $card): string => $card->key, array_filter(self::detailCards($sections), static fn(DetailCard $card): bool => $card->aside))),
            'the recipes and the abandoned packages stand beside the rest, with the checks that count them',
        );

        $table = $sections[5];
        self::assertInstanceOf(Table::class, $table);
        self::assertSame('symfony-advisories', $table->id);
        self::assertSame(['Package', 'Installed', 'Advisories'], array_map(static fn(Column $column): string => $column->label, $table->columns));
        self::assertSame(
            ['symfony/http-kernel | 7.4.2', 'symfony/routing | —', 'twig/twig | 3.31.0'],
            array_map(static fn(Row $row): string => $row->cells['package']->text . ' | ' . $row->cells['installed']->text, $table->rows),
            'one row per package, the most severe first',
        );
        self::assertSame(
            [
                [['CVE-2026-1001 · high', 'bad', 'https://symfony.com/cve-2026-1001', 'Profiler left open']],
                [['CVE-2026-1002 · medium', 'warn', 'https://symfony.com/cve-2026-1002', 'Loose match']],
                [['Advisory', 'warn', 'https://example.org/escape', 'Sandbox escape'], ['PKSA-abcd', 'warn', null, 'Sandbox bypass']],
            ],
            array_map(static fn(Row $row): array => array_map(static fn(Tag $tag): array => [$tag->text, $tag->tone, $tag->href, $tag->hint], $row->cells['advisories']->tags), $table->rows),
        );
        self::assertSame(['tags', 'tags', 'tags'], array_map(static fn(Row $row): string => $row->cells['advisories']->kind, $table->rows));
        self::assertCount(3, array_unique(array_map(static fn(Row $row): string => $row->key, $table->rows)));
        self::assertSame(['4 advisories', 'bad'], [$table->badge?->text, $table->badge?->tone]);
        self::assertSame('packages', $table->nounFor(2));
    }

    public function testTheBadgeOfTheAdvisoriesCountsThemInTheToneOfTheirCheck(): void
    {
        $badge = static function (?string ...$severities): array {
            $advisories = array_map(static fn(?string $severity, int $rank): array => ['package' => 'twig/twig', 'version' => 'dev-main', 'title' => 'Advisory ' . $rank, 'severity' => $severity], $severities, array_keys($severities));
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.advisories' => ['advisories' => $advisories, 'abandoned' => []]]);
            $table = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)[3];
            self::assertInstanceOf(Table::class, $table);
            self::assertSame('dev-main', $table->rows[0]->cells['installed']->text);
            self::assertCount(1, $table->rows);

            return [$table->badge?->text, $table->badge?->tone];
        };

        self::assertSame(['1 advisory', 'warn'], $badge(null));
        self::assertSame(['2 advisories', 'warn'], $badge('medium', 'low'));
        self::assertSame(['3 advisories', 'bad'], $badge(null, 'low', 'high'));
        self::assertSame(['1 advisory', 'bad'], $badge('critical'));
    }

    public function testWithoutAdvisoryNorAbandonedPackageNothingIsSaid(): void
    {
        $read = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.advisories' => ['advisories' => [], 'abandoned' => []]]);
        $failed = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.advisories' => ResultState::Failed]);
        $off = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]);

        foreach ([$read, $failed, $off] as $snapshot) {
            self::assertSame(self::APPLICATION, self::titles(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)));
        }

        self::assertSame(
            [['symfony.advisories.failed', 'Info', 'The security advisories could not be checked', Snapshots::FAILURE]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->name, $finding->headline, $finding->cause], self::findings($failed)),
        );
    }

    public function testOnlyTheAbandonedPackagesOrOnlyTheAdvisories(): void
    {
        $abandoned = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.advisories' => ['advisories' => [], 'abandoned' => self::PACKAGES['abandoned']]]);
        $advisories = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.advisories' => ['advisories' => self::PACKAGES['advisories'], 'abandoned' => []]]);

        $sections = self::detail()->sections(self::instance($abandoned), [], Snapshots::NOW);
        self::assertSame([...self::APPLICATION, 'cards: abandoned'], self::titles($sections));
        self::assertSame([...self::APPLICATION, 'Security advisories'], self::titles(self::detail()->sections(self::instance($advisories), [], Snapshots::NOW)));
    }

    public function testThePackagesAreBeingReadUntilReadAndSayTheirAgeOnceOutdated(): void
    {
        $pending = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending, 'symfony.advisories' => ResultState::Pending]);

        self::assertSame([...self::APPLICATION, 'reading', 'reading'], self::titles(self::detail()->sections(self::instance($pending), [], Snapshots::NOW)));
        self::assertSame(self::APPLICATION, self::titles(self::detail()->sections(self::instance($pending), [], Snapshots::NOW, false)));

        $stale = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.advisories' => self::PACKAGES], ['symfony.advisories' => ResultState::Stale]);
        $sections = self::detail()->sections(self::instance($stale), [], Snapshots::NOW);

        self::assertSame(['Security advisories' => ['read ' . self::nb('1 h') . ' ago', null, null], 'abandoned' => ['read ' . self::nb('1 h') . ' ago', null, null]], self::ages($sections));
    }

    public function testDebugInProdIsABadBadge(): void
    {
        $debug = static function (array $symfony): string {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => $symfony + Snapshots::symfony(), 'eol.symfony' => Snapshots::cycles()]);

            return self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))['environment'][2]['Debug'];
        };

        self::assertSame('On {bad}', $debug(['debug' => true]));
        self::assertSame('On {neutral}', $debug(['debug' => true, 'env' => 'dev']));
        self::assertSame('Off {ok}', $debug(['debug' => false, 'env' => 'dev']));
    }

    public function testAFailedRecipeCheckSaysWhyOnItsCardAndRaisesNoCheck(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame([...self::APPLICATION, 'cards: flex'], self::titles($sections), 'no notice');
        self::assertSame(
            ['Flex recipes', ['Not checked'], ['note' => Snapshots::FAILURE . ' / Setting stack.symfony.flex to false hides this card.']],
            self::cards($sections)['flex'],
        );
        self::assertSame([], $findings);
    }

    public function testACardSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $flex = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending, 'eol.symfony' => ResultState::Busy]);

        self::assertSame([...self::APPLICATION, 'reading'], self::titles(self::detail()->sections(self::instance($flex), [], Snapshots::NOW)));
        self::assertSame(self::APPLICATION, self::titles(self::detail()->sections(self::instance($flex), [], Snapshots::NOW, false)));

        $nothing = Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Pending, 'symfony.flex' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures'], ['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($nothing), [], Snapshots::NOW)));
        self::assertSame([], self::detail()->sections(self::instance($nothing), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedValueSaysItsAgeOnItsCardUnlessItIsTheMainOne(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED], ['symfony.flex' => ResultState::Stale]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame([...self::APPLICATION, 'cards: flex'], self::titles($sections), 'no notice');
        self::assertSame(['flex' => ['read ' . self::nb('1 h') . ' ago', null, null]], self::ages($sections));

        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED], ['symfony' => ResultState::Stale]);

        self::assertSame([], self::ages(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)), 'the head of the page says the age of the main value');
    }

    public function testAFailedRenewalSaysWhyAndWhenItIsRetriedOnTheAgeOfItsCard(): void
    {
        $snapshot = new ComponentSnapshot(Component::Symfony, [
            'symfony' => new CollectorResult('symfony', Snapshots::symfony(), ResultState::Fresh, collectedAt: Snapshots::NOW, expiresAt: Snapshots::NOW + 60),
            'symfony.flex' => new CollectorResult('symfony.flex', self::OUTDATED, ResultState::Stale, 'composer is not installed', Snapshots::NOW - 86_400, expiresAt: Snapshots::NOW + 3 * 3_600),
        ]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(
            ['flex' => ['read ' . self::nb('1 d') . ' ago', 'warn', 'Could not be read again: composer is not installed (next try in ' . self::nb('3 h') . ')']],
            self::ages($sections),
        );
        self::assertSame(['2 outdated {warn}'], self::cards($sections)['flex'][1], 'the last values read stay');
    }

    public function testAFailedApplicationLeavesTheRecipes(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony.flex' => self::OUTDATED], ['symfony' => ResultState::Failed]);

        self::assertSame(['cards: flex'], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            self::detail()->sections(self::instance(Snapshots::of(Component::Symfony, ['symfony' => [], 'symfony.flex' => []])), [], Snapshots::NOW),
            self::detail()->sections(self::instance(Snapshots::of(Component::Symfony, [
                'symfony' => [
                    'version' => [7],
                    'env' => null,
                    'debug' => 'maybe',
                    'bundles' => ['FrameworkBundle', 3, ['x']],
                    'php' => ['opcache' => 'perhaps', 'opcache.memory_consumption' => 'much', 'opcache.preload' => 7, 'realpath_cache_size' => 'lots', 'realpath_cache_ttl' => []],
                    'application' => ['built_at' => 'yesterday', 'single_file' => 'perhaps', 'locales' => 'fr', 'authoritative' => [], 'deepclone' => 'no idea'],
                ],
                'symfony.flex' => ['up_to_date' => 'perhaps', 'outdated_recipes' => 'all'],
                'eol.symfony' => ['cycles' => [7]],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame(self::APPLICATION, self::titles($empty), 'no card of recipes without a value');
        self::assertSame(
            [
                DetailCard::VERSION => ['Version', [], ['Version' => '—']],
                'environment' => ['Environment', [], ['Environment' => '—', 'Debug' => '—']],
                'deploy' => ['Last deploy', [], ['Last deploy' => '—']],
                'bundles' => ['Bundles', ['0'], ['names' => []]],
            ],
            array_diff_key(self::cards($empty), ['recommendations' => true]),
        );
        self::assertSame(['Bundles', ['1'], ['names' => ['FrameworkBundle']]], self::cards($odd)['bundles']);
        self::assertSame(self::APPLICATION, self::titles($odd));
        self::assertSame([], self::cards($odd)['recommendations'][1], 'nothing to review in what cannot be read');
        self::assertSame('— → Enabled', self::cards($odd)['recommendations'][2]['OPcache']);
    }

    private static function detail(): SymfonyDetail
    {
        return new SymfonyDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
