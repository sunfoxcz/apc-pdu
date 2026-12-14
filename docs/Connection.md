# Connect and select a device

Supply credentials from protected configuration. The client exposes `host` and the selected
`backend`. Construction validates options locally. Session setup starts on the first read or write.

```php
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\SnmpBackend;

$client = ApcPduClient::snmpV3(
    host: $host,
    username: $username,
    authPassphrase: $authPassphrase,
    privPassphrase: $privPassphrase,
    authProtocol: 'SHA',
    privProtocol: 'AES',
    timeout: 3_000_000,
    retries: 0,
    backend: SnmpBackend::FreeDsx,
);
$pdu = $client->pdu();
```

For SNMPv1 use `$client = ApcPduClient::snmpV1($host, $community, backend: SnmpBackend::Native);`.
The default community is `public`. Both constructors default to `timeout: 3_000_000` microseconds,
`retries: 0` and `SnmpBackend::Auto`. The timeout must be positive
and the retry count nonnegative. Writes receive one attempt. A timeout does not trigger a backend change.

`retries` applies per failed read batch when the provider throws `TimeoutException` or
`ConnectionException`. Each retry must fit the remaining time budget. With `retries: 0` the
library makes one attempt per planned batch. The reader never fetches missing fields separately
or repeats a short response. A reported `tooBig` fails the batch. Native can split a GET inside
[PHP's SNMP extension](https://github.com/php/php-src/blob/PHP-8.2/ext/snmp/snmp.c#L545-L551),
so one provider call can still produce several network requests.

Enable retries explicitly when a delayed reading is useful. With `retries: 3`, three timeouts
before a successful read can add about nine seconds between outlet groups. For [minute
telemetry](Telemetry.md), keep the default to limit the time between readings.

Auto prefers `freedsx/snmp` (at least 0.5.3), then `ext-snmp`. Explicit choices require the
selected backend. Missing dependencies raise `SnmpFreeDsxNotFoundException`,
`SnmpNativeNotFoundException` or, for Auto, `NoSnmpClientAvailableException`.

## SNMPv3

Both empty passphrases select `noAuthNoPriv`. Authentication alone selects `authNoPriv`.
Providing both selects `authPriv`. Privacy alone is invalid. The privacy passphrase defaults
to the empty string. Algorithm names are case insensitive. SHA, SHA1 and SHA-1 are aliases,
as are AES, AES128 and AES-128. A hyphen before a SHA digest size is optional.

| Backend | Authentication | Privacy |
| --- | --- | --- |
| FreeDSx | MD5, SHA, SHA224, SHA256, SHA384, SHA512 | AES, AES192, AES256, AES192BLU, AES256BLU, DES |
| Native | MD5, SHA, SHA256, SHA512 | AES, DES |

FreeDSx also accepts AES-192, AES-256, AES-128-CFB, AES-192-CFB, AES-256-CFB and DES-CBC.
FreeDSx privacy needs an available OpenSSL cipher. Native support depends on the installed
extension and Net-SNMP build. The reference profile uses SHA and AES.

## Select the NPS row explicitly

```php
foreach ([1, 2] as $index) {
    $snapshots[$index] = $client->pdu($index)->getSnapshot();
}
```

Use this loop only when both rows share an address. For four independently addressed units,
create four clients and select `pdu()` on each. An application name such as `apc2` does not select
row 2. A failed read does not identify the last row. Valid NPS rows are 1 to 4.

Each `pdu()` creates a fresh instance. Selecting `outlet(5)` creates a local handle. Device
getters and `getIdentity()` can run independently. The first `getCapabilities()`, `outlets()`
or operation needing an outlet range loads the total, metered and switched counts in one GET.
All handles share the successful result for the life of that instance. Failed requests can be tried
again. Measurements always come from fresh requests.

`outlets()` returns handles keyed from 1 through the outlet count. For a homogeneous chain of
24-outlet PDUs, local outlet 5 on PDU 2 has SNMP index 29. Mixed chains are unsupported.
One device's counts cannot verify other rows. A zero switched count establishes that switching
is unsupported. See [outlet indexing in mixed NPS groups](NpsOutletIndexing.md) for the limits
of the address checks and a read-only verification procedure.

Use a new instance after a topology change or replacement. If a read reveals a changed outlet count
or `getInventory()` finds an unexpected outlet number, `InventoryMismatchException` reports
`expected` and `actual`. For a number mismatch, `outletNumber` identifies the affected position.
The instance and all its outlet handles reject further reads and writes, including partial telemetry
and resets, before sending any request. Verify the wiring and select the row again with
`$client->pdu($index)` to start fresh.

`getOutletCount()` reads the live count without updating the cache. Telemetry avoids a count GET
on each poll.

For hardware-free applications, [implement a provider](Development.md#custom-providers).
