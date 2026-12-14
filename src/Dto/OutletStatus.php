<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PowerState;

final readonly class OutletStatus
{
    /**
     * @param list<OutletMetric> $unsupportedMetrics
     */
    public function __construct(
        public int $pduIndex,
        public int $number,
        public ?float $powerW,
        public ?float $currentA,
        public ?float $energyKwh,
        public ?PowerState $state,
        public ?int $rowIndex,
        public ?int $moduleId,
        public ?int $reportedNumber,
        public ?string $name,
        public ?string $outletType,
        public ?string $externalLink,
        public ?float $peakPowerW,
        public ?string $peakPowerTimestamp,
        public ?string $peakPowerStartTime,
        public ?string $energyStartTime,
        public array $unsupportedMetrics = [],
    ) {
    }
}
