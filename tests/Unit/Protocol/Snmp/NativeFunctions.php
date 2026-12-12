<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

// Loaded only inside the isolated native client test.
function snmpget(string $host, string $community, string $oid, int $timeout, int $retries): string|false
{
    return $oid === 'missing' ? false : "$host $community $oid $timeout $retries";
}

function snmp3_get(mixed ...$args): string|false
{
    return in_array("missing", $args, true) ? false : implode(' ', $args);
}

function snmpset(mixed ...$args): bool
{
    return $args === ['unused', 'private', '.1', 's', 'Server', 500000, 0];
}

function snmp3_set(mixed ...$args): bool
{
    return $args === ['unused', 'user', 'authPriv', 'SHA', 'auth', 'AES', 'priv', '.2', 'i', '2', 500000, 0];
}
