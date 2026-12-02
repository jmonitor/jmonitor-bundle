<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\SymfonyDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class SymfonyDetailTest extends TestCase
{
    use DescribesSections;

    private const OUTDATED = ['up_to_date' => false, 'outdated_recipes' => ['doctrine/doctrine-bundle', 'symfony/framework-bundle']];

    public function testSymfonyShowsItsApplicationItsBundlesAndItsOutdatedRecipes(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, [
            'symfony' => ['version' => '6.4.20'] + Snapshots::symfony(),
            'symfony.flex' => self::OUTDATED,
            'eol.symfony' => Snapshots::cycles(),
        ]);

        $findings = self::findings($snapshot);
        $blocks = (new SymfonyDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame([
            ['box', 'Application', ['Environment' => 'prod', 'Debug' => 'off']],
            ['names', 'Bundles', ['FrameworkBundle', 'TwigBundle', 'JmonitorBundle']],
            ['box', 'Flex', ['Flex recipes' => self::nb('2 outdated') . ' [Info]']],
            ['names', 'Outdated recipes', ['doctrine/doctrine-bundle', 'symfony/framework-bundle']],
        ], self::describe($blocks));
        self::assertContains('symfony.security_only', array_map(static fn(Finding $finding): string => $finding->id, $findings), 'the version and its support are left to the head of the page and to its check');
        self::assertSame([[], [], []], [self::shares($blocks), self::settings($blocks), self::ages($blocks)]);
    }

    public function testRecipesUpToDateAreAFigureWithoutAListOfNames(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => ['up_to_date' => true, 'outdated_recipes' => []]]);

        $blocks = (new SymfonyDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW);

        self::assertSame(['Application', 'Bundles', 'Flex'], self::titles($blocks));
        self::assertSame(['box', 'Flex', ['Flex recipes' => self::nb('up to date')]], self::describe($blocks)[2]);
    }

    public function testWithoutTheRecipeCheckThereIsNoFlexBox(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]);

        self::assertSame(['Application', 'Bundles'], self::titles((new SymfonyDetail())->sections(self::instance($snapshot), [], Snapshots::NOW)));
    }

    public function testDebugInProdIsMarked(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => ['debug' => true] + Snapshots::symfony(), 'eol.symfony' => Snapshots::cycles()]);

        $described = self::describe((new SymfonyDetail())->sections(self::instance($snapshot), self::findings($snapshot), Snapshots::NOW));

        self::assertSame(['Environment' => 'prod', 'Debug' => 'on [Critical]'], $described[0][2]);
    }

    public function testAFailedRecipeCheckLeavesItsReasonToItsCheck(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Failed]);
        $findings = self::findings($snapshot);

        $blocks = (new SymfonyDetail())->sections(self::instance($snapshot), $findings, Snapshots::NOW);

        self::assertSame(['Application', 'Bundles'], self::titles($blocks), 'neither box nor notice');
        self::assertSame(
            [['symfony.flex.failed', 'Info', 'The Flex recipes could not be checked', Snapshots::FAILURE]],
            array_map(static fn(Finding $finding): array => [$finding->id, $finding->severity->label(), $finding->headline, $finding->cause], $findings),
        );
    }

    public function testABoxSaysReadingWhileItsCollectorWasNeverRead(): void
    {
        $flex = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => ResultState::Pending, 'eol.symfony' => ResultState::Busy]);

        self::assertSame(['Application', 'Bundles', 'reading'], self::titles((new SymfonyDetail())->sections(self::instance($flex), [], Snapshots::NOW)));
        self::assertSame(['Application', 'Bundles'], self::titles((new SymfonyDetail())->sections(self::instance($flex), [], Snapshots::NOW, false)));

        $nothing = Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Pending, 'symfony.flex' => ResultState::Pending]);

        self::assertSame([['reading', 'More figures'], ['reading', 'More figures']], self::describe((new SymfonyDetail())->sections(self::instance($nothing), [], Snapshots::NOW)));
        self::assertSame([], (new SymfonyDetail())->sections(self::instance($nothing), [], Snapshots::NOW, false));
    }

    public function testAnOutdatedValueSaysItsAgeOnEachOfItsBoxesUnlessItIsTheMainOne(): void
    {
        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED], ['symfony.flex' => ResultState::Stale]);

        $blocks = (new SymfonyDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);
        $age = ['read ' . self::nb('1 h') . ' ago', null, null];

        self::assertSame(['Application', 'Bundles', 'Flex', 'Outdated recipes'], self::titles($blocks), 'no notice');
        self::assertSame(['Flex' => $age, 'Outdated recipes' => $age], self::ages($blocks));

        $snapshot = Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony(), 'symfony.flex' => self::OUTDATED], ['symfony' => ResultState::Stale]);

        $blocks = (new SymfonyDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        self::assertSame(['Application', 'Bundles', 'Flex', 'Outdated recipes'], self::titles($blocks));
        self::assertSame([], self::ages($blocks), 'the head of the page says the age of the main value');
    }

    public function testAFailedRenewalSaysWhyAndWhenItIsRetriedOnTheAgeOfItsBoxes(): void
    {
        $snapshot = new ComponentSnapshot(Component::Symfony, [
            'symfony' => new CollectorResult('symfony', Snapshots::symfony(), ResultState::Fresh, collectedAt: Snapshots::NOW, expiresAt: Snapshots::NOW + 60),
            'symfony.flex' => new CollectorResult('symfony.flex', self::OUTDATED, ResultState::Stale, 'composer is not installed', Snapshots::NOW - 86_400, expiresAt: Snapshots::NOW + 3 * 3_600),
        ]);

        $blocks = (new SymfonyDetail())->sections(self::instance($snapshot), [], Snapshots::NOW);

        $age = ['read ' . self::nb('1 d') . ' ago', 'warn', 'Could not be read again: composer is not installed (next try in ' . self::nb('3 h') . ')'];

        self::assertSame(['Application', 'Bundles', 'Flex', 'Outdated recipes'], self::titles($blocks));
        self::assertSame(['Flex' => $age, 'Outdated recipes' => $age], self::ages($blocks));
        self::assertSame(['box', 'Flex', ['Flex recipes' => self::nb('2 outdated')]], self::describe($blocks)[2], 'the last values read stay');
    }

    public function testAnEmptySnapshotRendersWithoutWarning(): void
    {
        [$empty, $odd] = self::withoutWarnings(static fn(): array => [
            (new SymfonyDetail())->sections(self::instance(Snapshots::of(Component::Symfony, ['symfony' => [], 'symfony.flex' => []])), [], Snapshots::NOW),
            (new SymfonyDetail())->sections(self::instance(Snapshots::of(Component::Symfony, [
                'symfony' => ['version' => [7], 'env' => null, 'debug' => 'maybe', 'bundles' => ['FrameworkBundle', 3, ['x']]],
                'symfony.flex' => ['up_to_date' => 'perhaps', 'outdated_recipes' => 'all'],
                'eol.symfony' => ['cycles' => [7]],
            ])), [], Snapshots::NOW),
        ]);

        self::assertSame([
            ['box', 'Application', ['Environment' => '—', 'Debug' => '—']],
            ['box', 'Flex', ['Flex recipes' => '—']],
        ], self::describe($empty), 'neither a list of bundles nor one of recipes without a name');
        self::assertSame([
            ['box', 'Application', ['Environment' => '—', 'Debug' => '—']],
            ['names', 'Bundles', ['FrameworkBundle']],
            ['box', 'Flex', ['Flex recipes' => '—']],
        ], self::describe($odd));
    }
}
