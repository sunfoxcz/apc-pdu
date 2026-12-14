<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

final readonly class ReadOptions
{
    public function __construct(
        public int $timeoutMicros = 0,
        public int $retries = 0,
        public int $bulkRows = 0,
        public Clock $clock = new Clock(),
    ) {
        if ($timeoutMicros < 0 || $retries < 0 || $bulkRows < 0) {
            throw new \InvalidArgumentException('Read options cannot be negative.');
        }
    }

    public function canStart(?float $deadlineMs): bool
    {
        return $deadlineMs === null || $this->clock->milliseconds() + $this->timeoutMicros / 1000 <= $deadlineMs;
    }
}
