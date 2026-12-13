<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Snmp\ApcAp8xxxOidMap;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpResponseParser;

final class Runner
{
    private readonly SnmpResponseParser $parser;
    private readonly ApcAp8xxxOidMap $map;
    private int $connectionFailures = 0;
    private ?string $stop = null;

    /** @param Closure(Batch): Reply $read */
    public function __construct(
        private readonly Closure $read,
        private int $callsLeft,
        private readonly int $deadline,
        private readonly int $connectionRetries = 0,
    ) {
        $this->parser = new SnmpResponseParser();
        $this->map = new ApcAp8xxxOidMap();
    }

    /** @phpstan-impure */
    public function stopReason(): ?string
    {
        if ($this->stop !== null) {
            return $this->stop;
        }
        if ($this->callsLeft === 0) {
            return 'call-budget';
        }
        return hrtime(true) >= $this->deadline ? 'time-budget' : null;
    }

    /**
     * @param (Closure(Closure(Batch): array<string, string>): void)|null $baseline
     * @return array<string, mixed>
     */
    public function run(
        Plan $plan,
        bool $repair,
        int $repairSize,
        int $started,
        string $startedAt,
        ?Closure $baseline = null,
    ): array {
        $attempts = $values = $times = $resetReads = $primaryMissing = $anomalies = [];
        $runBatch = function (Batch $batch) use (
            $plan,
            $repair,
            $repairSize,
            $started,
            $baseline,
            &$attempts,
            &$values,
            &$times,
            &$resetReads,
            &$primaryMissing,
            &$anomalies,
        ): array {
            if ($this->stopReason() !== null) {
                throw new PduException('The call or time budget ran out.');
            }
            $result = $this->attempt($plan, $batch, 'planned', $attempts, $started);
            $primaryMissing = array_merge($primaryMissing, $result['missing']);
            $anomalies = array_merge($anomalies, $result['anomalies']);
            $this->accept($result, $plan, $batch, $values, $times, $resetReads);

            $missing = $result['missing'];
            if ($baseline !== null) {
                if ($missing !== [] || $result['anomalies'] !== []) {
                    throw new PduException('The baseline read returned an incomplete batch.');
                }
                return $result['raw'];
            }
            if ($result['status'] === ReadStatus::TooBig && $batch->roots === [] && count($missing) > 1) {
                $this->split($plan, $missing, $attempts, $values, $times, $resetReads, $anomalies, $started);
                // Stop the series before another batch of the same or greater size.
                $this->stop ??= 'tooBig';
            } elseif (
                $repair && $batch->roots !== [] && $missing !== []
                && in_array($result['status'], [ReadStatus::Ok, ReadStatus::TooBig], true)
            ) {
                $bulkTooBig = $result['status'] === ReadStatus::TooBig;
                $size = $bulkTooBig ? min($repairSize, 4) : $repairSize;
                foreach (array_chunk($missing, $size) as $oids) {
                    if ($this->stopReason() !== null) {
                        break;
                    }
                    $get = new Batch($oids);
                    $result = $this->attempt($plan, $get, 'bulk-repair', $attempts, $started);
                    $anomalies = array_merge($anomalies, $result['anomalies']);
                    $this->accept($result, $plan, $get, $values, $times, $resetReads);
                    if ($result['status'] === ReadStatus::TooBig) {
                        $this->stop ??= 'tooBig';
                    }
                }
                if ($bulkTooBig) {
                    $this->stop ??= 'tooBig';
                }
            } elseif ($result['status'] === ReadStatus::TooBig) {
                $this->stop ??= 'tooBig';
            }
            return [];
        };
        try {
            if ($baseline !== null) {
                $baseline($runBatch);
            } else {
                foreach ($plan->batches as $batch) {
                    if ($this->stopReason() !== null) {
                        break;
                    }
                    $runBatch($batch);
                }
            }
        } catch (PduException) {
            $anomalies[] = 'baseline-aborted';
        }

        $missing = array_keys(array_diff_key($plan->metrics, $values));
        $resetValues = array_values(array_filter($resetReads, static fn (?string $value): bool => $value !== null));
        $requiredResets = count(array_filter(
            $plan->batches,
            static fn (Batch $batch): bool => in_array($plan->outletReset, $batch->oids, true),
        ));
        $reset = match (true) {
            $plan->outletReset === null => 'not-requested',
            count(array_unique($resetValues)) > 1 => 'changed',
            count($resetValues) < $requiredResets => 'unverified',
            in_array(strtolower($resetValues[0] ?? ''), ['', 'notsupported'], true) => 'unavailable',
            $requiredResets === 1 => 'single-observation',
            default => 'consistent',
        };

        $unavailable = [];
        foreach ($values as $oid => $value) {
            $metric = $plan->metrics[$oid][0];
            if (
                ($metric->isString() && is_string($value) && strtolower($value) === 'notsupported')
                || ($metric instanceof DeviceMetric && !$metric->isString() && (float) $value === -1.0)
                || ($metric === OutletMetric::State && $value === PowerState::Unknown->value)
                || ($metric === DeviceMetric::LoadStatus && $value === LoadStatus::NotSupported->value)
            ) {
                $unavailable[] = $oid;
            }
        }

        $ends = array_column($attempts, 'finished_ms');
        $finished = hrtime(true);
        $get = array_values(array_filter($attempts, static fn (array $a): bool => $a['operation'] === 'GET'));
        $bulk = array_values(array_filter($attempts, static fn (array $a): bool => $a['operation'] === 'GETBULK'));
        return [
            'started_at' => $startedAt,
            'finished_at' => self::utc(),
            'duration_ms' => ($finished - $started) / 1e6,
            'first_request_ms' => $attempts[0]['duration_ms'] ?? null,
            'later_request_ms' => array_column(array_slice($attempts, 1), 'duration_ms'),
            'sample_spread_ms' => $times === [] ? null : max($times) - min($times),
            'outlet_metric_spread_ms' => self::outletSpread($plan, $times),
            'last_request_finished_ms' => $ends === [] ? null : max($ends),
            'coverage_complete' => $missing === [],
            'primary_coverage_complete' => $missing === [] && $primaryMissing === [],
            'complete' => $missing === [] && $anomalies === [] && !in_array($reset, ['changed', 'unverified'], true),
            'missing_oids' => $missing,
            'anomalies' => $anomalies,
            'primary_missing_oids' => array_values(array_unique([...$primaryMissing, ...$missing])),
            'unavailable_oids' => $unavailable,
            'measurements' => self::measurements($plan, $values),
            'outlet_reset' => $reset,
            'stop' => $this->stopReason(),
            'php_calls' => count($attempts),
            'get_calls' => count($get),
            'getbulk_calls' => count($bulk),
            'observed_data_get' => self::sumObserved($get, 'observed_data_requests'),
            'observed_data_getbulk' => self::sumObserved($bulk, 'observed_data_requests'),
            'requested_varbinds_at_client' => array_sum(array_column($attempts, 'requested_varbinds')),
            'returned_varbinds_at_client' => array_sum(array_column($attempts, 'returned_varbinds')),
            'application_connection_retries' => count(array_filter(
                $attempts,
                static fn (array $attempt): bool => $attempt['reason'] === 'connection-retry',
            )),
            'network' => [
                'messages' => null,
                'discovery_sends_at_client' => self::sumObserved($attempts, 'discovery_sends_at_client'),
                'time_sync' => null, 'request_bytes' => null,
                'response_bytes' => null, 'fragments' => null, 'backend_retries' => null,
            ],
            'attempts' => $attempts,
        ];
    }

    /**
     * @param list<array<string, mixed>> $attempts
     * @return array{
     *   status: ReadStatus, values: array<string, float|int|string>, missing: list<string>,
     *   anomalies: list<string>, midpoint: float, raw: array<string, string>
     * }
     */
    private function attempt(Plan $plan, Batch $batch, string $reason, array &$attempts, int $started): array
    {
        $remaining = $this->connectionRetries;
        $failures = 0;
        do {
            $this->callsLeft--;
            $utcStart = self::utc();
            $before = hrtime(true);
            $reply = ($this->read)($batch);
            $after = hrtime(true);
            $utcEnd = self::utc();
            [$values, $missing, $anomalies, $raw] = $this->validate($plan, $batch, $reply);
            $midpoint = (($before - $started) + ($after - $started)) / 2e6;
            $attempts[] = [
                'operation' => $batch->roots === [] ? 'GET' : 'GETBULK',
                'reason' => $reason,
                'started_at' => $utcStart,
                'finished_at' => $utcEnd,
                'duration_ms' => ($after - $before) / 1e6,
                'finished_ms' => ($after - $started) / 1e6,
                'midpoint_ms' => $midpoint,
                'status' => $reply->status->value,
                'observed_data_requests' => $reply->dataRequests,
                'discovery_sends_at_client' => $reply->discoveryRequests,
                'requested_varbinds' => count($batch->roots ?: $batch->oids),
                'returned_varbinds' => count($reply->bindings),
                'covered_oids' => array_keys($values),
                'missing_oids' => $missing,
                'anomalies' => $anomalies,
            ];
            $failures += (int) ($reply->status === ReadStatus::Connection);
            $reason = 'connection-retry';
        } while ($reply->status === ReadStatus::Connection && $remaining-- > 0 && $this->stopReason() === null);

        $this->connectionFailures = $reply->status === ReadStatus::Connection
            ? $this->connectionFailures + $failures
            : 0;
        if ($reply->status === ReadStatus::Security || $this->connectionFailures >= 2) {
            $this->stop = $reply->status->value;
        }

        return [
            'status' => $reply->status, 'values' => $values, 'missing' => $missing,
            'anomalies' => $anomalies, 'midpoint' => $midpoint, 'raw' => $raw,
        ];
    }

    /**
     * @return array{array<string, float|int|string>, list<string>, list<string>, array<string, string>}
     */
    private function validate(Plan $plan, Batch $batch, Reply $reply): array
    {
        $expected = array_fill_keys($batch->oids, true);
        $values = $rawByOid = $seen = [];
        $anomalies = $reply->anomalies;
        if ($reply->status !== ReadStatus::Ok) {
            return [$values, $batch->oids, $anomalies, $rawByOid];
        }

        foreach ($reply->bindings as [$oid, $raw]) {
            $oid = '.' . ltrim($oid, '.');
            if (preg_match('/^\.\d+(?:\.\d+)+$/D', $oid) !== 1) {
                $anomalies[] = 'invalid-oid';
                continue;
            }
            if (!isset($expected[$oid])) {
                $anomalies[] = 'unexpected:' . $oid;
                continue;
            }
            if (isset($seen[$oid])) {
                unset($values[$oid]);
                $anomalies[] = 'duplicate:' . $oid;
                continue;
            }
            $seen[$oid] = true;
            if ($raw === null) {
                $anomalies[] = 'exception:' . $oid;
                continue;
            }
            [$metric, $number] = $plan->metrics[$oid];

            try {
                $value = $this->parser->parseMetric($metric, $raw, $this->map);
            } catch (PduException) {
                $anomalies[] = 'invalid-value:' . $oid;
                continue;
            }
            if (is_float($value) && !is_finite($value)) {
                $anomalies[] = 'invalid-value:' . $oid;
                continue;
            }
            if ($metric === OutletMetric::Index && $value !== $number) {
                $anomalies[] = 'outlet-number-mismatch:' . $oid;
                continue;
            }
            if ($metric === OutletMetric::State) {
                $value = (PowerState::tryFrom((int) $value) ?? PowerState::Unknown)->value;
            }
            $values[$oid] = $value;
            $rawByOid[$oid] = $raw;
        }

        return [$values, array_keys(array_diff_key($expected, $values)), $anomalies, $rawByOid];
    }

    /**
     * @param array{values: array<string, float|int|string>, midpoint: float} $result
     * @param array<string, float|int|string> $values
     * @param array<string, float> $times
     * @param list<?string> $resetReads
     */
    private function accept(
        array $result,
        Plan $plan,
        Batch $batch,
        array &$values,
        array &$times,
        array &$resetReads,
    ): void {
        foreach ($result['values'] as $oid => $value) {
            if ($oid !== $plan->outletReset || !isset($times[$oid])) {
                $times[$oid] = $result['midpoint'];
            }
            $values[$oid] = $value;
        }
        if ($plan->outletReset !== null && in_array($plan->outletReset, $batch->oids, true)) {
            $value = $result['values'][$plan->outletReset] ?? null;
            $resetReads[] = $value === null ? null : (string) $value;
        }
    }

    /**
     * @param list<string> $oids
     * @param list<array<string, mixed>> $attempts
     * @param array<string, float|int|string> $values
     * @param array<string, float> $times
     * @param list<?string> $resetReads
     * @param list<string> $anomalies
     */
    private function split(
        Plan $plan,
        array $oids,
        array &$attempts,
        array &$values,
        array &$times,
        array &$resetReads,
        array &$anomalies,
        int $started,
    ): void {
        foreach (array_chunk($oids, (int) ceil(count($oids) / 2)) as $part) {
            if ($this->stopReason() !== null) {
                return;
            }
            $batch = new Batch($part);
            $result = $this->attempt($plan, $batch, 'tooBig-split', $attempts, $started);
            $anomalies = array_merge($anomalies, $result['anomalies']);
            if ($result['status'] === ReadStatus::TooBig && count($part) > 1) {
                $this->split($plan, $part, $attempts, $values, $times, $resetReads, $anomalies, $started);
            } else {
                $this->accept($result, $plan, $batch, $values, $times, $resetReads);
            }
        }
    }

    /** @param list<array<string, mixed>> $attempts */
    private static function sumObserved(array $attempts, string $key): ?int
    {
        $counts = array_column($attempts, $key);
        return in_array(null, $counts, true) ? null : array_sum($counts);
    }

    /**
     * @param array<string, float|int|string> $values
     * @return array<string, array{metric: string, outlet: int, value: float|int, unit: string}>
     */
    private static function measurements(Plan $plan, array $values): array
    {
        $measurements = [];
        foreach ($values as $oid => $value) {
            [$metric, $outlet] = $plan->metrics[$oid];
            if (is_string($value)) {
                continue;
            }
            $measurements[$oid] = [
                'metric' => $metric->value, 'outlet' => $outlet, 'value' => $value, 'unit' => $metric->unit(),
            ];
        }
        return $measurements;
    }

    /** @param array<string, float> $times @return array<int, float> */
    private static function outletSpread(Plan $plan, array $times): array
    {
        $outlets = $spread = [];
        foreach ($times as $oid => $time) {
            [$metric, $outlet] = $plan->metrics[$oid];
            if (in_array($metric, [OutletMetric::Power, OutletMetric::Current, OutletMetric::State], true)) {
                $outlets[$outlet][] = $time;
            }
        }
        foreach ($outlets as $outlet => $observations) {
            if (count($observations) === 3) {
                $spread[$outlet] = max($observations) - min($observations);
            }
        }
        ksort($spread);
        return $spread;
    }

    public static function utc(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }
}
