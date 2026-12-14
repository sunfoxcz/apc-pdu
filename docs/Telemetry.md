# Reading telemetry and handling gaps

Use `getTelemetry()` to collect a time series of power, current, switch states and
energy counters. One call reads one sample. Your application schedules the calls
and stores the results.

By default, an unresolved read error throws an exception. Use `allowPartial: true`
when individual readings are useful on their own. For example, if outlet 17 fails
to report current, you can still plot its power and keep the readings from the
other outlets. If a server draws power from two outlets and one power reading is
missing, leave a gap in the server total. Counting the missing feed as zero would
understate its power.

For a reading that requires every requested response, keep the default and check
that the specific values you need are available. For a detailed operational view
including names and hardware peaks, use `getSnapshot()`. Snapshots are always strict.

For a one-off reading of two feeds, you can limit the sample to those outlets.
This still checks their shared reset time.

```php
$feeds = $pdu->getTelemetry(outlets: [2, 6], includeDevice: false);
```

## Handling a sample

```php
use Sunfox\ApcPdu\PduException;

// $pdu is the result of $client->pdu().
try {
    $sample = $pdu->getTelemetry(allowPartial: true, timeBudgetMs: 20_000);
} catch (PduException $failure) {
    error_log($failure->getMessage());
    return;
}

foreach ($sample->errors as $error) {
    error_log(sprintf(
        'PDU %d, %s, %s failed (%s)',
        $error->pduIndex,
        $error->outletNumber === null ? 'device or shared data' : 'outlet ' . $error->outletNumber,
        $error->operation,
        $error->cause::class,
    ));
}

foreach ($sample->outlets as $number => $reading) {
    $power = $reading->powerW;
    echo $number . ' ' . ($power === null ? 'gap' : $power . ' W') . PHP_EOL;
}
```

`isComplete` is true exactly when `errors` is empty. Each `ReadError` identifies the
affected `metrics`, operation, PDU and optional outlet. Its `cause` is a
`PduException`. A single failure can affect several metrics. Inspect
`unsupportedMetrics` on each reading for known limitations of the device.

## When a sample is incomplete

Only `getTelemetry(allowPartial: true)` can return a sample with `isComplete = false`.
Each case below leaves at least one entry in `errors` after any permitted retries
and repairs. The default mode throws instead.

| What happened | Effect on the returned sample |
| --- | --- |
| One batch timed out | Missing values from that batch are `null`. |
| The connection dropped after some measurements arrived | Accepted values remain available. Missing and skipped readings are marked as errors. |
| The total `timeBudgetMs` ran out after some measurements arrived | Unfinished and unstarted readings, including reset checks, are marked as errors. |
| A response still lacks an expected OID after a targeted read | The missing metric is `null`. |
| A numeric metric returned invalid data | Only the affected value is `null` if the other values can be attributed reliably. |
| A switch returned an unknown state code | `state` is `null`. Do not treat it as off. |
| A response contains conflicting duplicates or the wrong instance | Values that cannot be matched reliably are marked as invalid. |
| The account cannot read a specific metric | The value is `null` and the error carries an `AccessDeniedException`. |
| A request still fails with `tooBig` after splitting | The unresolved values are `null`. |
| All measurements for an outlet failed | The outlet keeps its local number and its requested measurements are `null`. |
| All device measurements failed but outlet data arrived | The requested device object is present with missing measurements set to `null`. |
| A required outlet reset check failed | The readings remain available. Check `outletsResetStatus` before using the counters. |

**When partial mode still throws.** If a timeout, an exhausted time budget or a
connection failure stops the read before any valid measurement arrives, expect `TimeoutException` or
`ConnectionException`. A successful capabilities query or reset timestamp alone
does not count as a measurement. A valid zero or an off switch does.

Invalid arguments or configuration, a missing backend, confirmed authentication
failure, failure to obtain required capabilities, ambiguous addressing and a
detected inventory mismatch also throw. A timeout alone does not establish that
authentication failed.

## When a sample is complete

Each row assumes the rest of the requested data arrived successfully. These cases
also apply in strict mode. Check each value for `null` before using it.

| Situation | `isComplete` | `errors` | How to interpret the result |
| --- | --- | --- | --- |
| The device reports zero watts | `true` | `[]` | `powerW = 0.0` is a reading. |
| The device reports `-1` for power factor | `true` | `[]` | `powerFactor = null`. The device explicitly reported unavailability. |
| The device reports `notsupported` for a reset time | `true` | `[]` | The timestamp is `null`. |
| The PDU has no switched outlets | `true` | `[]` | `state = null` and `unsupportedMetrics` contains `OutletMetric::State`. |
| The caller chose `includeDevice: false` | `true` | `[]` | `device = null`. The shared outlet reset check still runs. |
| The caller requested only outlets 2 and 6 | `true` | `[]` | Only keys 2 and 6 are present. |
| Values for one reading came from different batches | `true` | `[]` | `measuredAt = null`. Use the timing of the relevant entry in `batches`. |
| A retry succeeded | `true` | `[]` | The failed attempt remains in the batch diagnostics. |
| A targeted read recovered every missing value | `true` | `[]` | Use the successful batch's time for the recovered values. |

A device's explicit unavailability marker produces `null` even for a direct getter.
If capabilities establish that the operation itself is unsupported, an explicit
request such as `$outlet->getState()` throws `UnsupportedOperationException`.

## Outlet energy resets

The PDU energy counter and the outlet counters have separate reset times. All
outlets on one PDU share a reset time. The library checks it during the sample.
The table assumes no unrelated errors.

| Outlet reset observations | `isComplete` | `errors` | `outletsResetStatus` |
| --- | --- | --- | --- |
| All required timestamps are valid and equal | `true` | `[]` | `Consistent` |
| Two valid timestamps differ | `true` | `[]` | `Changed` |
| Every check returns `notsupported` | `true` | `[]` | `Unavailable` |
| A valid timestamp and `notsupported` occur together without a proven change | `true` | `[]` | `Unverified` |
| A required check fails and no change is proven | `false` | One or more errors | `Unverified` |
| Two valid timestamps differ and another check fails | `false` | One or more errors | `Changed` |

The last two rows require partial mode. Only `Consistent` supplies a shared
`outletsEnergyStartTime`. Even a complete sample may span a reset. In that case,
keep the instantaneous watts, amps and switch states. The counters may refer to
different periods. The library leaves them available for diagnosis and lets you
decide whether to read them again.

Before subtracting counters across samples, check both samples for consistency,
matching meter identity and reset times, available values and a nondecreasing
counter. A reset between two individually consistent samples can still invalidate
the difference.

`getSnapshot()` throws if the reset changed or could not be verified. If all checks
explicitly report unavailability, the snapshot contains `null` outlet reset times.
`getMetrics()` and `getOutletMetrics()` return the requested values without checking
continuity, even when you request both energy and its reset time.

## Timing and recovery

Reuse one PDU instance across polls. The first call can include a capabilities GET.
The series starts at `startedAt` and ends at `finishedAt` in UTC. Use monotonic
`durationMs` for elapsed time. The positive `timeBudgetMs` includes setup, discovery,
repairs and retries. The library skips attempts that cannot fit. A system call in
progress can overrun the deadline.

Each batch records its UTC interval, midpoint (`measuredAt`), duration, requested
fields, accepted fields and any failure. A field pairs its metric with a local
`outletNumber` or null for device and shared data. Use the accepted fields to find
the time of a recovered reading. When several batches supply a reading, its own
`measuredAt` is null. For example, to align two feeds by power measurement time:

```php
use Sunfox\ApcPdu\OutletMetric;

$powerTimes = [];
foreach ($sample->batches as $batch) {
    foreach ($batch->accepted as $field) {
        if ($field->metric === OutletMetric::Power) {
            $powerTimes[$field->outletNumber] = $batch->measuredAt;
        }
    }
}
```

The telemetry profile omits names, thresholds and peaks. On the AP8653 the
[measured batch layouts](Backend_benchmark.md#how-the-requests-were-grouped)
use two 12-row GETBULKs with FreeDSx SNMPv3 and six four-outlet GETs with Native.
Sparse selections and SNMPv1 use specific GETs. The library repairs missing
responses once, splits oversized batches and retries only a failed transient
request. A failed final check never restarts the entire series.
