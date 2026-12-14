<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

use DateTimeImmutable;
use DateTimeZone;

class Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function milliseconds(): float
    {
        return hrtime(true) / 1_000_000;
    }
}
