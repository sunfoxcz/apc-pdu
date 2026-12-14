# APC PDU

Read power, current and energy, inspect wiring and control outlets on APC AP8XXX rack PDUs over SNMPv1 or SNMPv3. Network Port Sharing (NPS) is supported.

## Install

Use PHP 8.2 or newer. Install the library with FreeDSx 0.5.3 or later.

```sh
composer require sunfoxcz/apc-pdu freedsx/snmp
```

For the Native backend, enable `ext-snmp` and run `composer require sunfoxcz/apc-pdu`.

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

- [Connect, choose a backend and address a PDU](docs/Connection.md)
- [Read metrics, status, inventory and snapshots](docs/Metrics.md)
- [Collect telemetry and handle gaps](docs/Telemetry.md)
- [Control outlets, configure alarms and reset counters](docs/Control.md)
- [Migrate from the previous API](docs/Migration.md)
- [Supported models, verification and development](docs/Development.md)
