<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\DetailCard;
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
            DetailCard::VERSION => ['Symfony version', ['Security fixes only {warn}'], ['Version' => '6.4.20']],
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

    public function testDebugInProdIsABadBadge(): void
    {
        $badge = static function (array $symfony): array {
            $snapshot = Snapshots::of(Component::Symfony, ['symfony' => $symfony + Snapshots::symfony(), 'eol.symfony' => Snapshots::cycles()]);

            return self::cards(self::detail()->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW))['environment'][1];
        };

        self::assertSame(['Debug on {bad}'], $badge(['debug' => true]));
        self::assertSame(['Debug on'], $badge(['debug' => true, 'env' => 'dev']));
    }

    public function testAFailedRecipeCheckIsNotCheckedAndLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $sections = self::detail()->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['cards: version, environment, application, flex'], self::titles($sections), 'no notice');
        self::assertSame(['Flex recipes', ['Not checked'], []], self::cards($sections)['flex']);
        self::assertSame(
            [['symfony.flex.failed', 'Info', 'The Flex recipes could not be checked', Snapshots::FAILURE]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $findings),
        );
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
            DetailCard::VERSION => ['Symfony version', [], ['Version' => '—']],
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
