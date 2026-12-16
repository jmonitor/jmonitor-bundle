<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

trait PollsThePage
{
    use MovesTheClock;

    private static function requestUntil(KernelBrowser $client, string $uri, string $selector): Crawler
    {
        $crawler = null;
        self::advanceUntil(static function () use ($client, $uri, $selector, &$crawler): bool {
            $crawler = $client->request('GET', $uri);

            return $crawler->filter($selector)->count() > 0;
        }, \sprintf('%s did not show "%s" within 10 s.', $uri, $selector));
        \assert($crawler instanceof Crawler);

        return $crawler;
    }
}
