# APC PDU Library

PHP library for reading data from APC PDU AP8XXX series via SNMP (v1 and v3)
or SSH with Network Port Sharing support.

## Requirements

- PHP 8.2+
- One of the following backends:
  - `ext-snmp` - PHP SNMP extension (for Native client)
  - `net-snmp` - System package (for Binary client)
  - `freedsx/snmp` 0.5.3 or later (for the FreeDSx client)
  - `ext-ssh2` - PHP SSH2 extension (for SSH client)

## Installation

```bash
composer require sunfoxcz/apc-pdu
```

## Usage

### SNMPv1 Connection

```php
use Sunfox\ApcPdu\ApcPduFactory;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;

$pdu = ApcPduFactory::snmpV1('192.168.1.100', 'public');
```

### SNMPv3 Connection

```php
$pdu = ApcPduFactory::snmpV3(
    '192.168.1.100',
    'monitor',
    'AuthPassphrase',
    'PrivPassphrase'
);
```

SNMPv3 privacy requires an authentication passphrase. The FreeDSx backend accepts
algorithm names case-insensitively and throws `PduException` for unsupported algorithms.

### Client Implementations

The library provides multiple SNMP client implementations with automatic discovery:

| Method | Description | Dependencies |
|--------|-------------|--------------|
| `snmpV1()` / `snmpV3()` | **Auto-detects** best available client | Any of the below |
| `snmpV1Binary()` / `snmpV3Binary()` | Uses the `snmpget` binary via shell | `net-snmp` package |
| `snmpV1FreeDsx()` / `snmpV3FreeDsx()` | Uses the FreeDSx SNMP library | `freedsx/snmp` composer package |
| `snmpV1Native()` / `snmpV3Native()` | Uses PHP's native SNMP functions | `ext-snmp` |
| `ssh()` | Uses SSH/CLI interface | `ext-ssh2` |

#### Automatic Client Discovery

The `snmpV1()` and `snmpV3()` methods automatically detect and use the best
available SNMP client in priority order:

1. **Binary** - Most efficient batch operations (`net-snmp` package)
2. **FreeDSx** - Efficient batch operations, pure PHP (`freedsx/snmp`)
3. **Native** - Fallback, slower batch operations (`ext-snmp`)

If no client is available, a `NoSnmpClientAvailableException` is thrown.

```php
// Auto-detect best available client (recommended)
$pdu = ApcPduFactory::snmpV3($host, $user, $authPass, $privPass);

// Or explicitly choose a specific client:

// Binary - requires net-snmp package (apt install snmp)
$pdu = ApcPduFactory::snmpV3Binary($host, $user, $authPass, $privPass);

// FreeDSx - pure PHP, no extensions required (composer require freedsx/snmp)
$pdu = ApcPduFactory::snmpV3FreeDsx($host, $user, $authPass, $privPass);

// Native - requires ext-snmp PHP extension
$pdu = ApcPduFactory::snmpV3Native($host, $user, $authPass, $privPass);

// SSH - uses CLI commands over SSH (requires ext-ssh2)
$pdu = ApcPduFactory::ssh($host, $sshUser, $sshPass);
```

The SNMP factories accept a timeout in microseconds and a retry count for reads.
For example, use the following to make a single attempt per read.

```php
$pdu = ApcPduFactory::snmpV3($host, $user, $authPass, $privPass, timeout: 1000000, retries: 0);
```

By default, the clients allow three retries. FreeDSx retries connection failures only.
A write timeout leaves the outcome uncertain, so the clients do not retry timed-out
SET requests. Check the actual state or counter before repeating a command.

### Performance Comparison

For once-per-minute polling, see the [AP8653 telemetry benchmark](docs/Backend_benchmark.md)
for batch sizes, sample completeness and timings across four PDUs.

Historical results for SNMPv3 on an AP8653. The outlet benchmarks have since changed to read the current API.

| Operation | Native | Binary | FreeDSx | SSH |
|-----------|--------|--------|---------|-----|
| Single device metric | 128 ms | 69 ms | 73 ms | 905 ms |
| Device metrics (batch) | 1.26 s | 200 ms | 215 ms | N/A* |
| Single outlet metric | 62 ms | 65 ms | 233 ms | 904 ms |
| Outlet metrics (batch) | 1.09 s | 213 ms | 229 ms | N/A* |
| All 24 outlets | 25.82 s | 7.07 s | 7.45 s | N/A* |
| Full PDU status | 54.74 s | 16.64 s | 13.72 s | N/A* |

*SSH uses an interactive shell which adds latency. It supports only a limited
set of metrics (Power, Energy, ApparentPower, PowerFactor, Current, Name) and
cannot retrieve full device/outlet status. Partial status objects use `-1` for
missing power, peak power, apparent power, power factor, energy, current and
power thresholds. A measured zero is preserved. Outlet readings require a success
response from the CLI. If every requested metric fails, SSH throws `PduException`.

**Recommendations:**
- **Native**: Good for simple single-metric queries, requires `ext-snmp`
- **Binary**: Best batch performance, requires `net-snmp` system package
- **FreeDSx**: Best for full status dumps, pure PHP with no extension dependencies
- **SSH**: Alternative when SNMP is unavailable, limited metrics support

Run `bin/benchmark` to compare performance on your system. Use `--ssh` flag to
include SSH in the comparison.

### Device-Level Metrics

```php
// Get individual metrics (PDU 1 is default)
$power = $pdu->getDevice(DeviceMetric::Power);           // Returns watts
$peak = $pdu->getDevice(DeviceMetric::PeakPower);        // Returns watts
$energy = $pdu->getDevice(DeviceMetric::Energy);         // Returns kWh
$name = $pdu->getDevice(DeviceMetric::Name);             // Returns string
$loadStatus = $pdu->getDevice(DeviceMetric::LoadStatus); // Returns int (1=LowLoad, 2=Normal, 3=NearOverload, 4=Overload, 5=NotSupported)
$apparentPower = $pdu->getDevice(DeviceMetric::ApparentPower);  // Returns VA
$powerFactor = $pdu->getDevice(DeviceMetric::PowerFactor);      // Returns ratio (0.0-1.0)

// Get all device metrics at once as DTO
$device = $pdu->getDeviceStatus();
echo $device->powerW;           // Current power in watts
echo $device->peakPowerW;       // Peak power in watts
echo $device->energyKwh;        // Total energy in kWh
echo $device->name;             // Device name
echo $device->loadStatus->name; // LoadStatus enum (LowLoad, Normal, NearOverload, Overload, NotSupported)
echo $device->apparentPowerVa;  // Apparent power in VA
echo $device->powerFactor;      // Power factor (0.0-1.0)
echo $device->outletCount;      // Number of outlets
echo $device->phaseCount;       // Number of phases
```

### Outlet-Level Metrics

```php
// Arguments are outlet number first, then PDU index
$socket = $pdu->getOutlet(5, 1);
$name = $socket->getName();
$power = $socket->getPower();
$current = $socket->getCurrent();
$energy = $socket->getEnergy();
$state = $socket->getState(); // PowerState enum

// Get all metrics for one outlet as DTO
$outlet = $socket->getStatus();
echo $outlet->name;          // Outlet name
echo $outlet->index;         // Outlet index
echo $outlet->state->name;   // PowerState enum (Off, On, Unknown)
echo $outlet->currentA;      // Current in amps
echo $outlet->powerW;        // Power in watts
echo $outlet->peakPowerW;    // Peak power in watts
echo $outlet->energyKwh;     // Energy in kWh
echo $outlet->outletType;    // Outlet type (e.g., "IEC C13")

// Get all outlets for a PDU
$outlets = $pdu->getAllOutlets(1);
```

### Outlet Control (Write Operations)

```php
use Sunfox\ApcPdu\OutletCommand;

// Get an outlet object for control operations
$outlet = $pdu->getOutlet(5, 1);  // PDU 1, Outlet 5

// Power control
$outlet->setState(OutletCommand::On);      // Turn on
$outlet->setState(OutletCommand::Off);     // Turn off
$outlet->setState(OutletCommand::Reboot);  // Reboot (off then on)

// Configuration
$outlet->setName('Web Server');
$outlet->setExternalLink('https://example.com/server1');

// Power thresholds (in Watts)
$outlet->setLowLoadThreshold(10);
$outlet->setNearOverloadThreshold(400);
$outlet->setOverloadThreshold(500);
```

### Device Reset Operations

```php
// Reset device-level counters
$pdu->resetDevicePeakPower(1);   // Reset peak power to current load
$pdu->resetDeviceEnergy(1);      // Reset energy meter to zero

// Reset all outlet counters
$pdu->resetOutletsPeakPower(1);  // Reset all outlets peak power
$pdu->resetOutletsEnergy(1);     // Reset all outlets energy meters
```

### Complete Status

```php
// Get complete status for one PDU
$pduInfo = $pdu->getPduInfo(1);
echo $pduInfo->pduIndex;
echo $pduInfo->device->powerW;
foreach ($pduInfo->outlets as $outlet) {
    echo $outlet->name . ': ' . $outlet->powerW . 'W';
}

// Read up to four PDUs, stopping at the first device error
$status = $pdu->getFullStatus();
```

`getPduInfo()` skips outlets that fail to respond. Check the returned outlet keys
before treating the result as complete. A device error ends `getFullStatus()` early,
so an empty array can also mean the first PDU was unreachable.

### Network Port Sharing (NPS)

When multiple PDUs are daisy-chained (up to 4 PDUs supported), specify the PDU index
as the second parameter of `getDevice()` and `getOutlet()`:

```php
use Sunfox\ApcPdu\DeviceMetric;

// PDU 1 (Host) - default when no index specified
$hostPower = $pdu->getDevice(DeviceMetric::Power);
$hostPower = $pdu->getDevice(DeviceMetric::Power, 1);  // Explicit

// PDU 2 (Guest)
$guest1Power = $pdu->getDevice(DeviceMetric::Power, 2);

// PDU 3 and 4 (additional guests)
$guest2Power = $pdu->getDevice(DeviceMetric::Power, 3);
$guest3Power = $pdu->getDevice(DeviceMetric::Power, 4);

// Get all metrics for specific PDU
$device = $pdu->getDeviceStatus(2);  // All metrics for PDU 2
```

### Testing Connection

```php
if ($pdu->testConnection()) {
    echo "PDU is reachable";
}
```

## Available Metrics

### Device Metrics (DeviceMetric)

| Metric | Unit | Description |
|--------|------|-------------|
| ModuleIndex | - | SNMP table row index |
| PduIndex | - | User-defined numeric PDU ID from the Module column |
| Name | string | Device name |
| LoadStatus | LoadStatus | Load status (LowLoad, Normal, NearOverload, Overload, NotSupported) |
| Power | W | Current power consumption |
| PeakPower | W | Peak power since last reset |
| PeakPowerTimestamp | datetime | When peak power occurred |
| PeakPowerStartTime | datetime | When peak power tracking started (last reset) |
| Energy | kWh | Total energy since last reset |
| EnergyStartTime | datetime | When energy tracking started (last reset) |
| ApparentPower | VA | Apparent power |
| PowerFactor | ratio | Power factor (0.0-1.0) |
| OutletCount | - | Number of outlets |
| PhaseCount | - | Number of phases |
| LowLoadThreshold | 0.1 kW | Low power draw alarm threshold |
| NearOverloadThreshold | 0.1 kW | Near-overload power threshold |
| OverloadRestriction | 0.1 kW | Overload power threshold (legacy API name) |

Unsupported device readings return `-1` for power, peak power, apparent power, power factor and energy.
SNMP returns these three device thresholds as integers in tenths of a kilowatt.
For example, `29` means 2.9 kW. A value of `-1` indicates an unsupported threshold.
See the [AP8XXX OID reference](docs/APC_PDU_AP8XXX_OID_Reference.md) for the underlying SNMP objects.

### Outlet Metrics (OutletMetric)

| Metric | Unit | Description |
|--------|------|-------------|
| ModuleIndex | - | SNMP table row index |
| PduIndex | - | User-defined numeric PDU ID from the Module column |
| Name | string | Outlet name/label |
| Index | int | Outlet index |
| State | PowerState | Power state (Off, On, Unknown) |
| Current | A | Current draw |
| Power | W | Power consumption |
| PeakPower | W | Peak power |
| PeakPowerTimestamp | datetime | When peak power occurred |
| PeakPowerStartTime | datetime | When peak power tracking started (last reset) |
| Energy | kWh | Total energy |
| EnergyStartTime | datetime | When energy tracking started (last reset)* |
| OutletType | string | Outlet type (e.g., "IEC C13") |
| ExternalLink | string | External link URL |

*Note: `EnergyStartTime` for outlets is shared across all outlets on a PDU (comes from
device-level `rPDU2DeviceStatusOutletsEnergyStartTime` OID). When you reset an outlet's
energy, all outlets share the same start time.

### Enums

```php
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\OutletCommand;

// LoadStatus values
LoadStatus::LowLoad;      // 1
LoadStatus::Normal;       // 2
LoadStatus::NearOverload; // 3
LoadStatus::Overload;     // 4
LoadStatus::NotSupported; // 5

// PowerState values
PowerState::Off; // 1
PowerState::On;  // 2
PowerState::Unknown; // -1 when the switch state is unavailable

// OutletCommand values (for write operations)
OutletCommand::On;     // 1
OutletCommand::Off;    // 2
OutletCommand::Reboot; // 3
```

## Tested Devices

- APC AP8653 (Metered by Outlet with Switching)
- Rack PDU FW: 7.1.4
- APC OS: 7.1.2

## Development

### Updating PowerNet OIDs

The SNMP providers use `ApcAp8xxxOidMap` to map public metrics and write operations to
`Rpdu2Oid` cases. The map handles table indices and unit conversions. The generator also
exports the legacy `rPDU` branch as `RpduOid`. Both enums are internal and ship with the
library. Reading a PDU requires only the generated PHP files.

Run these commands from the repository root to regenerate both enums from
[PowerNet MIB 4.6.1](docs/powernet461.mib) or check the current files without writing them.

```bash
php bin/generate-mib-enums
php bin/generate-mib-enums --check
vendor/bin/phpunit --testsuite Unit
```

For a new release, place the MIB in `docs/` and update the default filename in
`bin/generate-mib-enums`. You can also pass a MIB path as the last argument to either command.
Review changes in `src/Protocol/Snmp/Mib/` against the [OID reference](docs/APC_PDU_AP8XXX_OID_Reference.md).
Check the object counts and numeric OIDs in the tests before committing the MIB and both enums together.
Keep numeric expectations independent of the generated code.

### Running Tests with Docker

```bash
# Run unit tests without device credentials
docker compose run --rm unit

# Run PHPStan analysis
docker compose run --rm phpstan

# Run PSR-12 coding style check
docker compose run --rm phpcs

# Auto-fix PSR-12 violations
docker compose run --rm phpcbf

# Only for live checks, configure .env using .env.example and review the target first
docker compose run --rm integration

# Run benchmark (requires real PDU)
docker compose run --rm php bin/benchmark --help
```

### Without Docker

```bash
composer install
composer test
```

## License

MIT License. See [LICENSE](LICENSE) for details.
