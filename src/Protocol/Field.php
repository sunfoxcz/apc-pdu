<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;

final readonly class Field
{
    public function __construct(
        public DeviceMetric|OutletMetric|Property $metric,
        public ?int $outletNumber = null,
    ) {
    }

    public function label(): string
    {
        $prefix = $this->outletNumber === null ? '' : "outlet $this->outletNumber ";
        return $prefix . $this->metric->value;
    }
}
