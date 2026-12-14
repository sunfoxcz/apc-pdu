# Models, verification and development

The target is the APC AP8XXX family. The reference AP8653 has 21 C13 outlets and
three C19 outlets, rPDU firmware 7.1.4 and APC OS 7.1.2. Historical SNMPv3 trials
used SHA/AES on row 1. See [benchmark results and limitations](Backend_benchmark.md).
The automated suite simulates NPS, different counts, both SNMP versions, malformed
responses, timeouts and writes. Simulations do not establish live support for other
models, mixed chains or firmware versions.

## Run checks from the repository root

```sh
composer install
php bin/generate-mib-enums --check
vendor/bin/phpunit --testsuite Unit
composer phpstan
composer phpcs
bin/test-matrix
php bin/benchmark-telemetry --dry-run --warm
```

PHP 8.2 through 8.6 run in Docker Compose and CI. The default suite needs no credentials.
Compose uses the prebuilt `sunfoxcz/php` CLI images with Composer included.
Use `docker compose run --rm unit` for 8.2 or `PHP_VERSION=8.6 docker compose run --rm unit`
for 8.6. Each unit run installs dependencies in a temporary workspace and reuses the Composer cache.
Keep the matrix and CI versions aligned. Use strict types, PSR-12 and PHPStan level 5.

The [OID reference](APC_PDU_AP8XXX_OID_Reference.md) and [PowerNet MIB](powernet461.mib)
define object access, units and indexing. Update the generator path when replacing the MIB,
then run `php bin/generate-mib-enums`. Review both generated enums, counts, indented
declarations and independent numeric expectations. Commit the MIB and both enums together.
Never edit the generated classes directly.

## Custom providers

Use `ApcPduClient::fromProvider($provider)` for a custom adapter.
`ProtocolProviderInterface::getHost()` must be local. `read(ReadBatch $batch)`
receives a selected `pduIndex`, an operation and a list of typed fields. Each field
pairs a `DeviceMetric`, `OutletMetric` or `Protocol\Property` with an optional local
`outletNumber`. Shared outlet reset observations have no outlet number.

Return values in public units and types keyed by field offset. Return explicit `null`
for documented unavailability, return a `PduException` for a failed field, or throw one for
a failed batch. A missing offset is a read error. The three capability fields are
`DeviceMetric::OutletCount`, `Property::MeteredOutletCount` and `Property::SwitchedOutletCount`.
For example, this adapter handles capabilities and a switch-state query.

```php
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Property;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\UnsupportedOperationException;

$provider = new class implements ProtocolProviderInterface {
    public function getHost(): string
    {
        return 'example.invalid';
    }

    public function read(ReadBatch $batch): array
    {
        $values = [];
        foreach ($batch->fields as $i => $field) {
            $values[$i] = match ($field->metric) {
                DeviceMetric::OutletCount, Property::MeteredOutletCount, Property::SwitchedOutletCount => 8,
                OutletMetric::State => PowerState::Off,
                default => throw new UnsupportedOperationException(),
            };
        }
        return $values;
    }
};
$state = ApcPduClient::fromProvider($provider)->pdu()->outlet(5)->getState();
```

Implement `WritableProtocolProviderInterface` to provide `reset()` and `writeOutlet()`.
`ConfiguredProvider` supplies read timeouts, retries, a clock, optional bulk sizing
and observed send counts. The common reader owns [batch retries](Connection.md).

## Before deployment

Review an approved target and workload before running live operations. Keep credentials
in a local ignored `.env` based on `.env.example`. Never overwrite local configuration.
`docker compose run --rm integration` performs real reads. Both `bin/benchmark` and
`bin/benchmark-telemetry --live` contact devices. Simulate all writes and resets.

Run [the production profiles](Backend_benchmark.md#running-the-benchmark) with FreeDSx.
Compare the first three-OID capabilities GET with subsequent samples on the same instance.
Include setup and discovery for fresh cron processes. Measure completeness, duration, spread,
errors and repeated concurrent polling. Verify identity, long strings and snapshot coverage
separately. Record actual models, firmware, row topology and trial duration. A short trial
cannot establish long-term reliability.
