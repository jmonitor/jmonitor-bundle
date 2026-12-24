<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Controller;

use Jmonitor\JmonitorBundle\Dashboard\DashboardAccess;
use Jmonitor\JmonitorBundle\Embed\JmonitorPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final class DashboardController
{
    public function __construct(
        private readonly DashboardAccess $access,
        private readonly JmonitorPage $jmonitor,
        private readonly StandaloneUrls $urls,
        private readonly ?Environment $twig,
    ) {}

    public function index(Request $request): Response
    {
        return $this->page($request, '');
    }

    public function fragment(Request $request): Response
    {
        return $this->fragmentOf($request, '');
    }

    public function screen(Request $request, string $screen): Response
    {
        return $this->page($request, $screen);
    }

    public function screenFragment(Request $request, string $screen): Response
    {
        return $this->fragmentOf($request, $screen);
    }

    public function action(Request $request, string $screen): Response
    {
        $this->jmonitor->doNotRecord($request);
        $this->access->assertGranted();

        return self::framedBySameOrigin($this->jmonitor->action($request, $screen, $this->urls));
    }

    private function page(Request $request, string $path): Response
    {
        $this->jmonitor->doNotRecord($request);
        $this->access->assertGranted();

        $content = $this->jmonitor->page($request, $path, $this->urls, true);
        $twig = $this->twig ?? throw new NotFoundHttpException();

        return self::framedBySameOrigin(new Response($twig->render('@Jmonitor/dashboard/layout.html.twig', ['content' => $content]), Response::HTTP_OK, $content->headers));
    }

    private function fragmentOf(Request $request, string $path): Response
    {
        $this->jmonitor->doNotRecord($request);
        $this->access->assertGranted();

        return self::framedBySameOrigin($this->jmonitor->fragment($request, $path, $this->urls));
    }

    /**
     * No other site shows the page in a frame, where a click meant for that site would run an action of the page.
     * Under another host, EasyAdmin included, the frames are those the host allows.
     */
    private static function framedBySameOrigin(Response $response): Response
    {
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        return $response;
    }
}
