# SNMPv3 backend benchmark on the APC AP8653

Revision `e4e3721` recorded the telemetry results below. The current benchmark supports
FreeDSx and Native. The Binary results are included for historical comparison.

We wanted to poll all 24 outlets once a minute while keeping the number of requests low
and reading the outlets close together in time. A fast poll is useful only if it covers
every outlet. We compared SNMPv3 backends and batch sizes to find a way to meet all three goals.

**For this workload, start with FreeDSx and two GETBULK requests covering 12 outlets each.**
Reuse one session per PDU for the whole sample, set a 3-second timeout and disable retries.
Across four AP8653 units polled in parallel, this took a median of **3.902 seconds** per round.
Native with four outlets per GET also returned every reading, with a median of **4.122 seconds**.
For reads that include names and links, see the separate
[inventory and snapshot measurements](#inventory-and-snapshot-gets-on-one-ap8653).

## Backends and workload

| Benchmark backend | Implementation | Version tested |
| --- | --- | --- |
| FreeDSx (`freedsx`) | [FreeDSx/SNMP](https://github.com/FreeDSx/SNMP), a pure PHP client installed via Composer as `freedsx/snmp` | 0.5.3 |
| Native (`native`) | [PHP SNMP extension](https://www.php.net/manual/en/book.snmp.php) (`ext-snmp`), using [SNMP::get](https://www.php.net/manual/en/snmp.get.php) with an array of OIDs | 8.2.36 |
| Binary (`binary`) | Net-SNMP command-line tools [snmpget](https://www.net-snmp.org/docs/man/snmpget.html) and [snmpbulkget](https://www.net-snmp.org/docs/man/snmpbulkget.html) | 5.9.4.pre2 |

We used PHP 8.2.36, SNMPv3 `authPriv` with SHA and AES, and Network Port Sharing row 1.
The `bin/benchmark-telemetry` command now runs the library profiles.
The historical trials below predate automatic capability discovery. Add one three-OID GET
to the first sample on a new instance. These timings do not measure the new release.

Each sample covers **102 distinct object identifiers (OIDs)**.

- Five device readings cover active power (W), energy (kWh), device energy reset time,
  apparent power (VA) and power factor.
- Each of 24 outlets contributes power (W), current (A), energy (kWh) and switch state.
- One timestamp records the last energy reset shared by all outlets. We read it repeatedly
  to check that the outlet counters stayed on the same measurement baseline.

## Four PDUs in parallel

We ran six pairs of rounds, alternating which backend went first. Each round started
one fresh PHP process per PDU. The four processes ran concurrently, with each process
sending its requests in sequence. Each sample had a 20-second budget, a 3-second timeout
and no retries or follow-up requests for missing values.

| Strategy | Complete samples | Median round | Slowest round | Median per PDU | Median reading span per PDU |
| --- | ---: | ---: | ---: | ---: | ---: |
| FreeDSx, four columns × 12 outlets | 24/24 | 3.902 s | 4.130 s | 2.959 s | 2.091 s |
| Native, four outlets per GET | 24/24 | 4.122 s | 4.253 s | 4.016 s | 3.131 s |

A round runs from the first sample start to the last sample completion, including session
setup and excluding container and PHP startup. The reading span estimates the gap between
the first and last readings on one PDU using client-side timing.

FreeDSx finished first in five of six pairs. Its median round was 5.3% shorter.
All 48 samples covered every expected OID and had matching outlet reset timestamps.
The comparison measures the combined effect of client and batch layout. Six pairs give
limited evidence about long-term reliability or performance with other sets of metrics.

## How the requests were grouped

FreeDSx used one SNMPv3 discovery exchange per fresh session and four data requests.
Each GETBULK used four columns, zero non-repeaters and 12 maximum repetitions.

| Request | Readings | Values returned |
| --- | --- | ---: |
| GET | Five device readings and the shared outlet reset time | 6 |
| GETBULK | Power, current, energy and switch state for outlets 1–12 | 48 |
| GETBULK | The same columns starting after row 12, covering outlets 13–24 | 48 |
| GET | Shared outlet reset time again | 1 |

Native used `max_oids=24` and made seven PHP calls. The first read the five device OIDs.
Each of the next six read 16 metrics for four outlets plus the shared reset timestamp.
This accounts for 107 returned values compared with 103 for FreeDSx. We did not capture
network traffic, so PHP call counts cannot establish the number of packets sent.

## Choosing a batch size and timeout

On one AP8653 we tried three GETBULK sizes with the same four columns. Each time below
covers one sample attempt, including the two GETs. We did not test Binary in the four-PDU
comparison.

| Outlets per GETBULK | GETBULK calls | Outlet values returned by each backend | FreeDSx | Binary |
| ---: | ---: | ---: | ---: | ---: |
| 6 | 4 | 96/96 | 2.583 s | 3.921 s |
| 12 | 2 | 96/96 | 2.595 s | 3.750 s |
| 24 | 1 | 52/96 | 2.500 s | 2.702 s |

**Check the returned OIDs even when the request succeeds.** With 24 repetitions, both
clients received only outlets 1–13 in each column. The missing 44 values took four extra
GETs to recover in a separate trial. The 12-outlet batches gave complete coverage in
fewer calls. The observed cutoff applies to this request on the tested device.

A one-second timeout proved too short for some reads. One FreeDSx request for 12 outlets
timed out at that setting. With a three-second timeout, **12 consecutive samples taken
one minute apart** on one PDU were complete without retries. The median was 3.435 s,
the slowest sample took 4.431 s and the longest individual GETBULK took 2.552 s.
Native also completed 20/20 single-PDU samples with a three-second timeout and no retries
(median 3.348 s). These separate runs used different sampling schedules.

## Inventory and snapshot GETs on one AP8653

**Start with four outlets per inventory GET and two per snapshot GET.** Both backends
returned every expected value for all 24 outlets with these sizes. Longer names and
links increase the encoded response size, so the 48 values per telemetry GETBULK
are a poor sizing rule for these profiles.

On 2026-12-14 we used a temporary read-only probe with the benchmark transports at
revision `94077ea`. We tested the planned OID groups directly, ahead of the public
`getInventory()` and `getSnapshot()` methods. The AP8653 ran rPDU firmware 7.1.4
on NPS row 1 with 24 metered and switched outlets. We used PHP 8.2.36, SNMPv3
`authPriv` with SHA and AES, a three-second timeout and zero retries.

- Inventory requested the reported number, name, receptacle type, external link and
  three load thresholds per outlet. The first batch also checked the outlet count.
- Snapshot requested all 17 device metrics separately, then 13 status metrics per
  outlet plus the shared outlet energy reset time once per batch.

### Response sizes

Using FreeDSx 0.5.3, we increased each group one outlet at a time starting at outlet 1.
Each inventory trial included the count. Sizes are encoded SNMP messages measured
before decoding, excluding UDP and IP headers.

| Outlets | Inventory OIDs | Inventory response | Snapshot outlet OIDs | Snapshot outlet response |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 8 | 339 B | 14 | 533 B |
| 2 | 15 | 536 B | 27 | 900 B |
| 3 | 22 | 729 B | 40 | 1,268 B |
| 4 | 29 | 918 B | 53 | FreeDSx runtime exception |
| 5 | 36 | 1,111 B | — | — |
| 6 | 43 | 1,304 B | — | — |
| 7 | 50 | `tooBig` (121 B, zero values) | — | — |

Only the inventory failure confirmed `tooBig`. The snapshot exception left the cause
undetermined. The largest complete responses give a lower bound on what this device
can return. The exact byte limit remains unknown.

### Coverage across all 24 outlets

Each row shows one complete pass. We checked the exact OID set, parsed the readings,
verified outlet numbers and compared the repeated reset times. Each pass used a
session warmed by a separate three-OID capabilities GET. Calls and summed read times
exclude that GET, discovery and the 300 ms pauses between calls. Snapshot totals
include the device GET (567 B on FreeDSx). The size ranges cover outlet batches only.

| Backend | Profile | Outlets per batch | PHP calls | Values returned | Outlet responses | Read time |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| FreeDSx | Inventory | 6 | 4 | 169 | 1,271–1,304 B | 3.286 s |
| FreeDSx | Inventory | 4 | 6 | 169 | 890–918 B | 2.254 s |
| FreeDSx | Snapshot | 3 | 9 | 337 | 1,257–1,268 B | 6.789 s |
| FreeDSx | Snapshot | 2 | 13 | 341 | 895–907 B | 8.160 s |
| Native, `max_oids=29` | Inventory | 4 | 6 | 169 | — | 3.234 s |
| Native, `max_oids=29` | Snapshot | 2 | 13 | 341 | — | 6.751 s |
| Native, `max_oids=24` | Inventory | 3 | 8 | 169 | — | 2.908 s |
| Native, `max_oids=24` | Snapshot | 1 | 25 | 353 | — | 9.111 s |

All snapshots covered 330 distinct OIDs. Smaller batches repeat the shared reset
check more often. Native response sizes and packet counts were unavailable. With
`max_oids=24`, a separate four-outlet inventory run stopped on the first 29-OID call
with a timeout or connection error. The cause is unknown.

The longest observed name was 9 bytes and the longest link was 23 bytes. At four
and two outlets respectively, the largest responses were 386 B and 361 B smaller
than the largest successful responses for each profile. This leaves room for longer
strings but cannot guarantee success for every configuration. Keep coverage checks
and choose smaller groups when planning future requests if the agent reports `tooBig`.

## Running the comparison

Run `composer install` in the repository root with development dependencies enabled.
Composer loads the benchmark classes from `tools/telemetry/` through `autoload-dev`.
Enable `ext-snmp` for Native runs.
Each command reads one authorized AP8653. Review the target and request load first.
For a preview without network access, replace `--live` with `--dry-run`.

Set `PDU_HOST` and `PDU_BENCHMARK_APPROVED_HOST` to the same approved IPv4 address
in the process environment. Supply `PDU_SNMP_USER`, `PDU_SNMP_AUTH_PASS` and
`PDU_SNMP_PRIV_PASS` through the environment as well. The script does not load `.env`
itself. Use `--allow-bulk` only if GETBULK is authorized.

```sh
php bin/benchmark-telemetry --live --backend=freedsx --allow-bulk \
  --timeout=3 --retries=0 --call-budget=5 --seconds=20

php bin/benchmark-telemetry --live --backend=native \
  --timeout=3 --retries=0 --call-budget=8 --seconds=20
```

The call budget limits adapter attempts including capabilities and retries.
For a second sample on the same instance add `--warm` and allow at least 9 calls
for FreeDSx or 15 for Native. A dry run uses simulated metrics. Its durations do
not estimate device performance. In live FreeDSx runs, `dataRequests` and
`discoveryRequests` count entries into the send path. Native exposes neither count.
Use `--profile=inventory`, `--profile=identity` or `--profile=snapshot` for separate trials.

An in-flight request can finish after the time
budget expires. Check the JSONL output for coverage and reset consistency before
comparing timings. Exclude incomplete samples from totals that require all outlets.

## Earlier SNMPv3 timings on the AP8653

Revision `7323758` reported these results for the earlier version of `bin/benchmark`.
The outlet reads have since changed. The SSH client supported only a subset of metrics,
so it could not run the full status tests.

| Operation | Native | Binary | FreeDSx | SSH |
|-----------|--------|--------|---------|-----|
| Single device metric | 128 ms | 69 ms | 73 ms | 905 ms |
| Device metrics (batch) | 1.26 s | 200 ms | 215 ms | N/A |
| Single outlet metric | 62 ms | 65 ms | 233 ms | 904 ms |
| Outlet metrics (batch) | 1.09 s | 213 ms | 229 ms | N/A |
| All 24 outlets | 25.82 s | 7.07 s | 7.45 s | N/A |
| Full PDU status | 54.74 s | 16.64 s | 13.72 s | N/A |
