<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

use Sunfox\ApcPdu\Dto\PduCapabilities;
use Sunfox\ApcPdu\OutletCommand;
use Sunfox\ApcPdu\OutletMetric;

interface WritableProtocolProviderInterface extends ProtocolProviderInterface
{
    public function reset(int $pduIndex, Reset $reset): void;

    public function writeOutlet(
        PduCapabilities $capabilities,
        int $number,
        OutletMetric $metric,
        int|string|OutletCommand $value,
    ): void;
}
