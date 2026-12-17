# APC PDU

Read power, current and energy, inspect wiring and control outlets on APC AP8XXX rack PDUs over SNMPv1 or SNMPv3. Network Port Sharing (NPS) is supported.

## Install

Use PHP 8.2 or newer. Composer installs FreeDSx for SNMPv1 and SNMPv3.

```sh
composer require sunfoxcz/apc-pdu
```

Enable OpenSSL for SNMPv3 privacy.

## Try the API from the command line

Run `vendor/bin/apc-pdu` for help. In a source checkout, use `bin/apc-pdu` after
`composer install`. Help and version information work offline.

For SNMPv3, set `PDU_HOST`, `PDU_SNMP_USER` and `PDU_SNMP_AUTH_PASS` in your shell
or in a private, trusted `.env` file in the current directory. Exported values take
precedence. Set `PDU_SNMP_PRIV_PASS` to enable privacy. The CLI uses SHA and AES.
For SNMPv1, pass `--v1` and set `PDU_HOST` and `PDU_SNMP_COMMUNITY` (default `public`).

```sh
vendor/bin/apc-pdu identity
vendor/bin/apc-pdu capabilities
vendor/bin/apc-pdu status
vendor/bin/apc-pdu outlet 5 --pdu 2
vendor/bin/apc-pdu metrics power energy
vendor/bin/apc-pdu outlet-metrics 5 current state
vendor/bin/apc-pdu inventory
vendor/bin/apc-pdu snapshot
vendor/bin/apc-pdu telemetry 2 6
```

`--pdu` selects NPS row 1–4 (default 1). Outlet numbers start at 1 on each row.
Add `--help` to any command, for example `metrics --help` to list device metrics.
Detail views use PHP property names. Tables and metric selections include units.

`telemetry` samples all outlets unless you list specific numbers. Check both
completeness and [outlet reset status](docs/Telemetry.md#outlet-energy-resets)
before comparing energy counters. With `--allow-partial`, an incomplete sample prints
the available readings, reports failed metrics on stderr and exits with code 1.

Output is plain text in pipes. Use `--no-color` to disable terminal colors.
Exit codes are 0 for success, 1 for a runtime failure and 2 for invalid syntax.

### Switch an outlet or change settings

Use an account with write access. For example, to turn on outlet 5 on PDU 2 and
then check its state, run these commands individually.

```sh
vendor/bin/apc-pdu on 5 --pdu 2
vendor/bin/apc-pdu outlet-metrics 5 state --pdu 2
```

Each write prompts for confirmation and defaults to no. Check the host, PDU row and
outlet before confirming. For scripts, pass `--yes` (`-y`) to skip the prompt.
For outlet writes on rows 2–4 the CLI reads the total, switched and metered outlet
counts on the selected row and each preceding row. It stops if the counts cannot
be verified or differ. See [NPS addressing](docs/NpsOutletIndexing.md).

| Command | Effect |
| --- | --- |
| `on 5`, `off 5`, `reboot 5` | Switch outlet 5 immediately. Both `off` and `reboot` interrupt power. |
| `set-name 5 "Server A"` | Rename outlet 5. |
| `set-link 5 https://example.org` | Set the outlet's external link. |
| `set-threshold 5 low 10` | Set a threshold in whole watts. Choose `low`, `near-overload` or `overload`. |
| `reset device energy`, `reset device peak-power` | Reset the selected PDU's energy or peak power counter. |
| `reset outlets energy`, `reset outlets peak-power` | Reset that counter for **every outlet** on the selected PDU. |

Record the last reading before a reset. Each command sends at most one SET.
If confirmation is missing, the change may have taken effect. Check the state,
settings or counter before retrying. For a reboot, check the device event log.
See [write and reset behavior](docs/Control.md).

## Read one outlet

```php
<?php

declare(strict_types=1);

use Sunfox\ApcPdu\ApcPduClient;

require 'vendor/autoload.php';

$client = ApcPduClient::snmpV3(
    host: $host,
    username: $username,
    authPassphrase: $authPassphrase,
    privPassphrase: $privPassphrase,
    timeout: 3_000_000,
    retries: 0,
);
$watts = $client->pdu()->outlet(5)->getPower();
echo $watts === null ? 'Unavailable' : "$watts W";
```

Supply the connection variables from your configuration. For regular polls, reuse the selected PDU instance.

## Guides

- [Connect and address a PDU](docs/Connection.md)
- [Read metrics, status, inventory and snapshots](docs/Metrics.md)
- [Collect telemetry and handle gaps](docs/Telemetry.md)
- [Control outlets, configure alarms and reset counters](docs/Control.md)
- [Migrate from the previous API](docs/Migration.md)
- [Supported models, verification and development](docs/Development.md)
