<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\CardMessage;
use Jmonitor\JmonitorBundle\Dashboard\View\CardRow;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Dashboard\View\Vital;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\ReadMode;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

/**
 * The overview of the stack read without any slow collector, remembered at each read for the badge of the navigation.
 */
final class OverviewGlance implements StackGlanceInterface
{
    private readonly StackScreenParts $parts;

    /**
     * @param ContainerInterface $services gives StackReaderInterface, StackChecks and StackSummary under their class names
     */
    public function __construct(
        ContainerInterface $services,
        private readonly CardBuilder $cards,
        ClockInterface $clock,
    ) {
        $this->parts = new StackScreenParts($services, $clock);
    }

    public function glance(): StackGlance
    {
        $state = $this->parts->reader()->overview(ReadMode::Page);

        if ($state->error !== null) {
            return new StackGlance(notice: StackScreenParts::engineFailure($state->error), node: $state->node);
        }

        $health = $this->parts->health($state);
        $this->parts->summary()->remember($state, $health);

        if ($state->components === []) {
            return new StackGlance(node: $state->node);
        }

        $working = $state->cache !== CacheState::OutOfOrder;
        $rows = [];

        foreach ($state->components as $component) {
            foreach ($component->instances as $instance) {
                if (StackScreenParts::tells($instance)) {
                    $rows[] = $this->row($component->component, $instance, $health, $working);
                }
            }
        }

        return new StackGlance(
            $rows,
            $working ? null : StackScreenParts::cacheOutOfOrder(),
            StackScreenParts::more($state, true),
            $state->node,
        );
    }

    /**
     * Under its name, the critical and warning points of the instance; without any, why it could not be read, or that
     * it is being read. Its dot takes the tone of its worst point, the verdict without one.
     */
    private function row(Component $component, InstanceState $instance, StackHealth $health, bool $working): CardRow
    {
        $card = $this->cards->card($component, $instance, $health, StackScreenParts::path($component), $working);
        $messages = [];

        foreach ($health->of($component, $instance->id) as $finding) {
            if ($finding->severity !== Severity::Info) {
                $messages[] = new CardMessage($finding->headline, $finding->severity === Severity::Critical ? 'bad' : 'warn');
            }
        }

        if ($messages === [] && $card->reason !== null) {
            $messages[] = new CardMessage($card->reason, 'unknown');
        } elseif ($messages === [] && $card->reading) {
            $messages[] = new CardMessage(Vital::READING, 'unknown');
        }

        $tones = array_map(static fn(CardMessage $message): string => $message->tone, $messages);

        return new CardRow(
            'component-' . $card->id,
            $component->label(),
            match (true) {
                \in_array('bad', $tones, true) => 'bad',
                \in_array('warn', $tones, true) => 'warn',
                $card->mark->tone === 'info' => 'unknown',
                default => $card->mark->tone,
            },
            $instance->id,
            self::version($component, $card->version),
            $messages,
            $card->path,
            $card->query,
        );
    }

    /** Such as "8.4.3" for "MySQL 8.4.3" on the row of MySQL; another product keeps its name, such as "MariaDB 11.4.2". */
    private static function version(Component $component, ?string $version): ?string
    {
        $prefix = $component->label() . ' ';

        return $version !== null && str_starts_with($version, $prefix) ? substr($version, \strlen($prefix)) : $version;
    }
}
