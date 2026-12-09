<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Collector;

use Jmonitor\JmonitorBundle\Stack\Collector\AdvisoriesCollector;
use Jmonitor\JmonitorBundle\Stack\Collector\MissingPrerequisiteException;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeInstalledPackages;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakePackagistAdvisories;
use Jmonitor\JmonitorBundle\Tests\Stack\Fixtures\Collector\FakeProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdvisoriesCollectorTest extends TestCase
{
    private const AUDIT = ['composer', 'audit', '--no-dev', '--no-plugins', '--format=json'];

    private const INSTALLED = ['symfony/http-kernel' => 'v7.4.2', 'twig/twig' => 'v3.31.0'];

    private const KERNEL = [
        'advisoryId' => 'PKSA-1',
        'packageName' => 'symfony/http-kernel',
        'affectedVersions' => '>=7.4.0,<7.4.3|>=8.0.0,<8.0.3',
        'title' => 'CVE-2026-1001: Profiler left open',
        'cve' => 'CVE-2026-1001',
        'link' => 'https://symfony.com/cve-2026-1001',
        'severity' => 'high',
    ];

    private const TWIG = [
        'advisoryId' => 'PKSA-2',
        'packageName' => 'twig/twig',
        'affectedVersions' => '>=3.0.0,<3.31.1',
        'title' => 'Sandbox bypass',
        'cve' => null,
        'link' => 'https://symfony.com/blog/twig-sandbox',
        'severity' => null,
    ];

    public function testComposerAuditsTheProjectWithoutItsDevelopmentPackages(): void
    {
        $runner = (new FakeProcessRunner())->answer(self::AUDIT, self::report(['symfony/http-kernel' => [self::KERNEL], 'twig/twig' => [self::TWIG]]), 1, 'Composer could not detect the root package version');
        $packagist = new FakePackagistAdvisories([]);
        $collector = new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), $packagist);

        self::assertSame('symfony.advisories', $collector->getName());
        self::assertSame(
            [
                'advisories' => [
                    ['package' => 'symfony/http-kernel', 'version' => 'v7.4.2', 'id' => 'PKSA-1', 'title' => 'CVE-2026-1001: Profiler left open', 'cve' => 'CVE-2026-1001', 'link' => 'https://symfony.com/cve-2026-1001', 'severity' => 'high'],
                    ['package' => 'twig/twig', 'version' => 'v3.31.0', 'id' => 'PKSA-2', 'title' => 'Sandbox bypass', 'cve' => null, 'link' => 'https://symfony.com/blog/twig-sandbox', 'severity' => null],
                ],
                'abandoned' => [],
            ],
            $collector->collect(),
        );
        self::assertSame([['command' => self::AUDIT, 'working_directory' => '/srv/app', 'timeout' => 10, 'env' => []]], $runner->calls);
        self::assertSame([], $packagist->calls, 'packagist.org is not asked when Composer answers');
    }

    public function testComposerNamesTheAbandonedPackagesAndWhatReplacesThem(): void
    {
        $runner = (new FakeProcessRunner())->answer(self::AUDIT, self::report([], ['swiftmailer/swiftmailer' => 'symfony/mailer', 'acme/left-alone' => null, 'acme/no-name' => '']), 2);

        self::assertSame(
            ['advisories' => [], 'abandoned' => ['swiftmailer/swiftmailer' => 'symfony/mailer', 'acme/left-alone' => null, 'acme/no-name' => null]],
            (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), new FakePackagistAdvisories([])))->collect(),
        );
    }

    public function testComposerTrustsItsOwnFilterOfTheVersions(): void
    {
        $runner = (new FakeProcessRunner())->answer(self::AUDIT, self::report(['acme/not-listed' => [['title' => 'Something', 'affectedVersions' => '<1.0']]]), 1);

        self::assertSame(
            [['package' => 'acme/not-listed', 'version' => null, 'id' => null, 'title' => 'Something', 'cve' => null, 'link' => null, 'severity' => null]],
            (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), new FakePackagistAdvisories([])))->collect()['advisories'],
        );
    }

    /**
     * @return iterable<string, array{FakeProcessRunner}>
     */
    public static function composerThatDoesNotAnswer(): iterable
    {
        yield 'composer is not installed' => [(new FakeProcessRunner())->fail(null, new MissingPrerequisiteException('"composer" cannot be started: not found'))];
        yield 'composer cannot be run' => [(new FakeProcessRunner())->answer(null, '', 127, 'sh: composer: not found')];
        yield 'composer runs too long' => [(new FakeProcessRunner())->answer(null, '', null, '', true)];
        yield 'an older Composer without the command' => [(new FakeProcessRunner())->answer(null, '', 1, 'Command "audit" is not defined.')];
        yield 'no composer.json' => [(new FakeProcessRunner())->answer(null, 'Composer could not find a composer.json file in /srv/app', 1)];
        yield 'a report without advisories' => [(new FakeProcessRunner())->answer(null, '{"abandoned": []}', 0)];
        yield 'a report of a repository that could not be reached' => [(new FakeProcessRunner())->answer(null, '{"advisories": [], "unreachable-repositories": ["curl error 6 while downloading https://repo.packagist.org/packages.json"], "abandoned": []}', 0)];
    }

    #[DataProvider('composerThatDoesNotAnswer')]
    public function testPackagistIsAskedWhenComposerDoesNotAnswer(FakeProcessRunner $runner): void
    {
        $packagist = new FakePackagistAdvisories(['symfony/http-kernel' => [self::KERNEL], 'twig/twig' => [self::TWIG]]);

        $collected = (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), $packagist))->collect();

        self::assertSame(['symfony/http-kernel', 'twig/twig'], array_column($collected['advisories'], 'package'));
        self::assertSame(['v7.4.2', 'v3.31.0'], array_column($collected['advisories'], 'version'));
        self::assertSame([], $collected['abandoned'], 'packagist.org does not tell the abandoned packages');
        self::assertSame([['symfony/http-kernel', 'twig/twig']], $packagist->calls);
    }

    /**
     * @return iterable<string, array{string, mixed, bool}>
     */
    public static function affectedVersions(): iterable
    {
        yield 'just below the fix' => ['v7.4.2', '>=7.4.0,<7.4.3', true];
        yield 'the fix' => ['v7.4.3', '>=7.4.0,<7.4.3', false];
        yield 'the first version affected' => ['7.4.0', '>=7.4.0,<7.4.3', true];
        yield 'before the first version affected' => ['7.3.9', '>=7.4.0,<7.4.3', false];
        yield 'the second of two ranges' => ['v8.0.2', '>=7.4.0,<7.4.3|>=8.0.0,<8.0.3', true];
        yield 'between two ranges' => ['v7.4.3', '>=7.4.0,<7.4.3|>=8.0.0,<8.0.3', false];
        yield 'a branch' => ['dev-main', '>=7.4.0,<7.4.3', false];
        yield 'a version that cannot be read' => ['not a version', '>=7.4.0,<7.4.3', false];
        yield 'a range that cannot be read' => ['v7.4.2', 'below 7.4.3', false];
        yield 'no range' => ['v7.4.2', null, false];
    }

    #[DataProvider('affectedVersions')]
    public function testOfPackagistOnlyTheAdvisoriesOfTheInstalledVersionAreKept(string $installed, mixed $affected, bool $kept): void
    {
        $packagist = new FakePackagistAdvisories(['symfony/http-kernel' => [['affectedVersions' => $affected] + self::KERNEL]]);
        $collector = new AdvisoriesCollector(self::withoutComposer(), '/srv/app', new FakeInstalledPackages(['symfony/http-kernel' => $installed]), $packagist);

        self::assertCount($kept ? 1 : 0, $collector->collect()['advisories']);
    }

    public function testOfPackagistAPackageInstalledFromABranchIsJudgedOnTheVersionsItStandsFor(): void
    {
        $packagist = new FakePackagistAdvisories(['symfony/http-kernel' => [['affectedVersions' => '>=7.0,<8.0'] + self::KERNEL]]);
        $collect = static fn(array $aliases): array => (new AdvisoriesCollector(
            self::withoutComposer(),
            '/srv/app',
            new FakeInstalledPackages(['symfony/http-kernel' => 'dev-fix'], $aliases),
            $packagist,
        ))->collect()['advisories'];

        self::assertSame(['dev-fix'], array_column($collect(['symfony/http-kernel' => ['8.0.x-dev', '7.4.x-dev']]), 'version'), 'the version shown stays the one installed');
        self::assertSame([], $collect(['symfony/http-kernel' => ['8.0.x-dev']]));
        self::assertSame([], $collect(['symfony/http-kernel' => ['not a version']]));
        self::assertSame([], $collect(['twig/twig' => ['7.4.x-dev']]), 'the aliases of another package');
        self::assertSame([], $collect([]));
    }

    public function testAReportOfARepositoryThatCouldNotBeReachedSaysSoWhenPackagistDoesNotAnswerEither(): void
    {
        $runner = (new FakeProcessRunner())->answer(null, '{"advisories": [], "unreachable-repositories": ["curl error 6 while downloading https://repo.packagist.org/packages.json"]}', 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('composer audit could not reach a repository: curl error 6 while downloading https://repo.packagist.org/packages.json; then Failed to fetch');

        (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), new FakePackagistAdvisories()))->collect();
    }

    public function testAReportThatReachedEveryRepositoryIsKept(): void
    {
        $runner = (new FakeProcessRunner())->answer(null, '{"advisories": [], "unreachable-repositories": [], "abandoned": []}', 0);
        $packagist = new FakePackagistAdvisories(['symfony/http-kernel' => [self::KERNEL]]);

        self::assertSame(['advisories' => [], 'abandoned' => []], (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), $packagist))->collect());
        self::assertSame([], $packagist->calls);
    }

    public function testAPackageThatIsNotInstalledHasNoAdvisory(): void
    {
        $packagist = new FakePackagistAdvisories(['symfony/http-kernel' => [self::KERNEL], 'acme/elsewhere' => [['title' => 'Something', 'affectedVersions' => '*']]]);
        $collector = new AdvisoriesCollector(self::withoutComposer(), '/srv/app', new FakeInstalledPackages(self::INSTALLED), $packagist);

        self::assertSame(['symfony/http-kernel'], array_column($collector->collect()['advisories'], 'package'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?array{id: ?string, title: string, cve: ?string, link: ?string, severity: ?string}}>
     */
    public static function advisories(): iterable
    {
        $kept = ['id' => 'PKSA-1', 'title' => 'CVE-2026-1001: Profiler left open', 'cve' => 'CVE-2026-1001', 'link' => 'https://symfony.com/cve-2026-1001', 'severity' => 'high'];

        yield 'as published' => [[], $kept];
        yield 'a title with spaces around' => [['title' => "  Profiler left open\n"], ['title' => 'Profiler left open'] + $kept];
        yield 'an identifier that is not one' => [['advisoryId' => 'PKSA <1>'], ['id' => null] + $kept];
        yield 'no identifier' => [['advisoryId' => null], ['id' => null] + $kept];
        yield 'no title' => [['title' => null], null];
        yield 'an empty title' => [['title' => ' '], null];
        yield 'a link that is not https' => [['link' => 'javascript:alert(1)'], ['link' => null] + $kept];
        yield 'a link over http' => [['link' => 'http://symfony.com/cve-2026-1001'], ['link' => null] + $kept];
        yield 'no link' => [['link' => null], ['link' => null] + $kept];
        yield 'an identifier that is not a CVE' => [['cve' => '<b>CVE</b>'], ['cve' => null] + $kept];
        yield 'a severity in capitals' => [['severity' => 'CRITICAL'], ['severity' => 'critical'] + $kept];
        yield 'an unknown severity' => [['severity' => 'severe'], ['severity' => null] + $kept];
        yield 'a severity that is not a word' => [['severity' => 9.8], ['severity' => null] + $kept];
    }

    /**
     * @param array<string, mixed>                                                 $changed
     * @param ?array{id: ?string, title: string, cve: ?string, link: ?string, severity: ?string} $expected
     */
    #[DataProvider('advisories')]
    public function testWhatAnAdvisoryCarriesIsFiltered(array $changed, ?array $expected): void
    {
        $byPackage = ['symfony/http-kernel' => [$changed + self::KERNEL, 'not an advisory'], 7 => [self::TWIG], 'twig/twig' => 'none'];
        $expected = $expected === null ? [] : [['package' => 'symfony/http-kernel', 'version' => 'v7.4.2'] + $expected];

        foreach ([(new FakeProcessRunner())->answer(self::AUDIT, self::report($byPackage), 1), self::withoutComposer()] as $runner) {
            $collected = (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), new FakePackagistAdvisories($byPackage)))->collect();

            self::assertEquals($expected, $collected['advisories']);
        }
    }

    public function testWithoutComposerNorPackagistBothReasonsAreTold(): void
    {
        $runner = (new FakeProcessRunner())->answer(null, '', 1, "The HOME or COMPOSER_HOME environment variable must be set for composer to run correctly\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('composer audit failed (exit code: 1): The HOME or COMPOSER_HOME environment variable must be set for composer to run correctly; then Failed to fetch "https://packagist.org/api/security-advisories/": Connection refused');

        (new AdvisoriesCollector($runner, '/srv/app', new FakeInstalledPackages(self::INSTALLED), new FakePackagistAdvisories()))->collect();
    }

    private static function withoutComposer(): FakeProcessRunner
    {
        return (new FakeProcessRunner())->fail(null, new MissingPrerequisiteException('"composer" cannot be started: not found'));
    }

    /**
     * @param array<mixed> $advisories
     * @param array<mixed> $abandoned
     */
    private static function report(array $advisories, array $abandoned = []): string
    {
        return json_encode(['advisories' => $advisories, 'abandoned' => $abandoned], \JSON_THROW_ON_ERROR);
    }
}
