<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use DateTimeImmutable;
use Sunfox\ApcPdu\DeviceMetric;

final readonly class DeviceTelemetry
{
    /**
     * @param list<DeviceMetric> $unsupportedMetrics
     */
    public function __construct(
        public ?float $powerW,
        public ?float $energyKwh,
        public ?string $energyStartTime,
        public ?float $apparentPowerVa,
        public ?float $powerFactor,
        public ?DateTimeImmutable $measuredAt,
        public array $unsupportedMetrics = [],
    ) {
    }
}
