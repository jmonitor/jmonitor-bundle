<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\CardPart;

/** A screen whose card is a row of tables, across the page. */
interface PartsSourceInterface extends DigestSourceInterface
{
    /** @return list<CardPart> known before its digest is read, without their tables */
    public function digestParts(): array;
}
