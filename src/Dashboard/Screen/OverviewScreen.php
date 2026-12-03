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
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;

final class OverviewScreen implements RecordedScreenInterface
{
    /**
     * The rows of the application in the order of the tabs: the screen each opens and the types it adds up.
     *
     * @var array<string, list<string>>
     */
    private const ROWS = [
        'requests' => [Metric::REQUEST_DURATION],
        'queries' => [Metric::QUERY_DURATION],
        'cache' => [Metric::CACHE_HIT, Metric::CACHE_MISS],
        'http' => [Metric::HTTP_DURATION],
        'exceptions' => [Metric::EXCEPTION_COUNT],
        'users' => [Metric::USER_DURATION],
        'background' => [Metric::MESSAGE_DURATION, Metric::TASK_DURATION, Metric::COMMAND_DURATION],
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

        foreach (self::ROWS as $id => $types) {
            $screen = $this->screens[$id] ?? null;

            if ($screen === null || !$screen->isAvailable()) {
                continue;
            }

            $messages = $this->checks->messages($read->raised, $id);
            $tones = array_map(static fn(CardMessage $message): string => $message->tone, $messages);

            $rows[] = new CardRow(
                'screen-' . $id,
                $screen->label(),
                \in_array('bad', $tones, true) ? 'bad' : (\in_array('warn', $tones, true) ? 'warn' : 'ok'),
                value: Format::number(array_sum(array_map($read->count(...), $types))),
                messages: $messages,
                path: $id,
                query: ['period' => $period->label()],
            );
        }

        return Card::ofRows('application', 'Application', $rows, lcfirst(Format::period($period)));
    }
}
