<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Dto;

use DateTimeImmutable;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PowerState;

final readonly class OutletTelemetry
{
    /**
     * @param list<OutletMetric> $unsupportedMetrics
     */
    public function __construct(
        public int $number,
        public ?float $powerW,
        public ?float $currentA,
        public ?float $energyKwh,
        public ?PowerState $state,
        public ?DateTimeImmutable $measuredAt,
        public array $unsupportedMetrics = [],
    ) {
    }
}
