<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\View\ComponentCard;
use Jmonitor\JmonitorBundle\Dashboard\View\Mark;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Collector\FailureKind;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ComponentState;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Screen\StackScreenParts;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ComponentSnapshot;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use PHPUnit\Framework\TestCase;

final class StackScreenPartsTest extends TestCase
{
    private const NOW = 1_780_000_000;

    public function testAFailureThatIsDueAsksForAnotherRead(): void
    {
        foreach ([ResultState::Stale, ResultState::Failed] as $shown) {
            self::assertTrue(StackScreenParts::followUp(self::state($shown, self::NOW - 1)), $shown->value);
            self::assertTrue(StackScreenParts::followUp(self::state($shown, self::NOW)), $shown->value);
        }
    }

    public function testAFailureStillKeptAsksForNothing(): void
    {
        foreach ([ResultState::Stale, ResultState::Failed] as $shown) {
            self::assertFalse(StackScreenParts::followUp(self::state($shown, self::NOW + 1)), $shown->value);
        }
    }

    public function testWithoutAWorkingCacheADueFailureAsksForNothing(): void
    {
        foreach ([CacheState::Cold, CacheState::OutOfOrder] as $cache) {
            self::assertFalse(StackScreenParts::followUp(self::state(ResultState::Stale, self::NOW - 1, $cache)), $cache->value);
        }
    }

    public function testTheToneOfAnInstanceIsItsWorstCriticalOrWarningCheckWithItsHeadline(): void
    {
        $card = new ComponentCard('component-redis', 'Redis', new Mark('ok', 'Healthy'));
        $info = new Finding('redis.persistence', Component::Redis, null, Severity::Info, 'No persistence', '');
        $warning = new Finding('redis.memory', Component::Redis, null, Severity::Warning, 'Memory is 91 % used', '');
        $later = new Finding('redis.evictions', Component::Redis, null, Severity::Warning, 'Keys are evicted', '');
        $critical = Finding::failure('redis.failed', Component::Redis, null, Severity::Critical, 'Redis does not answer', 'Connection refused', '');

        self::assertSame(['ok', null, false], StackScreenParts::tone(Component::Redis, $card, [$info]));
        self::assertSame(['warn', 'Memory is 91 % used', true], StackScreenParts::tone(Component::Redis, $card, [$info, $warning, $later]));
        self::assertSame(['bad', 'Redis does not answer', true], StackScreenParts::tone(Component::Redis, $card, [$warning, $critical]), 'the headline, without the technical cause');
    }

    public function testTheInformativeChecksSayTheirHeadlineOrHowManyTheyAre(): void
    {
        $finding = static fn(string $id, ?string $instance, Severity $severity, string $headline): Finding => new Finding($id, Component::Redis, $instance, $severity, $headline, '');
        $evictions = $finding('redis.evictions', 'cache', Severity::Info, '3 keys were evicted');
        $warning = $finding('redis.memory', 'cache', Severity::Warning, 'Memory is 91 % used');

        self::assertNull(StackScreenParts::infos([]));
        self::assertNull(StackScreenParts::infos([$warning]));
        self::assertSame('3 keys were evicted', StackScreenParts::infos([$warning, $evictions]));
        self::assertSame('3 keys were evicted', StackScreenParts::infos([$evictions, $finding('redis.evictions', 'queue', Severity::Info, '5 keys were evicted')]), 'one check on two servers counts once');
        self::assertSame('2 info checks', StackScreenParts::infos([$evictions, $finding('redis.hit_rate', 'cache', Severity::Info, 'The hit rate is 19 %')]));
    }

    public function testWithoutSuchACheckTheToneIsTheVerdictOfTheCard(): void
    {
        foreach ([['ok', 'ok'], ['warn', 'warn'], ['bad', 'bad'], ['unknown', 'unknown'], ['info', 'unknown']] as [$mark, $tone]) {
            self::assertSame([$tone, null, false], StackScreenParts::tone(Component::Redis, new ComponentCard('component-redis', 'Redis', new Mark($mark, 'Word')), []), $mark);
        }

        self::assertSame(
            ['unknown', 'Redis could not be read', false],
            StackScreenParts::tone(Component::Redis, new ComponentCard('component-redis', 'Redis', new Mark('unknown', 'Unknown'), reason: 'Connection refused'), []),
        );
        self::assertSame(
            ['unknown', 'The status of Redis could not be read', false],
            StackScreenParts::tone(Component::Redis, new ComponentCard('component-redis', 'Redis · cache', new Mark('unknown', 'Unknown'), reason: 'HTTP 404'), [
                Finding::failure('redis.failed', Component::Redis, 'cache', Severity::Info, 'The status of Redis could not be read', 'HTTP 404', ''),
            ]),
            'the headline of the informative check of its failure',
        );
    }

    private static function state(ResultState $shown, int $expiresAt, CacheState $cache = CacheState::Working): StackState
    {
        $data = $shown === ResultState::Stale ? ['Uptime' => 5] : [];
        $result = new CollectorResult('mysql', $data, $shown, 'Access denied', $data === [] ? null : self::NOW - 30, null, $expiresAt, FailureKind::Unreachable);
        $instance = new InstanceState('a', 'shop', null, new ComponentSnapshot(Component::Mysql, ['mysql' => $result]));

        return new StackState(null, self::NOW, $cache, [new ComponentState(Component::Mysql, [$instance], 0)], []);
    }
}
