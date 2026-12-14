<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

use Sunfox\ApcPdu\Dto\DeviceStatus;
use Sunfox\ApcPdu\Dto\PduCapabilities;
use Sunfox\ApcPdu\Dto\PduIdentity;
use Sunfox\ApcPdu\Dto\PduInventory;
use Sunfox\ApcPdu\Dto\PduSnapshot;
use Sunfox\ApcPdu\Dto\PduTelemetry;
use Sunfox\ApcPdu\Internal\DeviceContext;
use Sunfox\ApcPdu\Internal\Profiles;
use Sunfox\ApcPdu\Internal\Readings;
use Sunfox\ApcPdu\Internal\Series;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;
use Sunfox\ApcPdu\Protocol\Reset;

final readonly class ApcPdu
{
    private DeviceContext $context;
    public bool $supportsWriting;

    /** @internal Use ApcPduClient::pdu(). */
    public function __construct(ProtocolProviderInterface $provider, public int $index)
    {
        $this->context = new DeviceContext($provider, $index);
        $this->supportsWriting = $this->context->supportsWriting;
    }

    public function outlet(int $number): ApcPduOutlet
    {
        return new ApcPduOutlet($this->context, $number);
    }

    /** @return array<int, ApcPduOutlet> */
    public function outlets(): array
    {
        $handles = [];
        foreach ($this->context->positions(null, new Series($this->context)) as $number) {
            $handles[$number] = $this->outlet($number);
        }
        return $handles;
    }

    public function getCapabilities(): PduCapabilities
    {
        return $this->context->capabilities(new Series($this->context));
    }

    public function getIdentity(): PduIdentity
    {
        $series = new Series($this->context);
        $series->run([$this->context->planner->device('identity', Profiles::IDENTITY)]);
        return new PduIdentity($this->index, ...$series->device);
    }

    /**
     * Selections may span batches. Even Energy with EnergyStartTime does not check continuity
     * or flag resets. Check continuity yourself.
     *
     * @param list<DeviceMetric> $metrics
     * @return array<value-of<DeviceMetric>, float|int|string|LoadStatus|null>
     */
    public function getMetrics(array $metrics, ?int $timeBudgetMs = null): array
    {
        $series = new Series($this->context, $timeBudgetMs);
        $metrics = DeviceContext::selection($metrics, DeviceMetric::class);
        $series->run([$this->context->planner->device('deviceMetrics', $metrics)]);
        return array_replace(array_fill_keys(array_column($metrics, 'value'), null), $series->device);
    }

    /**
     * Selections may span batches. Even Energy with EnergyStartTime does not check continuity
     * or flag resets. Use getTelemetry() or getSnapshot() to check the shared outlet reset.
     *
     * @param list<OutletMetric> $metrics
     * @param list<int>|null $outlets
     * @return array<int, array<value-of<OutletMetric>, float|int|string|PowerState|null>>
     */
    public function getOutletMetrics(array $metrics, ?array $outlets = null, ?int $timeBudgetMs = null): array
    {
        return Readings::selection($this->context, $metrics, $outlets, $timeBudgetMs);
    }

    public function getStatus(): DeviceStatus
    {
        $series = new Series($this->context);
        $series->run([$this->context->planner->device('deviceStatus', Profiles::DEVICE)]);
        return Readings::deviceStatus($this->index, $series);
    }

    public function getInventory(?int $timeBudgetMs = null): PduInventory
    {
        $series = new Series($this->context, $timeBudgetMs);
        $cached = $this->context->loaded();
        $numbers = $this->context->positions(null, $series);
        $metrics = $this->context->supported(Profiles::INVENTORY, $series);
        $series->run($this->context->planner->plan(
            'inventory',
            count($numbers),
            $numbers,
            $metrics,
            checkCount: $cached,
        ));
        $outlets = [];
        foreach ($numbers as $number) {
            $outlets[$number] = Readings::inventory($this->index, $number, $series);
        }
        return new PduInventory($this->index, $outlets);
    }

    public function getSnapshot(?int $timeBudgetMs = null): PduSnapshot
    {
        $series = new Series($this->context, $timeBudgetMs);
        $numbers = $this->context->positions(null, $series);
        $metrics = $this->context->supported(Profiles::OUTLET, $series);
        $series->run($this->context->planner->plan('snapshot', count($numbers), $numbers, $metrics));
        $outlets = [];
        foreach ($numbers as $number) {
            $outlets[$number] = Readings::outletStatus($this->index, $number, $series);
        }
        return new PduSnapshot(
            $this->index,
            Readings::deviceStatus($this->index, $series),
            $outlets,
            $series->startedAt,
            $series->clock->now(),
        );
    }

    /** @param list<int>|null $outlets */
    public function getTelemetry(
        ?array $outlets = null,
        bool $includeDevice = true,
        bool $allowPartial = false,
        ?int $timeBudgetMs = null,
    ): PduTelemetry {
        $series = new Series($this->context, $timeBudgetMs, $allowPartial);
        $numbers = $this->context->positions($outlets, $series);
        $metrics = $this->context->supported([...Profiles::OUTLET_SAMPLE, OutletMetric::EnergyStartTime], $series);
        $series->run($this->context->planner->plan(
            'telemetry',
            $this->context->count($series),
            $numbers,
            $metrics,
            $includeDevice,
        ));
        $readings = [];
        foreach ($numbers as $number) {
            $readings[$number] = Readings::outletTelemetry($number, $series);
        }
        return new PduTelemetry(
            $this->index,
            $includeDevice ? Readings::deviceTelemetry($series) : null,
            $readings,
            $series->startedAt,
            $series->clock->now(),
            $series->duration(),
            $series->batches,
            $series->errors,
            $series->resetTime(),
            $series->resetStatus(),
        );
    }

    public function getName(): ?string
    {
        return $this->getMetrics([DeviceMetric::Name])[DeviceMetric::Name->value];
    }

    public function getPower(): ?float
    {
        return $this->getMetrics([DeviceMetric::Power])[DeviceMetric::Power->value];
    }

    public function getPeakPower(): ?float
    {
        return $this->getMetrics([DeviceMetric::PeakPower])[DeviceMetric::PeakPower->value];
    }

    public function getEnergy(): ?float
    {
        return $this->getMetrics([DeviceMetric::Energy])[DeviceMetric::Energy->value];
    }

    public function getLoadStatus(): ?LoadStatus
    {
        return $this->getMetrics([DeviceMetric::LoadStatus])[DeviceMetric::LoadStatus->value];
    }

    public function getApparentPower(): ?float
    {
        return $this->getMetrics([DeviceMetric::ApparentPower])[DeviceMetric::ApparentPower->value];
    }

    public function getPowerFactor(): ?float
    {
        return $this->getMetrics([DeviceMetric::PowerFactor])[DeviceMetric::PowerFactor->value];
    }

    public function getOutletCount(): ?int
    {
        return $this->getMetrics([DeviceMetric::OutletCount])[DeviceMetric::OutletCount->value];
    }

    public function resetPeakPower(): void
    {
        $this->context->writer()->reset($this->index, Reset::PeakPower);
    }

    public function resetEnergy(): void
    {
        $this->context->writer()->reset($this->index, Reset::Energy);
    }

    public function resetOutletsPeakPower(): void
    {
        $this->context->writer()->reset($this->index, Reset::OutletsPeakPower);
    }

    public function resetOutletsEnergy(): void
    {
        $this->context->writer()->reset($this->index, Reset::OutletsEnergy);
    }
}
