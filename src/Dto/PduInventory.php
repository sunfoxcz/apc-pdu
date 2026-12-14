<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

final readonly class PduInventory
{
    /**
     * @param array<int, OutletInventory> $outlets
     */
    public function __construct(
        public int $pduIndex,
        public array $outlets,
    ) {
    }
}
