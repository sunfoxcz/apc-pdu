<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit;

use Closure;
use Sunfox\ApcPdu\DeviceMetric as D;
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\OutletMetric as O;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\ConfiguredProvider;
use Sunfox\ApcPdu\Protocol\Property;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\Protocol\ReadOptions;

final class FakeProvider implements ConfiguredProvider
{
    /** @var list<ReadBatch> */
    public array $reads = [];
    public ?Closure $respond = null;

    public function __construct(
        public ?int $count = 24,
        public ReadOptions $options = new ReadOptions(),
    ) {
    }

    public function getHost(): string
    {
        return 'test.invalid';
    }

    public function readOptions(): ReadOptions
    {
        return $this->options;
    }

    public function lastRequests(): array
    {
        return [null, null];
    }

    public function read(ReadBatch $batch): array
    {
        $this->reads[] = $batch;
        $result = [];
        foreach ($batch->fields as $i => $field) {
            $metric = $field->metric;
            $result[$i] = match ($metric) {
                D::OutletCount, Property::MeteredOutletCount, Property::SwitchedOutletCount => $this->count,
                D::ModuleId, O::ModuleId => 77,
                D::RowIndex => $batch->pduIndex,
                O::RowIndex => ($batch->pduIndex - 1) * $this->count + $field->outletNumber,
                O::ReportedNumber => $field->outletNumber,
                O::State => PowerState::Off,
                D::LoadStatus => LoadStatus::Normal,
                O::Name, D::Name => '',
                default => $metric->isString() ? 'time' : ($metric->isInteger() ? 1 : 0.0),
            };
        }
        return $this->respond === null ? $result : ($this->respond)($batch, $result, count($this->reads));
    }
}
