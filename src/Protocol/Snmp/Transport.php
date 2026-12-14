<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\PduException;

interface Transport
{
    /**
     * @param list<string> $oids Expected instances, including for GETBULK.
     * @param list<string> $roots Preceding instances for GETBULK only.
     * @return list<array{string, int|string|PduException|null}> Preserve duplicates, null means absent.
     */
    public function get(
        array $oids,
        array $roots,
        int $rows,
        int $maxOids,
        ?\Closure $beforeSend = null,
    ): array;

    public function set(string $oid, int|string $value): void;

    /** @return array{?int, ?int} */
    public function lastRequests(): array;
}
