# Upgrade to the new public API

Composer now installs `freedsx/snmp` for both SNMP versions. The library no longer uses
`ext-snmp`. Remove the `backend` argument, references to `SnmpBackend` and checks of
`$client->backend`. Custom providers still work through `ApcPduClient::fromProvider()`.
Remove `--backend` from telemetry benchmark commands. The JSONL output still identifies
the client as `FreeDsx` for comparison with historical runs.

Create a client, select the NPS row once, then select local outlets on that instance.

```php
use Sunfox\ApcPdu\ApcPduClient;

$client = ApcPduClient::snmpV3(
    $host,
    $username,
    $authPassphrase,
    $privPassphrase,
    timeout: 3_000_000,
    retries: 0,
);
$pdu = $client->pdu($i);
$outlet = $pdu->outlet($n);
```

| Previous API | Replacement |
| --- | --- |
| `ApcPduFactory::snmpV1()`, `snmpV3()` | Same method names on `ApcPduClient` |
| `snmpV3FreeDsx()`, `snmpV3Native()` and v1 variants | `snmpV3()` or `snmpV1()` |
| `new ApcPdu($provider)` | `ApcPduClient::fromProvider($provider)->pdu($i)` after updating the adapter interface |
| `outletsPerPdu` argument for SNMPv1 and SNMPv3 | Remove it and review later positional arguments. The library discovers the count on first use. |
| `$old->getHost()`, `$old->getOutletsPerPdu()` | `$client->host`, `$pdu->getCapabilities()->outletCount` |
| `$old->getDevice(DeviceMetric::Power, $i)` | `$pdu->getPower()` |
| `$old->getDeviceStatus($i)` | `$pdu->getStatus()` |
| `$old->getOutlet($n, $i)`, `$old->getAllOutlets($i)` | `$pdu->outlet($n)`, `$pdu->outlets()` |
| `getPduIndex()`, `getOutletNumber()` on an outlet | `$outlet->pduIndex`, `$outlet->number` |
| `getIndex()` on an outlet | `$outlet->getStatus()->reportedNumber` for the reported value, `$outlet->number` for the local address |
| `getMetric(OutletMetric::Current)` | `$outlet->getCurrent()` |
| `isWritable()` | `supportsWriting` on the PDU or outlet |
| `setState(OutletCommand::On)`, `Off`, `Reboot` | `turnOn()`, `turnOff()`, `reboot()` |
| `resetDevicePeakPower($i)`, `resetDeviceEnergy($i)` | `$pdu->resetPeakPower()`, `$pdu->resetEnergy()` |
| `resetOutletsPeakPower($i)`, `resetOutletsEnergy($i)` | Same methods on `$pdu` without the index |
| `getPduInfo($i)` and `PduInfo` | `$pdu->getSnapshot()` and `PduSnapshot`, failures propagate |
| `getFullStatus()` | Explicit iteration over known NPS rows |
| `testConnection($i)` | `$pdu->getPower()` and catch `PduException` |
| `lowLoadThreshold`, `nearOverloadThreshold`, `overloadRestriction` | `lowLoadThresholdW`, `nearOverloadThresholdW`, `overloadThresholdW` in whole watts |


## Update storage, calculations and alarms

Remove `PduOutletMetric` and implement the [new provider interfaces](Development.md#custom-providers)
for custom adapters. Remove the old outlet-count argument before updating positional calls.
The default timeout increased from one to three seconds (`3_000_000` microseconds).
Read retries now default to zero. Pass `retries: 3` to restore the previous retry count.
The operation budget uses milliseconds. If less than one timeout remains in the budget,
the library skips the attempt. Set a shorter explicit timeout for tighter budgets.

| Old metric | New metric and key |
| --- | --- |
| `ModuleIndex` | `RowIndex` (`row_index`) |
| `PduIndex` | `ModuleId` (`module_id`) |
| `OutletMetric::Index` | `OutletMetric::ReportedNumber` (`reported_number`) |
| `DeviceMetric::OverloadRestriction` | `DeviceMetric::OverloadThreshold` (`overload_threshold`) |

Version serialized readings. Map old module identifiers separately from the selected NPS
`pduIndex`. Store local outlet `number` separately from a possibly global `rowIndex`.
Remove manual device-threshold multiplication by 100. Preserve existing stored units when
reading older records.

```php
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\UnsupportedOperationException;

$watts = $pdu->getPower();
if ($watts !== null) {
    echo "$watts W";
}

try {
    $off = $outlet->getState() === PowerState::Off;
} catch (UnsupportedOperationException) {
    $off = null;
}

$status = $outlet->getStatus();
$unsupported = in_array(OutletMetric::State, $status->unsupportedMetrics, true);
```

Replace sentinel checks for `-1`, `PowerState::Unknown` and `LoadStatus::NotSupported`
with explicit null checks. Zero and empty names remain valid. A documented unavailable
marker yields `null` without an error. A known unsupported operation throws on explicit
selection and is listed in `unsupportedMetrics` in an aggregate. Never infer off from a missing state.
An invalid selection raises `InvalidArgumentException`. Missing responses, access denials and
timeouts raise [typed protocol errors](Metrics.md#handle-failures) in strict reads.
The reader no longer fills gaps with later GETs or splits a failed batch after `tooBig`.
Use partial telemetry to retain available values and report gaps from the original response.
If the outlet count changes or inventory reports an unexpected outlet number, discard the PDU
and its handles and reselect the row.

No SET is retried. After `WriteUnconfirmedException`, verify the state, configuration,
counter or last reset time before considering another attempt. See [write handling](Control.md).

## ServerAdmin migration scenarios

For `serveradmin/app/Model/Pdu/PduTelemetry.php`, separate minute telemetry from inventory
and hardware peaks. Keep earlier sample decoders. Remove duplicate transport retries.

```php
use Sunfox\ApcPdu\ResetStatus;

$sample = $pdu->getTelemetry(allowPartial: true, timeBudgetMs: 20_000);
$checkPeriod = $sample->isComplete && $sample->outletsResetStatus === ResetStatus::Consistent;
foreach ($sample->outlets as $number => $reading) {
    if ($reading->powerW !== null) {
        echo $number . ' ' . $reading->powerW . PHP_EOL;
    }
}
```

Before closing a period also compare meter identity, previous and current reset times,
available counters and any counter decrease. Device and outlet reset times are independent.
A complete sample can span a reset. Keep instantaneous readings even if the counters cannot
be reconciled. Use [the coverage and continuity tables](Telemetry.md).

For `serveradmin/bin/bigtwin.php`, use two independently configured clients. Check
wiring separately because telemetry omits names and reported numbers.

```php
foreach ([$clientA, $clientB] as $position => $connection) {
    $unit = $connection->pdu();
    $wiring[$position] = $unit->getOutletMetrics(
        [OutletMetric::Name, OutletMetric::ReportedNumber],
        [2, 6],
    );
    $feeds[$position] = $unit->getTelemetry(outlets: [2, 6], includeDevice: false);
}
```

Compare wiring with the expected installation. Leave a gap in combined power when a feed
is missing. Align timestamps before summing. The application deployment is separate.
