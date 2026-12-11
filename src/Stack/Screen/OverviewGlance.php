<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen;

use Jmonitor\JmonitorBundle\Dashboard\ScreenRequest;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Alert;
use Jmonitor\JmonitorBundle\Dashboard\View\ComponentPill;
use Jmonitor\JmonitorBundle\Dashboard\View\ServerCard;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Stack\Check\Severity;
use Jmonitor\JmonitorBundle\Stack\Check\StackHealth;
use Jmonitor\JmonitorBundle\Stack\Component;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Read\ReadMode;
use Jmonitor\JmonitorBundle\Stack\Reading\ServerReading;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\Sections;
use Jmonitor\JmonitorBundle\Stack\Screen\Detail\ServerDetail;
use Jmonitor\JmonitorBundle\Stack\Snapshot\CacheState;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

/**
 * The stack as the page shows it above the application: the card of the server and one pill per other component.
 */
final class OverviewGlance implements StackGlanceInterface
{
    private const RANKS = ['ok' => 0, 'unknown' => 1, 'warn' => 2, 'bad' => 3];
    private const LABELS = ['CPU', 'Memory', 'Disk'];

    private readonly StackScreenParts $parts;

    /**
     * @param ContainerInterface $services gives StackReaderInterface and StackChecks under their class names
     */
    public function __construct(
        ContainerInterface $services,
        private readonly CardBuilder $cards,
        private readonly ClockInterface $clock,
    ) {
        $this->parts = new StackScreenParts($services, $clock);
    }

    public function glance(bool $refresh = false): StackGlance
    {
        $state = $this->parts->reader()->overview($refresh ? ReadMode::Fragment : ReadMode::Page);

        if ($state->error !== null) {
            return new StackGlance(notice: StackScreenParts::engineFailure($state->error), node: $state->node);
        }

        $health = $this->parts->health($state);
        $working = $state->cache !== CacheState::OutOfOrder;
        $server = null;
        $pills = [];
        $readAt = [];

        foreach ($state->components as $component) {
            $instances = array_values(array_filter($component->instances, StackScreenParts::tells(...)));

            if ($instances === []) {
                continue;
            }

            if ($component->component === Component::System) {
                $server = $this->server($instances[0], $health, $working);
            } else {
                [$pills[], $readAt[]] = $this->pill($component->component, $instances, $health, $working);
            }
        }

        $read = max([0, ...$readAt]);

        return new StackGlance(
            $server,
            $pills,
            $working ? null : StackScreenParts::cacheOutOfOrder(),
            StackScreenParts::more($state, true),
            $state->node,
            StackScreenParts::notDetected($state),
            StackScreenParts::followUp($state),
            $read === 0 ? null : Sections::read($read, $this->clock->now()->getTimestamp()),
            self::alerts($health),
        );
    }

    /**
     * @return list<Alert> one per check of a component, leading to the first instance it was found on
     */
    private static function alerts(StackHealth $health): array
    {
        $alerts = [];

        foreach ($health->findings as $finding) {
            $key = $finding->component->value . ' ' . $finding->id;

            if ($finding->severity === Severity::Info || isset($alerts[$key])) {
                continue;
            }

            $alerts[$key] = new Alert(
                $finding->id,
                $finding->severity === Severity::Critical ? 'bad' : 'warn',
                $finding->headline,
                $finding->component->label(),
                StackScreenParts::path($finding->component),
                $finding->instance === null ? [] : [ScreenRequest::INSTANCE => $finding->instance],
            );
        }

        return array_values($alerts);
    }

    private function server(InstanceState $instance, StackHealth $health, bool $working): ServerCard
    {
        $card = $this->cards->card(Component::System, $instance, $health, StackScreenParts::path(Component::System), $working);
        $read = $instance->snapshot !== null && $card->reason === null && !$card->reading;
        $reading = $read ? ServerReading::of($instance->snapshot) : null;

        return new ServerCard(
            StackScreenParts::tone(Component::System, $card, $health->of(Component::System, $instance->id))[0],
            $reading === null ? [] : ServerDetail::gauges($reading, $health->of(Component::System, $instance->id), $this->parts->checks(), self::LABELS),
            $reading?->os,
            $card->reason === null && $card->reading,
            $card->reason,
            $card->path,
            $card->readAt,
        );
    }

    /**
     * @param non-empty-list<InstanceState> $instances
     *
     * @return array{ComponentPill, int} the pill, and when the latest of its instances was read, 0 when none was
     */
    private function pill(Component $component, array $instances, StackHealth $health, bool $working): array
    {
        $worst = null;
        $versions = [];
        $readAt = 0;

        foreach ($instances as $instance) {
            $card = $this->cards->card($component, $instance, $health, StackScreenParts::path($component), $working);
            [$tone, $hint, $checked] = StackScreenParts::tone($component, $card, $health->of($component, $instance->id));
            $versions[] = self::version($component, $card->version);
            $readAt = max($readAt, $card->readAt ?? 0);

            if ($worst === null || self::RANKS[$tone] > self::RANKS[$worst[1]]) {
                $worst = [$card, $tone, $hint, $checked];
            }
        }

        [$card, $tone, $hint, $checked] = $worst;
        $versions = array_unique($versions);

        return [new ComponentPill(
            $component->value,
            $component->label(),
            $tone,
            \count($versions) === 1 ? $versions[0] : null,
            $hint,
            !$checked && $card->reason === null && $card->reading,
            $card->path,
            $card->query,
        ), $readAt];
    }

    /** Such as "8.4.3" for "MySQL 8.4.3" on the pill of MySQL; another product keeps its name, such as "MariaDB 11.4.2". */
    private static function version(Component $component, ?string $version): ?string
    {
        $prefix = $component->label() . ' ';

        return $version !== null && str_starts_with($version, $prefix) ? substr($version, \strlen($prefix)) : $version;
    }
}
