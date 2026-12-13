<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

final class Reply
{
    /** @param list<array{string, ?string}> $bindings @param list<string> $anomalies */
    public function __construct(
        public readonly ReadStatus $status,
        public readonly array $bindings = [],
        public readonly ?int $dataRequests = null,
        public readonly ?int $discoveryRequests = null,
        public readonly array $anomalies = [],
    ) {
    }
}
