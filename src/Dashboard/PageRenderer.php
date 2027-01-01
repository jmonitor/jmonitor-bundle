<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Aggregation\Period;
use Jmonitor\JmonitorBundle\Dashboard\Screen\ComposedScreen;
use Jmonitor\JmonitorBundle\Dashboard\Screen\OverviewScreen;
use Jmonitor\JmonitorBundle\Dashboard\View\Confirmation;
use Jmonitor\JmonitorBundle\Dashboard\View\Tabs;
use Jmonitor\JmonitorBundle\Embed\HostUrlsInterface;
use Jmonitor\JmonitorBundle\Embed\PageContent;
use Jmonitor\JmonitorBundle\Flush\Flusher;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final class PageRenderer
{
    private const HEADERS = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];

    public function __construct(
        private readonly ScreenRegistry $screens,
        private readonly ScreenBuilder $builder,
        private readonly ?Flusher $flusher,
        private readonly ?Environment $twig,
        private readonly Assets $assets,
        private readonly ActionGuard $guard,
        private readonly ?LoggerInterface $logger,
    ) {}

    public function page(Request $request, string $path, HostUrlsInterface $urls, bool $standalone = false, bool $hostHeader = false): PageContent
    {
        $twig = $this->twig();
        [$screen, $path] = $this->resolve($path);
        $rest = self::query($request, 'rest') === '1';
        $detail = null;
        $tab = $screen instanceof TabScreenInterface;

        if ($tab || $this->isDetail($screen)) {
            $home = $this->screens->default();
            $storageFailed = $this->flushFor($home, $screen);
            $display = $this->builder->display();
            $detail = $this->build($request, $screen, $rest, $storageFailed, $display);
            $page = $this->builder->create($home, self::query($request, 'period'), null, null, $storageFailed, false, null, $display, !$tab && !$rest);
            $shown = $tab ? $path : '';
        } else {
            $deferred = !$rest && $screen instanceof OverviewScreen;
            $page = $this->build($request, $screen, $rest, !$deferred && $this->flushFor($screen), deferred: $deferred);
            $shown = $path;
        }

        [$actions, $token, $confirmations] = $this->guarded($request, $screen, $path);

        $toolbar = [
            'page' => $page,
            'path' => $shown,
            'periods' => $this->builder->periods(),
            'urls' => $urls,
            'actions' => $detail === null ? $actions : [],
            'token' => $detail === null ? $token : null,
            'screens' => $this->availableIds(),
            'modals' => $this->detailIds(),
            'tv' => $page->screen instanceof OverviewScreen,
            'period_off' => $screen instanceof TabScreenInterface && !$screen->readsPeriod(),
        ];

        return new PageContent(
            $twig->render('@Jmonitor/dashboard/page.html.twig', $toolbar + [
                'standalone' => $standalone,
                'host_header' => $hostHeader,
                'in_modal' => false,
                'as_page' => $tab,
                'hosts_modal' => !$tab && $page->screen === $this->screens->default(),
                'detail' => $detail,
                'modal' => $detail === null ? null : Modal::of($detail),
                'detail_path' => $detail === null ? null : $path,
                'detail_actions' => $detail === null ? [] : $actions,
                'detail_token' => $detail === null ? null : $token,
                'detail_confirmations' => $detail === null ? [] : $confirmations,
                'tabs_zone' => $this->screens->get(Tabs::ROOT) instanceof ParentScreenInterface,
                'tabs' => $this->tabs($request, $page, $tab ? $screen : null),
                'pin' => $detail === null ? null : $this->pinned($request, $screen, $path),
            ]),
            'JMonitor — ' . ($detail ?? $page)->screen->label(),
            $this->assets->stylesheets($request),
            $this->assets->scripts($request),
            self::HEADERS,
            $hostHeader ? $twig->render('@Jmonitor/dashboard/_toolbar.html.twig', $toolbar) : '',
            $hostHeader && $page->version !== null ? $twig->render('@Jmonitor/dashboard/_version.html.twig', ['version' => $page->version, 'period' => $page->period] + $toolbar) : '',
            $hostHeader ? $twig->render('@Jmonitor/dashboard/_raised.html.twig', $toolbar) : '',
        );
    }

    public function fragment(Request $request, string $path, HostUrlsInterface $urls, bool $hostHeader = false): Response
    {
        $twig = $this->twig();
        [$screen, $path] = $this->resolve($path);

        if ($screen instanceof TabScreenInterface) {
            return $this->tabFragment($request, $screen, $path, $urls, $hostHeader);
        }

        $cards = self::query($request, 'cards') === '1' && $screen instanceof OverviewScreen;
        $page = $this->build($request, $screen, !$cards, $this->flushFor($screen), cardSorts: self::cardSorts($request));
        $detail = $this->isDetail($screen);
        [$actions, $token, $confirmations] = $detail ? $this->guarded($request, $screen, $path) : [[], null, []];

        return new Response($twig->render($detail ? '@Jmonitor/dashboard/_modal.html.twig' : '@Jmonitor/dashboard/_screen.html.twig', [
            'page' => $page,
            'urls' => $urls,
            'path' => $path,
            'host_header' => $hostHeader,
            'screens' => $this->availableIds(),
            'modals' => $this->detailIds(),
            'in_modal' => $detail,
            'under_modal' => false,
            'tabs' => $detail ? null : $this->tabs($request, $page),
        ] + ($detail ? ['as_page' => false, 'pin' => $this->pinned($request, $screen, $path), 'modal' => Modal::of($page), 'actions' => $actions, 'token' => $token, 'confirmations' => $confirmations] : [])), Response::HTTP_OK, self::HEADERS);
    }

    private function tabFragment(Request $request, TabScreenInterface $screen, string $path, HostUrlsInterface $urls, bool $hostHeader): Response
    {
        $home = $this->screens->default();
        $storageFailed = $this->flushFor($home, $screen);
        $display = $this->builder->display();
        $detail = $this->build($request, $screen, true, $storageFailed, $display);
        [$actions, $token, $confirmations] = $this->guarded($request, $screen, $path);
        $page = $this->builder->create($home, self::query($request, 'period'), null, null, $storageFailed, true, null, $display);

        return new Response($this->twig()->render('@Jmonitor/dashboard/_tab.html.twig', [
            'page' => $page,
            'tabs' => $this->tabs($request, $page, $screen),
            'pin' => $this->pinned($request, $screen, $path),
            'urls' => $urls,
            'host_header' => $hostHeader,
            'screens' => $this->availableIds(),
            'modals' => $this->detailIds(),
            'detail' => $detail,
            'modal' => Modal::of($detail),
            'detail_path' => $path,
            'detail_actions' => $actions,
            'detail_token' => $token,
            'detail_confirmations' => $confirmations,
        ]), Response::HTTP_OK, self::HEADERS);
    }

    public function action(Request $request, string $path, HostUrlsInterface $urls): Response
    {
        if (!$request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['POST']);
        }

        [$screen, $path] = $this->resolve($path);
        $action = $request->request->all()['action'] ?? null;

        if (!$screen instanceof ActionScreenInterface || !\is_string($action) || !\array_key_exists($action, $this->actions($screen, $path) ?? [])) {
            throw new NotFoundHttpException();
        }

        try {
            $allowed = $this->guard->allows($request);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not check the token of an action of the "%s" screen: %s', $path, $e->getMessage()), ['exception' => $e]);
            $allowed = false;
        }

        if (!$allowed) {
            throw new AccessDeniedHttpException();
        }

        try {
            $screen->run($action);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not run the "%s" action of the "%s" screen: %s', $action, $path, $e->getMessage()), ['exception' => $e]);
        }

        $posted = $request->request->all();
        $period = Period::fromLabel(\is_string($posted['period'] ?? null) ? $posted['period'] : '');
        $instance = self::nonEmpty($posted[ScreenRequest::INSTANCE] ?? null);
        $query = ($period === null ? [] : ['period' => $period->label()]) + ($instance === null ? [] : [ScreenRequest::INSTANCE => $instance]);

        return new RedirectResponse($urls->page($path, $query), Response::HTTP_SEE_OTHER, self::HEADERS);
    }

    private function twig(): Environment
    {
        return $this->twig ?? throw new NotFoundHttpException();
    }

    /** @return array{ScreenInterface, string} the screen shown and its full path */
    private function resolve(string $path): array
    {
        if ($path === '') {
            $screen = $this->screens->default();

            return [$screen, ''];
        }

        $segments = explode('/', $path);

        if (\count($segments) > 2 || preg_grep('/\A[a-z][a-z-]*\z/', $segments, \PREG_GREP_INVERT) !== []) {
            throw new NotFoundHttpException();
        }

        $root = $this->screens->get($segments[0]) ?? throw new NotFoundHttpException();

        if (!isset($segments[1])) {
            return $root instanceof ParentScreenInterface && !$root instanceof BlockScreenInterface ? [$this->screens->default(), ''] : [$root, $path];
        }

        if (!$root instanceof ParentScreenInterface) {
            throw new NotFoundHttpException();
        }

        try {
            $child = $root->child($segments[1]);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not open the "%s" screen: %s', $path, $e->getMessage()), ['exception' => $e]);

            throw new NotFoundHttpException();
        }

        return [$child ?? throw new NotFoundHttpException(), $path];
    }

    /**
     * @return array{array<string, string>, ?string, array<string, Confirmation>} the actions of the screen, the token that
     *                                                                            protects them, none when they cannot be
     *                                                                            protected, and what each one asks first
     */
    private function guarded(Request $request, ScreenInterface $screen, string $path): array
    {
        $actions = $this->actions($screen, $path) ?? [];

        if ($actions === []) {
            return [[], null, []];
        }

        try {
            $token = $this->guard->token($request);
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not protect the actions of the "%s" screen: %s', $path, $e->getMessage()), ['exception' => $e]);

            return [[], null, []];
        }

        $confirmations = [];

        if ($screen instanceof ConfirmedActionScreenInterface) {
            foreach (array_keys($actions) as $action) {
                try {
                    $confirmation = $screen->confirmation($action);
                } catch (\Throwable $e) {
                    $this->logger?->error(sprintf('JMonitor could not word the confirmation of the "%s" action of the "%s" screen: %s', $action, $path, $e->getMessage()), ['exception' => $e]);
                    unset($actions[$action]);

                    continue;
                }

                if ($confirmation !== null) {
                    $confirmations[$action] = $confirmation;
                }
            }
        }

        return [$actions, $token, $confirmations];
    }

    /** @return array<string, string>|null null when the screen could not list them */
    private function actions(ScreenInterface $screen, string $path): ?array
    {
        if (!$screen instanceof ActionScreenInterface) {
            return [];
        }

        try {
            return $screen->actions();
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('JMonitor could not list the actions of the "%s" screen: %s', $path, $e->getMessage()), ['exception' => $e]);

            return null;
        }
    }

    /** @return list<string> */
    private function availableIds(): array
    {
        return array_map(static fn(ScreenInterface $screen): string => $screen->id(), $this->screens->available());
    }

    /** @return list<string> the screens that open over the page */
    private function detailIds(): array
    {
        return array_map(static fn(ScreenInterface $screen): string => $screen->id(), array_values(array_filter($this->screens->available(), $this->isDetail(...))));
    }

    /** The row of tabs of the page of the Overview, null when no screen leads to the page of a tab. */
    private function tabs(Request $request, Page $home, ?ScreenInterface $shown = null): ?Tabs
    {
        return $this->screens->get(Tabs::ROOT) instanceof ParentScreenInterface ? $home->tabs(Pins::of($request), $shown?->id()) : null;
    }

    /** Whether the browser keeps the screen as a tab, null when no tab shows it. */
    private function pinned(Request $request, ScreenInterface $screen, string $path): ?bool
    {
        if (!$screen instanceof TabScreenInterface) {
            $root = $this->screens->get(Tabs::ROOT);

            if (!$screen instanceof DetailScreenInterface || !$root instanceof ParentScreenInterface) {
                return null;
            }

            try {
                $tab = $root->child($screen->id());
            } catch (\Throwable $e) {
                $this->logger?->error(sprintf('JMonitor could not tell whether the "%s" screen has a tab: %s', $path, $e->getMessage()), ['exception' => $e]);

                return null;
            }

            if (!$tab instanceof TabScreenInterface) {
                return null;
            }
        }

        return \in_array($screen->id(), Pins::of($request), true);
    }

    private function isDetail(ScreenInterface $screen): bool
    {
        return ($screen instanceof StorageScreenInterface || $screen instanceof ComposedScreen || $screen instanceof DetailScreenInterface) && $screen !== $this->screens->default();
    }

    /** Whether the flush that one of these screens needs before it reads failed. */
    private function flushFor(ScreenInterface ...$screens): bool
    {
        if ($this->flusher === null || array_filter($screens, static fn(ScreenInterface $screen): bool => $screen instanceof RecordedScreenInterface) === []) {
            return false;
        }

        $this->flusher->flush();

        return $this->flusher->lastFailure() !== null;
    }

    /** @param array<string, array{string, 'asc'|'desc'}> $cardSorts */
    private function build(Request $request, ScreenInterface $screen, bool $fragment, bool $storageFailed, ?Display $display = null, bool $deferred = false, array $cardSorts = []): Page
    {
        return $this->builder->create(
            $screen,
            self::query($request, 'period'),
            self::query($request, 'sort'),
            self::query($request, 'dir'),
            $storageFailed,
            $fragment,
            self::nonEmpty(self::query($request, ScreenRequest::INSTANCE)),
            $display,
            $deferred,
            $cardSorts,
            self::listed($request, HidingScreenInterface::PARAMETER),
            self::listed($request, ExpandingScreenInterface::WHOLE),
        );
    }

    /** @return list<string> */
    private static function listed(Request $request, string $parameter): array
    {
        return array_values(array_filter(explode(',', self::query($request, $parameter) ?? ''), static fn(string $item): bool => $item !== ''));
    }

    /** @return array<string, array{string, 'asc'|'desc'}> the sorts asked for the cards, `sorts[<screen>]=<sort>.<direction>` */
    private static function cardSorts(Request $request): array
    {
        $asked = $request->query->all()['sorts'] ?? null;
        $sorts = [];

        foreach (\is_array($asked) ? $asked : [] as $screen => $value) {
            if (\is_string($value) && preg_match('/\A([a-z0-9]+)\.(asc|desc)\z/', $value, $parts) === 1) {
                $sorts[(string) $screen] = [$parts[1], $parts[2]];
            }
        }

        return $sorts;
    }

    private static function query(Request $request, string $name): ?string
    {
        $value = $request->query->all()[$name] ?? null;

        return \is_string($value) ? $value : null;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }
}
