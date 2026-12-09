<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Cell;
use Jmonitor\JmonitorBundle\Dashboard\View\Column;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailColumn;
use Jmonitor\JmonitorBundle\Dashboard\View\DetailRow;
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

    private const PACKAGES = [
        'advisories' => [
            ['package' => 'twig/twig', 'version' => 'v3.31.0', 'id' => 'PKSA-abcd', 'title' => 'Sandbox bypass', 'cve' => null, 'link' => null, 'severity' => null],
            ['package' => 'twig/twig', 'version' => 'v3.31.0', 'id' => null, 'title' => 'Sandbox escape', 'cve' => null, 'link' => 'https://example.org/escape', 'severity' => null],
            ['package' => 'symfony/http-kernel', 'version' => 'v7.4.2', 'id' => 'PKSA-1', 'title' => 'CVE-2026-1001: Profiler left open', 'cve' => 'CVE-2026-1001', 'link' => 'https://symfony.com/cve-2026-1001', 'severity' => 'high'],
            ['package' => 'symfony/routing', 'version' => null, 'id' => 'PKSA-2', 'title' => 'CVE-2026-1002 : Loose match', 'cve' => 'CVE-2026-1002', 'link' => 'https://symfony.com/cve-2026-1002', 'severity' => 'medium'],
        ],
        'abandoned' => ['swiftmailer/swiftmailer' => 'symfony/mailer', 'acme/left-alone' => null],
    ];

    public function testSymfonyShowsItsVersionEnvironmentRecommendationsBundlesAndOutdatedRecipes(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, [
            'symfony' => ['version' => '6.4.20'] + Snapshots::symfony(),
            'symfony.flex' => self::OUTDATED,
            'eol.symfony' => Snapshots::cycles(),
        ]);

        $findings = self::findings($snapshot);
        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['cards: version, environment, application, flex'], self::titles($sections));
        self::assertSame([
            DetailCard::VERSION => ['Version', ['Security fixes only {warn}'], ['Version' => '6.4.20']],
            'environment' => ['Environment', ['Debug off'], ['Environment' => 'prod']],
            'application' => ['Recommendations and bundles', [], [
                'OPcache' => 'Enabled {ok}',
                'APCu' => 'Disabled {warn}',
                'realpath_cache_size' => self::nb('4 MB') . ' {ok}',
                'realpath_cache_ttl' => self::nb('120 s') . ' [Info]',
                'Bundles (3)' => self::BUNDLES,
            ]],
            'flex' => ['Flex recipes', ['2 outdated {warn}'], ['names' => ['doctrine/doctrine-bundle', 'symfony/framework-bundle']]],
        ], self::cards($sections));
        self::assertSame(['at least 4,096,000 bytes, as Symfony recommends', 'at least ' . self::nb('600 s') . ', as Symfony recommends'], [self::cardHints($sections)['application / realpath_cache_size'], self::cardHints($sections)['application / realpath_cache_ttl']]);
        self::assertContains('symfony.security_only', array_map(static fn(Finding $finding): string => $finding->id, $findings));
        self::assertSame([], self::ages($sections));
    }

    public function testTheRecommendationsFollowTheThresholdsOfTheChecks(): void
    {
        $php = ['opcache' => false, 'apcu' => true, 'realpath_cache_size' => '4095999', 'realpath_cache_ttl' => '600'];
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['php' => $php] + Snapshots::symfony()]);

        $values = self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['application'][2];

        self::assertSame(
            ['Disabled {bad}', 'Enabled {ok}', self::nb('3.9 MB') . ' [Info]', self::nb('600 s') . ' {ok}'],
            [$values['OPcache'], $values['APCu'], $values['realpath_cache_size'], $values['realpath_cache_ttl']],
        );
    }

    public function testRecommendationsLeftOutOfTheChecksAreNeitherTaggedNorSaidToBeFine(): void
    {
        $php = ['opcache' => true, 'apcu' => true, 'realpath_cache_size' => '4095999', 'realpath_cache_ttl' => '600'];
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['php' => $php] + Snapshots::symfony()]);
        $detail = new SymfonyDetail(new StackChecks(['php.realpath_cache_size', 'php.realpath_cache_ttl'], false, new MockClock('@' . Snapshots::NOW)));

        $values = self::cards($detail->sections(self::instance($snapshot), [], Snapshots::NOW))['application'][2];

        self::assertSame([self::nb('3.9 MB'), self::nb('600 s')], [$values['realpath_cache_size'], $values['realpath_cache_ttl']]);
    }

    public function testRecommendationsNotReadYetAreMissing(): void
    {
        $symfony = Snapshots::symfony();
        unset($symfony['php']);
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => $symfony]);

        $values = self::cards(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW))['application'][2];

        self::assertSame(['—', '—', '—', '—'], [$values['OPcache'], $values['APCu'], $values['realpath_cache_size'], $values['realpath_cache_ttl']]);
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

        self::assertSame(['cards: version, environment, application'], self::titles(self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)));
    }

    public function testTheAdvisoriesAreATableAndTheAbandonedPackagesACard(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED, 'symfony.advisories' => self::PACKAGES]);

        $sections = self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['cards: version, environment, application, flex, abandoned', 'Security advisories'], self::titles($sections));
        self::assertSame(['Abandoned packages', [], ['names' => ['acme/left-alone', 'swiftmailer/swiftmailer (use symfony/mailer)']]], self::cards($sections)['abandoned']);
        self::assertInstanceOf(DetailRow::class, $sections[0]);
        self::assertSame(
            ['version + environment', 'application', 'flex + abandoned'],
            array_map(static fn(DetailCard|DetailColumn $item): string => $item instanceof DetailCard ? $item->key : implode(' + ', array_map(static fn(DetailCard $card): string => $card->key, $item->cards)), $sections[0]->items),
            'the recipes and the abandoned packages share one place of the row',
        );

        $table = $sections[1];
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
            $table = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW)[1];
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
            self::assertSame(['cards: version, environment, application'], self::titles(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW)));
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
        self::assertSame(['cards: version, environment, application, abandoned'], self::titles($sections));
        self::assertInstanceOf(DetailRow::class, $sections[0]);
        self::assertInstanceOf(DetailCard::class, $sections[0]->items[2], 'alone, the card needs no column');
        self::assertSame(['cards: version, environment, application', 'Security advisories'], self::titles(self::detail()->sections(self::instance($advisories), [], Snapshots::NOW)));
    }

    public function testThePackagesAreBeingReadUntilReadAndSayTheirAgeOnceOutdated(): void
    {
        $pending = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending, 'symfony.advisories' => ResultState::Pending]);

        self::assertSame(['cards: version, environment, application', 'reading', 'reading'], self::titles(self::detail()->sections(self::instance($pending), [], Snapshots::NOW)));
        self::assertSame(['cards: version, environment, application'], self::titles(self::detail()->sections(self::instance($pending), [], Snapshots::NOW, false)));

        $stale = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.advisories' => self::PACKAGES], ['symfony.advisories' => ResultState::Stale]);
        $sections = self::detail()->sections(self::instance($stale), [], Snapshots::NOW);

        self::assertSame(['Security advisories' => ['read ' . self::nb('1 h') . ' ago', null, null], 'abandoned' => ['read ' . self::nb('1 h') . ' ago', null, null]], self::ages($sections));
    }

    public function testDebugInProdIsABadBadge(): void
    {
        $badge = static function (array $symfony): array {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => $symfony + Snapshots::symfony(), 'eol.symfony' => Snapshots::cycles()]);

            return self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))['environment'][1];
        };

        self::assertSame(['Debug on {bad}'], $badge(['debug' => true]));
        self::assertSame(['Debug on'], $badge(['debug' => true, 'env' => 'dev']));
    }

    public function testAFailedRecipeCheckSaysWhyOnItsCardAndRaisesNoCheck(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['cards: version, environment, application, flex'], self::titles($sections), 'no notice');
        self::assertSame(
            ['Flex recipes', ['Not checked'], ['note' => Snapshots::FAILURE . ' / Runs composer recipes in the project directory: composer must be available to the web server. Setting stack.symfony.flex to false hides this card.']],
            self::cards($sections)['flex'],
        );
        self::assertSame([], $findings);
    }

    public function testACardSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $flex = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending, 'eol.symfony' => ResultState::Busy]);

        self::assertSame(['cards: version, environment, application', 'reading'], self::titles(self::detail()->sections(self::instance($flex), [], Snapshots::NOW)));
        self::assertSame(['cards: version, environment, application'], self::titles(self::detail()->sections(self::instance($flex), [], Snapshots::NOW, false)));

        $nothing = Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Pending, 'symfony.flex' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures'], ['reading', 'More figures']], self::describe(self::detail()->sections(self::instance($nothing), [], Snapshots::NOW)));
        self::assertSame([], self::detail()->sections(self::instance($nothing), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedValueSaysItsAgeOnItsCardUnlessItIsTheMainOne(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED], ['symfony.flex' => ResultState::Stale]);

        $sections = self::detail()->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['cards: version, environment, application, flex'], self::titles($sections), 'no notice');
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
                'symfony' => ['version' => [7], 'env' => null, 'debug' => 'maybe', 'bundles' => ['FrameworkBundle', 3, ['x']], 'php' => ['opcache' => 'perhaps', 'realpath_cache_size' => 'lots', 'realpath_cache_ttl' => []]],
                'symfony.flex' => ['up_to_date' => 'perhaps', 'outdated_recipes' => 'all'],
                'eol.symfony' => ['cycles' => [7]],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame(['cards: version, environment, application'], self::titles($empty), 'no card of recipes without a value');
        self::assertSame([
            DetailCard::VERSION => ['Version', [], ['Version' => '—']],
            'environment' => ['Environment', [], ['Environment' => '—']],
            'application' => ['Recommendations and bundles', [], ['OPcache' => '—', 'APCu' => '—', 'realpath_cache_size' => '—', 'realpath_cache_ttl' => '—', 'Bundles (0)' => []]],
        ], self::cards($empty));
        self::assertSame(['FrameworkBundle'], self::cards($odd)['application'][2]['Bundles (1)']);
        self::assertSame(['cards: version, environment, application'], self::titles($odd));
    }

    private static function detail(): SymfonyDetail
    {
        return new SymfonyDetail(new StackChecks([], false, new MockClock('@' . Snapshots::NOW)));
    }
}
