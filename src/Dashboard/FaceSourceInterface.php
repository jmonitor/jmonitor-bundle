<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Dashboard;

use Jmonitor\JmonitorBundle\Dashboard\View\DigestFace;

/** A screen whose card shows a face in place of its table. */
interface FaceSourceInterface extends DigestSourceInterface
{
    /** @return DigestFace::* the kind of that face, known before its digest is read */
    public function digestFace(): string;
}
