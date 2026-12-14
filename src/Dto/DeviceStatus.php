<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\LoadStatus;

final readonly class DeviceStatus
{
    /**
     * @param list<DeviceMetric> $unsupportedMetrics
     */
    public function __construct(
        public int $pduIndex,
        public ?int $rowIndex,
        public ?int $moduleId,
        public ?string $name,
        public ?LoadStatus $loadStatus,
        public ?float $powerW,
        public ?float $energyKwh,
        public ?string $energyStartTime,
        public ?float $apparentPowerVa,
        public ?float $powerFactor,
        public ?float $peakPowerW,
        public ?string $peakPowerTimestamp,
        public ?string $peakPowerStartTime,
        public ?int $outletCount,
        public ?int $phaseCount,
        public ?int $lowLoadThresholdW,
        public ?int $nearOverloadThresholdW,
        public ?int $overloadThresholdW,
        public array $unsupportedMetrics = [],
    ) {
    }
}
