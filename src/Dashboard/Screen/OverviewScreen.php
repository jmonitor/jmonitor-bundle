<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Metric;
use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\Format;
use Jmonitor\JmonitorBundle\Dashboard\RecordedScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\ScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Space;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\Cards;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Status;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class OverviewScreen implements RecordedScreenInterface
{
    /**
     * The rows of the application in the order of the tabs: the screen each opens, the part of it that it stands for,
     * the types it adds up, and the checks written under it, those of its screen when null.
     *
     * @var list<array{string, ?string, list<string>, ?list<string>}>
     */
    private const ROWS = [
        ['requests', null, [Metric::REQUEST_DURATION], null],
        ['queries', null, [Metric::QUERY_DURATION], null],
        ['cache-http', 'cache', [Metric::CACHE_HIT, Metric::CACHE_MISS], ['cache.low_hit_rate']],
        ['cache-http', 'http', [Metric::HTTP_DURATION], ['http.failures', 'http.errors']],
        ['exceptions', null, [Metric::EXCEPTION_COUNT], null],
        ['users', null, [Metric::USER_DURATION], null],
        ['background', null, [Metric::MESSAGE_DURATION, Metric::TASK_DURATION, Metric::COMMAND_DURATION], null],
    ];

    /** the types read beside those of the checks, which tell whether the period is empty too */
    private const MORE = [
        Metric::REQUEST_DURATION,
        Metric::MESSAGE_DURATION,
        Metric::MESSAGE_SENT,
        Metric::TASK_DURATION,
        Metric::COMMAND_DURATION,
        Metric::EXCEPTION_COUNT,
        Metric::USER_DURATION,
        Metric::QUERY_DURATION,
        Metric::HTTP_DURATION,
        Metric::CACHE_HIT,
        Metric::CACHE_MISS,
    ];

    private const NO_COMPONENT = 'No component of the stack is read.';

    /** @var array<string, ScreenInterface> by id */
    private readonly array $screens;

    /**
     * @param iterable<ScreenInterface> $screens those of the application that have a row
     */
    public function __construct(
        private readonly ApplicationChecks $checks,
        iterable $screens,
        private readonly PackageVersions $versions,
        private readonly OverviewSettings $settings,
        private readonly ?StackGlanceInterface $stack = null,
    ) {
        $byId = [];
        foreach ($screens as $screen) {
            $byId[$screen->id()] = $screen;
        }
        $this->screens = $byId;
    }

    public function id(): string
    {
        return 'overview';
    }

    public function label(): string
    {
        return 'Overview';
    }

    public function heading(): string
    {
        return 'The components, the application, the versions and the settings';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function space(): Space
    {
        return Space::Overview;
    }

    public function read(ReaderInterface $reader, Period $period, int $now): OverviewRead
    {
        return new OverviewRead(
            $this->checks->raised($reader, $period, $now, self::MORE),
            self::MORE,
        );
    }

    public function stack(): ?StackGlance
    {
        return $this->stack?->glance();
    }

    /**
     * @param ?OverviewRead $read    null when the application could not be read: its card is left out
     * @param bool          $fetch   whether the releases may be asked for, beyond those in the cache
     * @param bool          $storage false when there is no connection to store the metrics in
     */
    public function view(?OverviewRead $read, ?StackGlance $stack, Period $period, bool $fetch = false, bool $storage = true): ScreenView
    {
        return new ScreenView(
            raised: $read?->raised,
            status: new Status($this->label()),
            server: $stack?->node,
            cards: new Cards(
                array_values(array_filter([
                    $stack === null ? null : self::components($stack),
                    $read === null ? null : $this->application($read, $period),
                ])),
                [
                    Card::ofVersions('versions', 'Versions', $this->versions->settings($fetch)),
                    Card::ofSettings('configuration', 'Configuration', $this->settings->settings($storage), 'config/packages/jmonitor.yaml', true),
                ],
            ),
        );
    }

    private static function components(StackGlance $stack): Card
    {
        $more = $stack->rows === [] && $stack->notice === null ? self::NO_COMPONENT : $stack->more;

        return Card::ofRows('components', 'Components', $stack->rows, 'read now', $stack->notice, $more);
    }

    private function application(OverviewRead $read, Period $period): Card
    {
        $rows = [];

        foreach (self::ROWS as [$id, $part, $types, $checks]) {
            $screen = $this->screens[$id] ?? null;
            $label = $screen?->isAvailable() === true ? self::rowLabel($screen, $part) : null;

            if ($screen === null || $label === null) {
                continue;
            }

            $messages = $this->checks->messages($read->raised, $id, $checks);
            $tones = array_map(static fn(CardMessage $message): string => $message->tone, $messages);

            $rows[] = new CardRow(
                'screen-' . ($part ?? $id),
                $label,
                \in_array('bad', $tones, true) ? 'bad' : (\in_array('warn', $tones, true) ? 'warn' : 'ok'),
                value: Format::number(array_sum(array_map($read->count(...), $types))),
                messages: $messages,
                path: $id,
                query: ['period' => $period->label()],
                anchor: $part,
            );
        }

        return Card::ofRows('application', 'Application', $rows, lcfirst(Format::period($period)));
    }

    /** the title of the part of the screen, null while that part is not available */
    private static function rowLabel(ScreenInterface $screen, ?string $part): ?string
    {
        if ($part === null) {
            return $screen->label();
        }

        foreach ($screen instanceof ComposedScreen ? $screen->sections() : [] as $section) {
            if ($section->id() === $part) {
                return $section->title();
            }
        }

        return null;
    }
}
