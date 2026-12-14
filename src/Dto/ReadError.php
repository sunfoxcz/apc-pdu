<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;

final readonly class ReadError
{
    /**
     * @param list<DeviceMetric|OutletMetric> $metrics
     */
    public function __construct(
        public PduException $cause,
        public string $operation,
        public int $pduIndex,
        public ?int $outletNumber,
        public array $metrics,
    ) {
    }
}
