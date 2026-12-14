<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

final readonly class PduCapabilities
{
    public function __construct(
        public int $pduIndex,
        public ?int $outletCount,
        public ?int $meteredOutletCount,
        public ?int $switchedOutletCount,
    ) {
    }
}
