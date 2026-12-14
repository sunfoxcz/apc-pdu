<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Benchmark;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\ConfiguredProvider;
use Sunfox\ApcPdu\Protocol\Property;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\Protocol\ReadOptions;

/** Count actual provider calls, including retries, without recording any measured values. */
final class Probe implements ConfiguredProvider
{
    public array $calls = [];
    public array $unique = [];

    public function __construct(
        private readonly ?ConfiguredProvider $provider,
        private readonly ReadOptions $options,
        private int $remaining,
        private readonly float $deadline,
    ) {
    }

    public function getHost(): string
    {
        return $this->provider?->getHost() ?? 'simulation.invalid';
    }

    public function readOptions(): ReadOptions
    {
        return $this->options;
    }

    public function lastRequests(): array
    {
        return $this->provider?->lastRequests() ?? [null, null];
    }

    public function read(ReadBatch $batch): array
    {
        $start = hrtime(true);
        if ($this->remaining-- <= 0 || $start + $this->options->timeoutMicros * 1000 > $this->deadline) {
            throw new CliError('Benchmark budget exhausted.');
        }
        foreach ($batch->fields as $field) {
            $this->unique[$field->metric::class . $field->label()] = true;
        }
        try {
            return $this->provider?->read($batch) ?? $this->simulate($batch);
        } finally {
            [$data, $discovery] = $this->lastRequests();
            $this->calls[] = [
                'operation' => $batch->operation, 'requested' => count($batch->fields),
                'bulkRows' => $batch->bulkRows, 'durationMs' => (hrtime(true) - $start) / 1e6,
                'dataRequests' => $data, 'discoveryRequests' => $discovery,
            ];
        }
    }

    private function simulate(ReadBatch $batch): array
    {
        $values = [];
        foreach ($batch->fields as $field) {
            $metric = $field->metric;
            $values[] = match ($metric) {
                DeviceMetric::OutletCount, Property::MeteredOutletCount, Property::SwitchedOutletCount => 24,
                OutletMetric::ReportedNumber => $field->outletNumber,
                DeviceMetric::LoadStatus => LoadStatus::Normal,
                OutletMetric::State => PowerState::Off,
                default => $metric->isString() ? 'example' : ($metric->isInteger() ? 1 : 0.0),
            };
        }
        return $values;
    }
}
