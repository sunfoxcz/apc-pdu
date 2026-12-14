<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use Sunfox\ApcPdu\OutletMetric;

final readonly class OutletInventory
{
    /**
     * @param list<OutletMetric> $unsupportedMetrics
     */
    public function __construct(
        public int $pduIndex,
        public int $number,
        public ?int $reportedNumber,
        public ?string $name,
        public ?string $outletType,
        public ?string $externalLink,
        public ?int $lowLoadThresholdW,
        public ?int $nearOverloadThresholdW,
        public ?int $overloadThresholdW,
        public array $unsupportedMetrics = [],
    ) {
    }
}
