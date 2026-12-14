# APC PDU library

`sunfoxcz/apc-pdu` supports APC AP8XXX rack PDUs over SNMPv1 and SNMPv3.
The reference device is an AP8653 with 24 outlets (21 C13 and 3 C19), rPDU firmware 7.1.4 and APC OS 7.1.2.

## Development

- Use English throughout the project, including documentation, examples, comments, PHPDoc, tests, CLI output,
  exception messages and all identifiers (classes, methods, parameters, variables, constants and enum cases).
- Keep compatibility with PHP 8.2 and later. Use strict types, PSR-12 and PHPStan level 5.
- Composer maps `Sunfox\ApcPdu\` to `src/`. Keep public API examples in [README.md](README.md) in sync with changes.
- Keep the SNMP backends optional. Automatic selection tries FreeDSx, then the native PHP extension.
  FreeDSx requires `freedsx/snmp` 0.5.3 or later.
- Use `master` for the main branch. Explain the reason for behavior changes in commits.

## Checks

Run from the repository root with Composer dependencies installed. These checks require no device credentials.

```sh
php bin/generate-mib-enums --check
vendor/bin/phpunit --testsuite Unit
composer phpstan
composer phpcs
```

For a focused test, pass its file to PHPUnit, e.g. `vendor/bin/phpunit tests/Unit/Protocol/Snmp/ApcAp8xxxOidMapTest.php`.
Run `bin/test-matrix` to test every PHP version in CI locally with Docker Compose.
Use `docker compose run --rm unit` for PHP 8.2 or prefix it with `PHP_VERSION=8.6` to select a version.
Keep the versions in `bin/test-matrix` and `.github/workflows/ci.yml` in sync.
Run `docker compose run --rm phpstan` and `docker compose run --rm phpcs` for the other checks.
The default PHPUnit suite is `Unit`.

## API and protocols

- Use `ApcPduClient::snmpV1()` or `snmpV3()`. Pass `backend: SnmpBackend::FreeDsx` or
  `SnmpBackend::Native` to reproduce a backend issue. Use `fromProvider()` for tests.
- Select an NPS row with `$client->pdu(2)`. Use `$pdu->getStatus()` for the device and
  `$pdu->outlet(5)->getStatus()` for outlet 5. Selection is local. `outlets()` returns handles.
- Keep the capability cache on one PDU instance, shared with its outlets. Never assume a count.
  A changed count invalidates the instance. Never cache measurements.
- Keep profiles explicit in `src/Internal/Profiles.php`. Use `DeviceMetric` and `OutletMetric`.
  Keep protocol adapters under `src/Protocol/` and protocol errors under `PduException`.
- Only `getTelemetry(allowPartial: true)` can return incomplete data. Check both completeness and reset
  status. Keep coverage checks, the budget and retries in the shared read path. Send SET only once.

## PowerNet MIB and SNMP

Use the [AP8XXX OID reference](docs/APC_PDU_AP8XXX_OID_Reference.md) and [PowerNet MIB](docs/powernet461.mib)
to verify the object, table, access, units and index for each operation.

- Map AP8XXX metrics and writes to named `Rpdu2Oid` cases in `src/Protocol/Snmp/ApcAp8xxxOidMap.php`.
  `RpduOid` covers the legacy branch. Keep numeric OID expectations independent in tests.
- Regenerate both enums with `php bin/generate-mib-enums`. Never hand-edit `src/Protocol/Snmp/Mib/`.
  When replacing the MIB, update the generator's default path and documentation, review the generated diff,
  and verify the counts and indented declarations in `MibEnumTest`. Include the source MIB and both enums together.
- Network Port Sharing uses PDU rows 1–4 and one-based outlet numbers.
  Calculate the global index with `outletToSnmpIndex()` using the discovered outlet count on the selected row.
  With 24 outlets, outlet 5 on PDU 2 has index 29. The shared outlet energy reset time uses device row 2.
- Keep single and batch reads consistent across both SNMP versions through `SnmpResponseParser`.
  Device power and apparent power scale by 10 to W and VA. Divide power factor by 100.
  Divide energy by 10 for kWh and outlet current by 10 for A. The library treats outlet power as W.
  Multiply device thresholds by 100 for W. Outlet thresholds already use W.
- Convert documented unavailable markers to `null` before scaling. Unknown codes and missing expected
  responses are errors. Preserve zero and empty strings. Never interpret a missing state as off.
  Metered outlet state describes load. Switched status uses 1 for off and 2 for on.
  Immediate commands use 1 for on and 2 for off.

## Live devices

Use mocks for routine development, especially for writes and resets. A reset changes the measurement baseline.
If a reset receives no confirmation, verify the counter before retrying.

For an authorized live check, review the target and operations first. Keep credentials in the ignored local
`.env` using `.env.example` as a template. Never overwrite an existing configuration or log secrets.
On the reference AP8653, use specific SNMP GETs for diagnosis. Subtree walks have been unreliable.
The tested SNMPv3 profile uses SHA authentication and AES privacy.

`docker compose run --rm integration` runs the hardware suite. Both `bin/benchmark` and
`bin/benchmark-telemetry --live` perform real reads.
