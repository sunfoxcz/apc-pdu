# Read metrics and inspect a device

Start with a [selected PDU](Connection.md). A getter reads one value. A status read covers
one device or one outlet. Calling either again starts another read.

```php
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PowerState;

try {
    $watts = $pdu->getPower();
} catch (PduException $failure) {
    error_log($failure->getMessage());
    return;
}

$device = $pdu->getStatus();
$outlet = $pdu->outlet(5);
$status = $outlet->getStatus();
if ($status->state === PowerState::Off) {
    echo 'Outlet 5 is off.';
}

$deviceValues = $pdu->getMetrics([DeviceMetric::Power, DeviceMetric::PhaseCount]);
$amps = $outlet->getMetrics([OutletMetric::Current]);
$meters = $pdu->getOutletMetrics(
    metrics: [OutletMetric::Power, OutletMetric::Current],
    outlets: [2, 6],
    timeBudgetMs: 20_000,
);
$feedWatts = $meters[6][OutletMetric::Power->value];
```

A successful `getPower()` confirms communication even when it returns `null`. Invalid
arguments raise `InvalidArgumentException`. Use nonempty lists of the appropriate enums
and positive local outlet numbers. Omit the selection or use `null` for all outlets.
Duplicates are removed in first occurrence order. Keys are local outlet numbers and
the enum string values. For example, `OutletMetric::Current->value` is `current`.

**Counter continuity.** `getMetrics()` and `getOutletMetrics()` can span batches. Selecting
`Energy` and `EnergyStartTime` together returns the requested values without checking
continuity. A reset alone causes no error, flag or extra request. The caller evaluates
continuity. Use [telemetry](Telemetry.md) or a strict snapshot to check the shared outlet reset.

## Values and units

| Scope | Getters | DTO fields and units |
| --- | --- | --- |
| Both | `getName()`, `getPower()`, `getPeakPower()`, `getEnergy()` | `name`, `powerW`, `peakPowerW`, `energyKwh` |
| Device | `getApparentPower()`, `getPowerFactor()`, `getLoadStatus()`, `getOutletCount()` | `apparentPowerVa`, `powerFactor` as a ratio, `loadStatus` as `LoadStatus`, `outletCount` |
| Outlet | `getCurrent()`, `getState()`, `getOutletType()`, `getExternalLink()` | `currentA`, `state` as `PowerState`, `outletType`, `externalLink` |

Device energy comes from `rPDU2DeviceStatusEnergy` for the selected row on single- and
three-phase devices. PowerNet 4.6.1 has no separate phase kWh counter. Read `phaseCount`
in device status. Current is available for outlets. Peak and reset timestamps retain the
device's text and have no inferred time zone. See the [OID reference](APC_PDU_AP8XXX_OID_Reference.md).

`pduIndex` selects a device. `moduleId` is its user-defined MIB ID. `rowIndex` is a
table index and can be global. `number` is the local outlet address. `reportedNumber`
is the value read from the Number column.

## Choose a profile

```php
$identity = $pdu->getIdentity();
$counts = $pdu->getCapabilities();
$inventory = $pdu->getInventory(timeBudgetMs: 20_000);
$snapshot = $pdu->getSnapshot(timeBudgetMs: 30_000);
echo $inventory->outlets[5]->name ?? 'Unknown';
```

Identity keeps `serialNumber` and `nmcSerialNumber` separate alongside `modelNumber`
and `firmwareRevision`. Capabilities report `outletCount`, `meteredOutletCount` and
`switchedOutletCount`. Inventory checks the current count and reported positions, and
reads names, types, links and three thresholds per outlet. Device status and outlet
inventory expose `lowLoadThresholdW`, `nearOverloadThresholdW` and `overloadThresholdW`
as whole watts. A raw device threshold of 29 means 2900 W. An outlet threshold of 29 means 29 W.

A snapshot reads device status again and every outlet status, including hardware peaks.
It records UTC `startedAt` and `finishedAt`. An inconsistent shared reset check fails the
snapshot. For all batch selections, inventory, snapshots and telemetry, `timeBudgetMs`
is an optional positive budget including setup, capabilities, retries and repairs. A pending
system call can overrun it. Without a budget each attempt has its own timeout.

## Handle failures

| Situation | Explicit getter or selection | Aggregate DTO |
| --- | --- | --- |
| Zero watts or empty name | `0.0` or `''` | Same valid value |
| Unavailable device power factor, load code 5 or timestamp `notsupported` | `null` | `null` with no error |
| Zero switched outlets | `getState()` throws `UnsupportedOperationException` | `state` is `null`, `unsupportedMetrics` includes `OutletMetric::State` |
| Invalid value or missing expected OID after repair | `InvalidResponseException` | Strict reads throw. Partial telemetry keeps valid fields and reports errors. |
| Access denied | `AccessDeniedException` | Strict reads throw. Partial telemetry reports affected fields. |

Protocol errors extend `PduException`. `ConnectionException` identifies a connection
failure, `TimeoutException` an exhausted timeout or budget, and `AuthenticationException`
a confirmed authentication failure. Missing OIDs alone do not prove lack of support.
`InventoryMismatchException` reports conflicting counts or positions. Addressing and
authentication failures propagate even in partial mode. See [incomplete samples](Telemetry.md#when-a-sample-is-incomplete)
and [write failures](Control.md).
