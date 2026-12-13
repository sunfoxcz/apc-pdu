<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

final class Batch
{
    /** @param list<string> $oids @param list<string> $roots */
    public function __construct(
        public readonly array $oids,
        public readonly array $roots = [],
        public readonly int $repetitions = 0,
    ) {
    }
}
