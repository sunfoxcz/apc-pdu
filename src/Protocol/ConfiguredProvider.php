<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol;

interface ConfiguredProvider extends ProtocolProviderInterface
{
    public function readOptions(): ReadOptions;

    /** @return array{?int, ?int} Observed data and discovery sends in the last attempt. */
    public function lastRequests(): array;
}
