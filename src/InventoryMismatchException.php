<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

final class InventoryMismatchException extends PduException
{
    public function __construct(
        public readonly int $pduIndex,
        public readonly int $expected,
        public readonly ?int $actual,
        public readonly ?int $outletNumber = null,
    ) {
        $field = $outletNumber === null ? 'outlet count' : "outlet $outletNumber reported number";
        parent::__construct("PDU $pduIndex $field mismatch, expected $expected, received " . ($actual ?? 'null'));
    }
}
