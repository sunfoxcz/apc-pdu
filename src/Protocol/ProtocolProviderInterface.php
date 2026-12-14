<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PowerState;

interface ProtocolProviderInterface
{
    public function getHost(): string;

    /**
     * Return converted values by offset in $batch->fields. A missing offset requests repair.
     * Return null for explicit unavailability, an exception for an individual failure,
     * or throw for a failed batch. Never retry internally.
     *
     * @return array<int, float|int|string|PowerState|LoadStatus|PduException|null>
     */
    public function read(ReadBatch $batch): array;
}
