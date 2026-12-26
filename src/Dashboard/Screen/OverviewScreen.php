<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard\Screen;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Check\ApplicationChecks;
use Jmonitor\JmonitorBundle\Dashboard\CurveSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\DigestContext;
use Jmonitor\JmonitorBundle\Dashboard\DigestSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\DisplayReader;
use Jmonitor\JmonitorBundle\Dashboard\FaceSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\PartsSourceInterface;
use Jmonitor\JmonitorBundle\Dashboard\RecordedScreenInterface;
use Jmonitor\JmonitorBundle\Dashboard\RecentMemory;
use Jmonitor\JmonitorBundle\Dashboard\ServerCurves;
use Jmonitor\JmonitorBundle\Dashboard\Release\PackageVersions;
use Jmonitor\JmonitorBundle\Dashboard\StackGlanceInterface;
use Jmonitor\JmonitorBundle\Dashboard\View\AbsentDigest;
use Jmonitor\JmonitorBundle\Dashboard\View\AwaitedDigest;
use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;
use Jmonitor\JmonitorBundle\Dashboard\View\Drawer;
use Jmonitor\JmonitorBundle\Dashboard\View\ScreenView;
use Jmonitor\JmonitorBundle\Dashboard\View\StackGlance;
use Jmonitor\JmonitorBundle\Storage\ReaderInterface;
use Psr\Log\LoggerInterface;

final class OverviewScreen implements RecordedScreenInterface
{
    /** @var list<DigestSourceInterface> */
    private readonly array $sources;

    /**
     * @param iterable<DigestSourceInterface> $sources the screens of the application, in the order of their digests
     * @param list<AbsentDigest>              $absent
     */
    public function __construct(
        private readonly ApplicationChecks $checks,
        iterable $sources,
        private readonly PackageVersions $versions,
        private readonly OverviewSettings $settings,
        private readonly ?StackGlanceInterface $stack = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly array $absent = [],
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
        return 'The stack and the application';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    /** @param array<string, array{string, 'asc'|'desc'}> $sorts the sort chosen for each card, by the id of its screen */
    public function read(ReaderInterface $reader, Period $period, int $now, array $sorts = []): OverviewRead
    {
        $reader = $reader instanceof DisplayReader ? $reader : new DisplayReader($reader);
        $raised = $this->checks->raised($reader, $period, $now);
        $context = new DigestContext($reader, $period, $now, $raised, $this->checks, $sorts);
        $digests = [];

        foreach ($this->sources as $source) {
            if (!$source->isAvailable()) {
                continue;
            }

            try {
                $digests[] = $source->digest($context);
            } catch (\Throwable $e) {
                if ($reader->failed()) {
                    throw $e;
                }

                $this->logger?->error(sprintf('JMonitor could not display the "%s" card: %s', $source->id(), $e->getMessage()), ['exception' => $e]);
            }
        }

        return new OverviewRead($raised, $digests);
    }

    /** @return list<AwaitedDigest> one per available screen of the application, in the order of their digests */
    public function awaited(): array
    {
        return array_values(array_map(
            static fn(DigestSourceInterface $source): AwaitedDigest => new AwaitedDigest(
                $source->id(),
                $source->digestTitle(),
                $source instanceof CurveSourceInterface,
                $source->digestFigures(),
                $source instanceof PartsSourceInterface ? $source->digestParts() : [],
                $source instanceof FaceSourceInterface ? new DigestFace($source->digestFace()) : null,
            ),
            array_filter($this->sources, static fn(DigestSourceInterface $source): bool => $source->isAvailable()),
        ));
    }

    /** @return list<AbsentDigest> the cards the page mentions as not detected */
    public function absent(): array
    {
        return array_values(array_filter($this->absent, static fn(AbsentDigest $digest): bool => $digest->enabled));
    }

    /**
     * @param bool            $refresh the page is asked again: the slow reads of the stack may start
     * @param ?ReaderInterface $reader  where the measures of the server are read, null when the storage cannot be read
     * @param bool            $silent  a failure to read the curves is left for a later read to tell
     */
    public function stack(bool $refresh = false, ?ReaderInterface $reader = null, Period $period = Period::OneHour, int $now = 0, bool $silent = false): ?StackGlance
    {
        $glance = $this->stack?->glance($refresh, $reader === null ? null : new RecentMemory($reader, $now));
        $server = $glance?->server;

        if ($glance === null || $server === null || $server->gauges === [] || $reader === null) {
            return $glance;
        }

        try {
            return $glance->withServer($server->withCurves(ServerCurves::read($reader, $period, $now, $glance->node)));
        } catch (\Throwable $e) {
            if (!$silent) {
                $this->logger?->error('JMonitor could not read the curves of the server: ' . $e->getMessage(), ['exception' => $e]);
            }

            return $glance;
        }
    }

    /**
     * @param ?OverviewRead $read    null when the application could not be read: its digests are left out
     * @param bool          $fetch   whether the releases may be asked for, beyond those in the cache
     * @param bool          $storage false when there is no connection to store the metrics in
     */
    public function view(?OverviewRead $read, ?StackGlance $stack, bool $fetch = false, bool $storage = true): ScreenView
    {
        if ($fetch) {
            $this->versions->fetchReleases();
        }

        return new ScreenView(
            raised: $read?->raised,
            digests: $read === null ? [] : $read->digests,
            stack: $stack,
            drawer: new Drawer($this->settings->settings($storage)),
            version: $this->versions->version(),
        );
    }
}
