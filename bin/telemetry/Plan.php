<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use InvalidArgumentException;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\Protocol\Snmp\ApcAp8xxxOidMap;

final class Plan
{
    public const PROFILES = ['states', 'power', 'telemetry', 'positions', 'wiring', 'outlets', 'snapshot'];
    public const LAYOUTS = ['rows', 'columns', 'bulk', 'single', 'probe', 'baseline'];
    public const OUTLETS = 24;
    private const TELEMETRY_DEVICE = [
        DeviceMetric::Power, DeviceMetric::Energy, DeviceMetric::EnergyStartTime,
        DeviceMetric::ApparentPower, DeviceMetric::PowerFactor,
    ];
    private const TELEMETRY_OUTLET = [
        OutletMetric::Power, OutletMetric::Current, OutletMetric::Energy, OutletMetric::State,
    ];

    /** @param array<string, array{DeviceMetric|OutletMetric, int}> $metrics @param list<Batch> $batches */
    private function __construct(
        public readonly array $metrics,
        public readonly array $batches,
        public readonly ?string $outletReset,
    ) {
    }

    public static function create(
        string $profile,
        string $layout,
        int $size,
        int $bulkColumns = 4,
        int $pdu = 1,
        bool $nativeBaseline = false,
    ): self {
        if (!in_array($profile, self::PROFILES, true) || !in_array($layout, self::LAYOUTS, true)) {
            throw new InvalidArgumentException('Unknown profile or layout.');
        }
        if ($size < 1 || $size > self::OUTLETS || !in_array($bulkColumns, [1, 2, 4], true)) {
            throw new InvalidArgumentException('Set --size to 1–24 and --bulk-columns to 1, 2 or 4.');
        }
        if ($layout === 'baseline' && $profile !== 'snapshot') {
            throw new InvalidArgumentException('The baseline layout requires --profile=snapshot.');
        }
        if ($layout === 'bulk' && !in_array($profile, ['states', 'power', 'telemetry'], true)) {
            throw new InvalidArgumentException('GETBULK supports the states, power and telemetry profiles.');
        }

        $device = match ($profile) {
            'snapshot' => DeviceMetric::cases(),
            'telemetry', 'positions', 'wiring' => self::TELEMETRY_DEVICE,
            default => [],
        };
        $outlets = match ($profile) {
            'states' => [OutletMetric::State],
            'power' => [OutletMetric::Power],
            'positions' => [...self::TELEMETRY_OUTLET, OutletMetric::Index],
            'wiring' => [...self::TELEMETRY_OUTLET, OutletMetric::Index, OutletMetric::Name],
            'outlets', 'snapshot' => array_values(array_filter(
                OutletMetric::cases(),
                static fn (OutletMetric $metric): bool => $metric !== OutletMetric::EnergyStartTime,
            )),
            default => self::TELEMETRY_OUTLET,
        };

        $map = new ApcAp8xxxOidMap();
        $metrics = [];
        foreach ($device as $metric) {
            $metrics[$map->deviceOid($metric, $pdu)] = [$metric, 0];
        }
        $deviceOids = array_keys($metrics);
        $rows = $columns = [];
        $numbers = $layout === 'probe' ? [1, 12, 24] : range(1, self::OUTLETS);
        foreach ($numbers as $number) {
            $index = $map->outletToSnmpIndex($pdu, $number, self::OUTLETS);
            foreach ($outlets as $metric) {
                $oid = $map->outletOid($metric, $index, $pdu);
                $metrics[$oid] = [$metric, $number];
                $rows[$number][] = $oid;
                $columns[$metric->value][] = $oid;
            }
        }
        $reset = null;
        if (in_array(OutletMetric::Energy, $outlets, true)) {
            $reset = $map->outletOid(OutletMetric::EnergyStartTime, 1, $pdu);
            $metrics[$reset] = [OutletMetric::EnergyStartTime, 0];
        }

        if ($layout === 'single') {
            return new self($metrics, [new Batch(array_keys($metrics))], $reset);
        }

        $batches = $deviceOids === [] ? [] : [new Batch($deviceOids)];
        switch ($layout) {
            case 'baseline':
            case 'rows':
                $rowsPerBatch = $layout === 'baseline' ? 1 : $size;
                foreach (array_chunk($rows, $rowsPerBatch) as $group) {
                    $oids = array_merge(...$group);
                    if ($reset !== null) {
                        if ($layout === 'baseline') {
                            $offset = array_search(OutletMetric::EnergyStartTime, OutletMetric::cases(), true);
                            array_splice($oids, (int) $offset, 0, [$reset]);
                        } else {
                            $oids[] = $reset;
                        }
                    }
                    $batches[] = new Batch($oids);
                }
                if ($nativeBaseline) {
                    $batches = self::singleOids($batches);
                }
                break;
            case 'probe':
                $batches = self::singleOids([new Batch(array_keys($metrics))]);
                break;
            case 'columns':
                $columnsPerBatch = $profile === 'telemetry' ? 2 : 1;
                foreach (array_chunk($columns, $columnsPerBatch) as $group) {
                    $batches[] = new Batch(array_merge(...$group));
                }
                break;
            case 'bulk':
                foreach (array_chunk($columns, $bulkColumns) as $group) {
                    for ($offset = 0; $offset < self::OUTLETS; $offset += $size) {
                        $repetitions = min($size, self::OUTLETS - $offset);
                        $roots = $oids = [];
                        foreach ($group as $column) {
                            $first = $column[0];
                            $root = substr($first, 0, (int) strrpos($first, '.'));
                            $start = ($pdu - 1) * self::OUTLETS + $offset;
                            $roots[] = $start === 0 ? $root : $root . '.' . $start;
                            array_push($oids, ...array_slice($column, $offset, $repetitions));
                        }
                        $batches[] = new Batch($oids, $roots, $repetitions);
                    }
                }
                break;
        }

        if ($reset !== null && in_array($layout, ['columns', 'bulk'], true)) {
            $batches[0] = new Batch([...$batches[0]->oids, $reset]);
            $last = array_key_last($batches);
            if ($batches[$last]->roots !== []) {
                $batches[] = new Batch([$reset]);
            } else {
                $batches[$last] = new Batch([...$batches[$last]->oids, $reset]);
            }
        }
        // Keep the two reset observations separate in the reference GET series.
        if ($reset !== null && $layout === 'probe') {
            array_unshift($batches, new Batch([$reset]));
        }
        return new self($metrics, $batches, $reset);
    }

    /** @param list<Batch> $batches @return list<Batch> */
    private static function singleOids(array $batches): array
    {
        $single = [];
        foreach ($batches as $batch) {
            foreach ($batch->oids as $oid) {
                $single[] = new Batch([$oid]);
            }
        }
        return $single;
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        $batches = $this->batches;
        $requests = array_map(fn (Batch $batch): array => $this->describeBatch($batch), $batches);
        $bulk = count(array_filter($batches, static fn (Batch $batch): bool => $batch->roots !== []));
        return [
            'unique_oids' => count($this->metrics),
            'planned_get' => count($batches) - $bulk,
            'planned_getbulk' => $bulk,
            'request_varbinds' => array_sum(array_column($requests, 'request_varbinds')),
            'expected_response_varbinds' => array_sum(array_column($requests, 'expected_response_varbinds')),
            'batches' => $requests,
        ];
    }

    /** @return array<string, mixed> */
    public function describeBatch(Batch $batch): array
    {
        $request = $batch->roots ?: $batch->oids;
        $typical = $long = $requestBytes = 0;
        foreach ($request as $oid) {
            $requestBytes += self::varbindBytes($oid, 0);
        }
        foreach ($batch->oids as $oid) {
            $metric = $this->metrics[$oid][0];
            $typical += self::varbindBytes($oid, $metric->isString() ? 24 : 2);
            $long += self::varbindBytes($oid, match ($metric) {
                DeviceMetric::Name, OutletMetric::Name, OutletMetric::ExternalLink => 255,
                default => $metric->isString() ? 32 : 4,
            });
        }
        // Illustrative envelope for SNMPv3 authPriv, including BER lengths and AES scoped PDU.
        return [
            'operation' => $batch->roots === [] ? 'GET' : 'GETBULK',
            'oids' => $request,
            'expected_oids' => $batch->oids,
            'max_repetitions' => $batch->repetitions,
            'request_varbinds' => count($request),
            'expected_response_varbinds' => count($batch->oids),
            'estimated_request_bytes' => 128 + $requestBytes,
            'estimated_response_bytes' => [128 + $typical, 128 + $long],
        ];
    }

    private static function varbindBytes(string $oid, int $valueLength): int
    {
        $oidLength = 0;
        // These OIDs start with 1.3, which BER packs into one octet.
        foreach (explode('.', substr($oid, 5)) as $arc) {
            $oidLength += (int) $arc >= 128 ? 2 : 1;
        }
        $contentLength = 2 + 1 + $oidLength + self::tlvBytes($valueLength);
        return self::tlvBytes($contentLength);
    }

    private static function tlvBytes(int $length): int
    {
        return $length + match (true) {
            $length < 128 => 2,
            $length <= 255 => 3,
            default => 4,
        };
    }
}
