<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\BlockSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\View\Block;
use Jmonitor\JmonitorBundle\Dashboard\View\Tally;
use Jmonitor\JmonitorBundle\Dashboard\View\TallyFigure;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\ReadMode;
use Jmonitor\JmonitorBundle\Stack\Read\StackState;
use Jmonitor\JmonitorBundle\Stack\Reading\QueuesReading;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CollectorResult;
use Jmonitor\JmonitorBundle\Stack\Snapshot\ResultState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

final class QueuesBlocks implements BlockSourceInterface
{
    private const LABEL = 'Queues';
    private const TURN_OFF = 'Turn the count off with jmonitor.stack.symfony.messenger: false.';

    private readonly StackScreenParts $parts;

    /**
     * @param ContainerInterface $services gives StackReaderInterface under its class name
     */
    public function __construct(ContainerInterface $services, ClockInterface $clock)
    {
        $this->parts = new StackScreenParts($services, $clock);
    }

    public function blocks(ScreenRequest $request): array
    {
        $state = $this->parts->reader()->queues($request->fragment ? ReadMode::Fragment : ReadMode::Page);

        if ($state === null) {
            return [];
        }

        $blocks = $this->of($state);

        if ($blocks !== [] && StackScreenParts::followUp($state)) {
            $blocks[0] = $blocks[0]->withReading();
        }

        return $blocks;
    }

    /**
     * @return list<Block>
     */
    private function of(StackState $state): array
    {
        if ($state->error !== null) {
            return [self::failed($state->error)];
        }

        $instance = $state->component(Component::Symfony)?->instances[0] ?? null;
        $snapshot = $instance?->snapshot;
        $error = $instance->error ?? $snapshot->error ?? null;

        if ($error !== null) {
            return [self::failed($error)];
        }

        $result = $snapshot?->result('queues');

        if ($snapshot === null || $result === null || $result->state === ResultState::Pending || $result->state === ResultState::Busy) {
            return $state->cache === CacheState::OutOfOrder
                ? [self::notCounted('The queues need a working cache. Check the cache.app pool of the application.')]
                : [Block::tally(new Tally(self::LABEL, status: 'Counting…', definition: 'The messages waiting in each transport are being counted.'))->withReading()];
        }

        $now = $this->parts->now();

        if ($result->state === ResultState::Failed) {
            return [self::failed($result->error ?? 'no reason given', self::nextTry($result->expiresAt, $now))];
        }

        $reading = QueuesReading::of($snapshot);

        if ($reading->transports === []) {
            return [];
        }

        $figures = array_map(
            static fn(array $transport): TallyFigure => $transport['count'] === null
                ? new TallyFigure($transport['name'], hint: $transport['reason'])
                : new TallyFigure($transport['name'], Format::number($transport['count'])),
            $reading->transports,
        );

        return $result->state === ResultState::Stale && $result->error !== null
            ? [Block::tally(new Tally(self::LABEL, $figures, tag: 'stale', tone: 'warn', definition: self::age($result, $now) . 'Could not be counted again: ' . self::sentences($result->error, self::nextTry($result->expiresAt, $now))))]
            : [Block::tally(new Tally(self::LABEL, $figures, tag: 'now', definition: self::note($result, $now)))];
    }

    private static function failed(string $reason, ?string $nextTry = null): Block
    {
        return self::notCounted(self::sentences($reason, $nextTry) . ' ' . self::TURN_OFF);
    }

    private static function notCounted(string $definition): Block
    {
        return Block::tally(new Tally(self::LABEL, tag: 'Not counted', tone: 'warn', definition: $definition));
    }

    private static function note(CollectorResult $result, int $now): string
    {
        $note = 'Messages waiting in each transport';

        return ($result->collectedAt === null ? $note : $note . ', counted ' . Sections::unbroken(Format::ago($result->collectedAt, $now))) . '.';
    }

    private static function age(CollectorResult $result, int $now): string
    {
        return $result->collectedAt === null ? '' : 'Counted ' . Sections::unbroken(Format::ago($result->collectedAt, $now)) . '. ';
    }

    private static function sentences(string $reason, ?string $nextTry): string
    {
        $reason = rtrim($reason, '.') . '.';

        return $nextTry === null ? $reason : $reason . ' ' . ucfirst($nextTry) . '.';
    }

    private static function nextTry(?int $expiresAt, int $now): ?string
    {
        return $expiresAt === null ? null : 'next try ' . Sections::unbroken(Format::in($expiresAt, $now));
    }
}
