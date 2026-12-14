<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

final readonly class PduIdentity
{
    public function __construct(
        public int $pduIndex,
        public ?string $modelNumber,
        public ?string $firmwareRevision,
        public ?string $serialNumber,
        public ?string $nmcSerialNumber,
    ) {
    }
}
