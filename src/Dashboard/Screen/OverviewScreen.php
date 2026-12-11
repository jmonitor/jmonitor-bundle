<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\DisplayReader;
use Jmonitor\JmonitorBundle\Dashboard\RecordedScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\Card;
use Jmonitor\JmonitorBundle\Dashboard\View\Cards;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Psr\Log\LoggerInterface;

final class OverviewScreen implements RecordedScreenInterface
{
    private const NO_COMPONENT = 'No component of the stack is read.';

    /** @var list<DigestSourceInterface> */
    private readonly array $sources;

    /**
     * @param iterable<DigestSourceInterface> $sources the screens of the application, in the order of their digests
     */
    public function __construct(
        private readonly ApplicationChecks $checks,
        iterable $sources,
        private readonly PackageVersions $versions,
        private readonly OverviewSettings $settings,
        private readonly ?StackGlanceInterface $stack = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->sources = array_values([...$sources]);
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
        return 'The application, the components, the versions and the settings';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function read(ReaderInterface $reader, Period $period, int $now): OverviewRead
    {
        $reader = $reader instanceof DisplayReader ? $reader : new DisplayReader($reader);
        $raised = $this->checks->raised($reader, $period, $now);
        $context = new DigestContext($reader, $period, $now, $raised, $this->checks);
        $digests = [];

        foreach ($this->sources as $source) {
            if (!$source->isAvailable()) {
                continue;
            }

            try {
                $digest = $source->digest($context);
            } catch (\Throwable $e) {
                if ($reader->failed()) {
                    throw $e;
                }

                $this->logger?->error(sprintf('JMonitor could not display the "%s" card: %s', $source->id(), $e->getMessage()), ['exception' => $e]);

                continue;
            }

            if ($digest->groups !== []) {
                $digests[] = $digest;
            }
        }

        return new OverviewRead($raised, $digests);
    }

    public function stack(): ?StackGlance
    {
        return $this->stack?->glance();
    }

    /**
     * @param ?OverviewRead $read    null when the application could not be read: its digests are left out
     * @param bool          $fetch   whether the releases may be asked for, beyond those in the cache
     * @param bool          $storage false when there is no connection to store the metrics in
     */
    public function view(?OverviewRead $read, ?StackGlance $stack, bool $fetch = false, bool $storage = true): ScreenView
    {
        return new ScreenView(
            raised: $read?->raised,
            server: $stack?->node,
            cards: new Cards(
                $stack === null ? [] : [self::components($stack)],
                [
                    Card::ofVersions('versions', 'Versions', $this->versions->settings($fetch)),
                    Card::ofSettings('configuration', 'Configuration', $this->settings->settings($storage), 'config/packages/jmonitor.yaml', true),
                ],
            ),
            digests: $read === null ? [] : $read->digests,
        );
    }

    private static function components(StackGlance $stack): Card
    {
        $more = $stack->rows === [] && $stack->notice === null ? self::NO_COMPONENT : $stack->more;

        return Card::ofRows('components', 'Components', $stack->rows, 'read now', $stack->notice, $more, $stack->absent);
    }
}
