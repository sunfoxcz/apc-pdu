<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

use Sunfox\ApcPdu\Dto\OutletStatus;
use Sunfox\ApcPdu\Internal\DeviceContext;
use Sunfox\ApcPdu\Internal\Profiles;
use Sunfox\ApcPdu\Internal\Readings;
use Sunfox\ApcPdu\Internal\Series;

final readonly class ApcPduOutlet
{
    public int $pduIndex;
    public bool $supportsWriting;

    /** @internal Use ApcPdu::outlet(). */
    public function __construct(private DeviceContext $context, public int $number)
    {
        $context->checkNumber($number);
        $this->pduIndex = $context->index;
        $this->supportsWriting = $context->supportsWriting;
    }

    /**
     * Selections may span batches. Even Energy with EnergyStartTime does not check continuity
     * or flag resets. Use getTelemetry() or getSnapshot() on the PDU to check the shared reset.
     *
     * @param list<OutletMetric> $metrics
     * @return array<value-of<OutletMetric>, float|int|string|PowerState|null>
     */
    public function getMetrics(array $metrics, ?int $timeBudgetMs = null): array
    {
        return Readings::selection($this->context, $metrics, [$this->number], $timeBudgetMs)[$this->number];
    }

    public function getStatus(): OutletStatus
    {
        $series = new Series($this->context);
        $numbers = $this->context->positions([$this->number], $series);
        $metrics = $this->context->supported(Profiles::OUTLET, $series);
        $series->run($this->context->planner->plan('outletStatus', $this->context->count($series), $numbers, $metrics));
        return Readings::outletStatus($this->pduIndex, $this->number, $series);
    }

    public function getName(): ?string
    {
        return $this->getMetrics([OutletMetric::Name])[OutletMetric::Name->value];
    }

    public function getPower(): ?float
    {
        return $this->getMetrics([OutletMetric::Power])[OutletMetric::Power->value];
    }

    public function getPeakPower(): ?float
    {
        return $this->getMetrics([OutletMetric::PeakPower])[OutletMetric::PeakPower->value];
    }

    public function getEnergy(): ?float
    {
        return $this->getMetrics([OutletMetric::Energy])[OutletMetric::Energy->value];
    }

    public function getState(): ?PowerState
    {
        return $this->getMetrics([OutletMetric::State])[OutletMetric::State->value];
    }

    public function getCurrent(): ?float
    {
        return $this->getMetrics([OutletMetric::Current])[OutletMetric::Current->value];
    }

    public function getOutletType(): ?string
    {
        return $this->getMetrics([OutletMetric::OutletType])[OutletMetric::OutletType->value];
    }

    public function getExternalLink(): ?string
    {
        return $this->getMetrics([OutletMetric::ExternalLink])[OutletMetric::ExternalLink->value];
    }

    public function turnOn(): void
    {
        $this->write(OutletMetric::State, OutletCommand::On);
    }

    public function turnOff(): void
    {
        $this->write(OutletMetric::State, OutletCommand::Off);
    }

    public function reboot(): void
    {
        $this->write(OutletMetric::State, OutletCommand::Reboot);
    }

    public function setName(string $name): void
    {
        $this->write(OutletMetric::Name, $name);
    }

    public function setExternalLink(string $url): void
    {
        $this->write(OutletMetric::ExternalLink, $url);
    }

    public function setLowLoadThreshold(int $watts): void
    {
        $this->write(OutletMetric::LowLoadThreshold, $watts);
    }

    public function setNearOverloadThreshold(int $watts): void
    {
        $this->write(OutletMetric::NearOverloadThreshold, $watts);
    }

    public function setOverloadThreshold(int $watts): void
    {
        $this->write(OutletMetric::OverloadThreshold, $watts);
    }

    private function write(OutletMetric $metric, int|string|OutletCommand $value): void
    {
        $writer = $this->context->writer();
        if (is_int($value) && $value < 0) {
            throw new \InvalidArgumentException('Thresholds cannot be negative.');
        }
        $series = new Series($this->context);
        $this->context->positions([$this->number], $series);
        $this->context->supported([$metric], $series, true);
        $writer->writeOutlet($this->context->capabilities($series), $this->number, $metric, $value);
    }
}
