<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Reading;

use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Metric\SupportStatus;
use Jmonitor\JmonitorBundle\Stack\Reading\PackageAdvisory;
use Jmonitor\JmonitorBundle\Stack\Reading\SymfonyReading;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Snapshots;
use PHPUnit\Framework\TestCase;

final class SymfonyReadingTest extends TestCase
{
    public function testValuesOfACompleteSnapshot(): void
    {
        $reading = SymfonyReading::of(Snapshots::of(Component::Symfony, [
            'symfony' => Snapshots::symfony(),
            'symfony.flex' => ['up_to_date' => false, 'outdated_recipes' => ['symfony/framework-bundle', 'symfony/twig-bundle']],
            'eol.symfony' => Snapshots::cycles(),
        ]), self::today());

        self::assertSame('7.4.2', $reading->version);
        self::assertSame(SupportStatus::Active, $reading->support);
        self::assertSame('prod', $reading->environment);
        self::assertFalse($reading->debug);
        self::assertSame(['FrameworkBundle', 'TwigBundle', 'JmonitorBundle'], $reading->bundles);
        self::assertFalse($reading->recipesUpToDate);
        self::assertSame(['symfony/framework-bundle', 'symfony/twig-bundle'], $reading->outdatedRecipes);
    }

    public function testUpToDateRecipes(): void
    {
        $reading = SymfonyReading::of(Snapshots::of(Component::Symfony, [
            'symfony' => Snapshots::symfony(),
            'symfony.flex' => ['up_to_date' => true, 'outdated_recipes' => []],
        ]), self::today());

        self::assertTrue($reading->recipesUpToDate);
        self::assertSame([], $reading->outdatedRecipes);
        self::assertNull($reading->support, 'no release cycles read');
    }

    public function testRecipesAreUnknownUntilRead(): void
    {
        foreach ([ResultState::Pending, ResultState::Failed] as $state) {
            $reading = SymfonyReading::of(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.flex' => $state]), self::today());

            self::assertNull($reading->recipesUpToDate);
            self::assertSame([], $reading->outdatedRecipes);
        }

        self::assertNull(SymfonyReading::of(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()]), self::today())->recipesUpToDate, 'turned off');
    }

    public function testTheAdvisoriesComeTheMostSevereFirst(): void
    {
        $advisory = static fn(string $package, string $title, ?string $severity): array => ['package' => $package, 'version' => 'v1.2.3', 'title' => $title, 'cve' => 'CVE-2026-1001', 'link' => 'https://example.org/advisory', 'severity' => $severity];
        $reading = SymfonyReading::of(Snapshots::of(Component::Symfony, [
            'symfony' => Snapshots::symfony(),
            'symfony.advisories' => [
                'advisories' => [
                    $advisory('twig/twig', 'Not rated', null),
                    $advisory('twig/twig', 'Low', 'low'),
                    $advisory('symfony/routing', 'Medium', 'medium'),
                    $advisory('symfony/http-kernel', 'High, second', 'high'),
                    $advisory('symfony/http-kernel', 'High, first', 'high'),
                    $advisory('doctrine/dbal', 'High', 'high'),
                    $advisory('twig/twig', 'Critical', 'critical'),
                ],
                'abandoned' => ['swiftmailer/swiftmailer' => 'symfony/mailer', 'acme/left-alone' => null],
            ],
        ]), self::today());

        self::assertSame(
            ['Critical', 'High', 'High, first', 'High, second', 'Medium', 'Low', 'Not rated'],
            array_map(static fn(PackageAdvisory $advisory): string => $advisory->title, $reading->advisories),
        );
        self::assertSame([true, true, true, true, false, false, false], array_map(static fn(PackageAdvisory $advisory): bool => $advisory->isSevere(), $reading->advisories));
        self::assertSame(['twig/twig', 'v1.2.3', 'CVE-2026-1001', 'https://example.org/advisory', 'critical'], [$reading->advisories[0]->package, $reading->advisories[0]->version, $reading->advisories[0]->cve, $reading->advisories[0]->link, $reading->advisories[0]->severity]);
        self::assertSame(['acme/left-alone' => null, 'swiftmailer/swiftmailer' => 'symfony/mailer'], $reading->abandoned);
    }

    public function testThePackagesAreUnknownUntilRead(): void
    {
        foreach ([ResultState::Pending, ResultState::Failed] as $state) {
            $reading = SymfonyReading::of(Snapshots::of(Component::Symfony, ['symfony' => Snapshots::symfony()], ['symfony.advisories' => $state]), self::today());

            self::assertSame([], $reading->advisories);
            self::assertSame([], $reading->abandoned);
        }
    }

    public function testAnEmptySnapshotGivesNulls(): void
    {
        foreach ([new ComponentSnapshot(Component::Symfony, []), Snapshots::of(Component::Symfony, [], ['symfony' => ResultState::Failed])] as $snapshot) {
            $reading = SymfonyReading::of($snapshot, self::today());

            self::assertNull($reading->version);
            self::assertNull($reading->support);
            self::assertNull($reading->environment);
            self::assertNull($reading->debug);
            self::assertSame([], $reading->bundles);
            self::assertNull($reading->recipesUpToDate);
            self::assertSame([], $reading->outdatedRecipes);
            self::assertSame([], $reading->advisories);
            self::assertSame([], $reading->abandoned);
        }
    }

    public function testDataOfUnknownShapeGivesNullsWithoutWarning(): void
    {
        set_error_handler(static fn(int $level, string $message): never => throw new \ErrorException($message, 0, $level));

        try {
            $reading = SymfonyReading::of(Snapshots::of(Component::Symfony, [
                'symfony' => ['env' => [], 'debug' => 'maybe', 'version' => ['7.4'], 'bundles' => 'FrameworkBundle'],
                'symfony.flex' => ['up_to_date' => 'perhaps', 'outdated_recipes' => 'symfony/framework-bundle'],
                'symfony.advisories' => ['advisories' => ['twig/twig', ['package' => 'twig/twig'], ['title' => 'No package'], ['package' => ['twig'], 'title' => 'Odd']], 'abandoned' => [3 => 'x', 'acme/odd' => ['y']]],
                'eol.symfony' => ['cycles' => ['7.4' => 'soon']],
            ]), self::today());
        } finally {
            restore_error_handler();
        }

        self::assertNull($reading->version);
        self::assertNull($reading->support);
        self::assertNull($reading->environment);
        self::assertNull($reading->debug);
        self::assertSame([], $reading->bundles);
        self::assertNull($reading->recipesUpToDate);
        self::assertSame([], $reading->outdatedRecipes);
        self::assertSame([], $reading->advisories);
        self::assertSame(['acme/odd' => null], $reading->abandoned);
    }

    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . Snapshots::NOW);
    }
}
