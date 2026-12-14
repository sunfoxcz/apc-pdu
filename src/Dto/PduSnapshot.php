<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use DateTimeImmutable;

final readonly class PduSnapshot
{
    /**
     * @param array<int, OutletStatus> $outlets
     */
    public function __construct(
        public int $pduIndex,
        public DeviceStatus $device,
        public array $outlets,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $finishedAt,
    ) {
    }
}
