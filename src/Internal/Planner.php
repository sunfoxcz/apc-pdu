<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Internal;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\Protocol\Field;
use Sunfox\ApcPdu\Protocol\ReadBatch;

/** @internal */
final readonly class Planner
{
    public function __construct(private int $index, private int $bulkRows)
    {
    }

    public function device(string $operation, array $metrics): ReadBatch
    {
        return new ReadBatch($this->index, $operation, array_map(static fn($m) => new Field($m), $metrics));
    }

    /**
     * @param list<int> $numbers
     * @param list<OutletMetric> $metrics
     * @return list<ReadBatch>
     */
    public function plan(
        string $operation,
        int $count,
        array $numbers,
        array $metrics,
        bool $includeDevice = false,
        bool $checkCount = false,
    ): array {
        $reset = OutletMetric::EnergyStartTime;
        $checkReset = in_array($reset, $metrics, true);
        $columns = array_values(array_filter($metrics, static fn($m) => $m !== $reset));
        $bulk = $operation === 'telemetry' && $this->bulkRows > 0 && count($numbers) > 1
            && $numbers === range($numbers[0], end($numbers)) && $columns !== [];
        $batches = [];
        if ($checkCount && $numbers === []) {
            $batches[] = $this->device($operation, [DeviceMetric::OutletCount]);
        }
        if ($operation === 'snapshot') {
            $batches[] = $this->device($operation, Profiles::DEVICE);
        } elseif ($includeDevice || $bulk) {
            $device = $includeDevice ? Profiles::DEVICE_SAMPLE : [];
            if ($bulk && $checkReset) {
                $device[] = $reset;
            }
            $batches[] = $this->device($operation, $device);
        }

        $size = match ($operation) {
            'snapshot' => 2,
            'inventory' => 4,
            'telemetry' => $bulk ? $this->bulkRows : 4,
            default => max(1, intdiv(24 - (int) $checkReset, max(1, count($columns)))),
        };
        // One explicit selection of the shared timestamp needs just one observation.
        $repeat = in_array($operation, ['telemetry', 'snapshot'], true);
        foreach (array_chunk($numbers, $size) as $i => $group) {
            $fields = $i === 0 && $checkCount ? [new Field(DeviceMetric::OutletCount)] : [];
            foreach ($group as $number) {
                foreach ($columns as $metric) {
                    $fields[] = new Field($metric, $number);
                }
            }
            if (!$bulk && $checkReset && ($repeat || $i === 0)) {
                $fields[] = new Field($reset);
            }
            if ($fields !== []) {
                $batches[] = new ReadBatch($this->index, $operation, $fields, $count, $bulk ? count($group) : 0);
            }
        }
        if ($bulk && $checkReset) {
            $batches[] = $this->device($operation, [$reset]);
        }
        return $batches;
    }
}
