<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

use Sunfox\ApcPdu\Dto\DeviceStatus;
use Sunfox\ApcPdu\Dto\PduInfo;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;
use Sunfox\ApcPdu\Protocol\WritableProtocolProviderInterface;

/**
 * APC PDU Reader with Network Port Sharing support
 *
 * Protocol-agnostic facade supporting SNMP and SSH protocols.
 * Tested on AP8653.
 */
final class ApcPdu
{
    public function __construct(
        private ProtocolProviderInterface $protocol,
    ) {
    }

    /**
     * Get a single device-level metric.
     *
     * @param DeviceMetric $metric DeviceMetric::Power, DeviceMetric::Energy, etc.
     * @param int $pduIndex PDU index (1-4, default 1)
     * @return float|int|string Value in target units (W, kWh)
     */
    public function getDevice(DeviceMetric $metric, int $pduIndex = 1): float|int|string
    {
        return $this->protocol->getDeviceMetric($metric, $pduIndex);
    }

    /**
     * Get all device-level metrics as a DTO.
     *
     * Uses batch requests to fetch all metrics in a single SNMP call.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     */
    public function getDeviceStatus(int $pduIndex = 1): DeviceStatus
    {
        $metrics = $this->protocol->getDeviceMetricsBatch($pduIndex);

        $loadStatusValue = (int) ($metrics[DeviceMetric::LoadStatus->value] ?? LoadStatus::NotSupported->value);
        $loadStatus = LoadStatus::tryFrom($loadStatusValue) ?? LoadStatus::NotSupported;

        return new DeviceStatus(
            moduleIndex: (int) ($metrics[DeviceMetric::ModuleIndex->value] ?? 0),
            pduIndex: (int) ($metrics[DeviceMetric::PduIndex->value] ?? $pduIndex),
            name: (string) ($metrics[DeviceMetric::Name->value] ?? ''),
            loadStatus: $loadStatus,
            powerW: (float) ($metrics[DeviceMetric::Power->value] ?? -1.0),
            peakPowerW: (float) ($metrics[DeviceMetric::PeakPower->value] ?? -1.0),
            peakPowerTimestamp: (string) ($metrics[DeviceMetric::PeakPowerTimestamp->value] ?? ''),
            peakPowerStartTime: (string) ($metrics[DeviceMetric::PeakPowerStartTime->value] ?? ''),
            energyKwh: (float) ($metrics[DeviceMetric::Energy->value] ?? -1.0),
            energyStartTime: (string) ($metrics[DeviceMetric::EnergyStartTime->value] ?? ''),
            apparentPowerVa: (float) ($metrics[DeviceMetric::ApparentPower->value] ?? -1.0),
            powerFactor: (float) ($metrics[DeviceMetric::PowerFactor->value] ?? -1.0),
            outletCount: (int) ($metrics[DeviceMetric::OutletCount->value] ?? 0),
            phaseCount: (int) ($metrics[DeviceMetric::PhaseCount->value] ?? 0),
            lowLoadThreshold: (int) ($metrics[DeviceMetric::LowLoadThreshold->value] ?? -1),
            nearOverloadThreshold: (int) ($metrics[DeviceMetric::NearOverloadThreshold->value] ?? -1),
            overloadRestriction: (int) ($metrics[DeviceMetric::OverloadRestriction->value] ?? -1),
        );
    }

    /**
     * Get an outlet object for reading metrics and optionally writing.
     *
     * @param int $outletNumber Outlet number on the given PDU (1-24)
     * @param int $pduIndex PDU index (1-4, default 1)
     */
    public function getOutlet(int $outletNumber, int $pduIndex = 1): ApcPduOutlet
    {
        return new ApcPduOutlet($this->protocol, $pduIndex, $outletNumber);
    }

    /**
     * Get all outlets for one PDU.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     * @return array<int, ApcPduOutlet>
     */
    public function getAllOutlets(int $pduIndex = 1): array
    {
        $outlets = [];

        $count = $this->getOutletsPerPdu();
        for ($i = 1; $i <= $count; $i++) {
            $outlets[$i] = $this->getOutlet($i, $pduIndex);
        }

        return $outlets;
    }

    /**
     * Get complete status for one PDU.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     */
    public function getPduInfo(int $pduIndex = 1): PduInfo
    {
        $device = $this->getDeviceStatus($pduIndex);
        $outletStatuses = [];
        foreach ($this->getAllOutlets($pduIndex) as $i => $outlet) {
            try {
                $outletStatuses[$i] = $outlet->getStatus();
            } catch (PduException) {
                continue;
            }
        }

        return new PduInfo(
            pduIndex: $pduIndex,
            device: $device,
            outlets: $outletStatuses,
        );
    }

    /**
     * Get complete status of all available PDUs.
     *
     * Iterates through PDU indices 1-4 and stops when an error occurs.
     *
     * @return array<int, PduInfo>
     */
    public function getFullStatus(): array
    {
        $result = [];

        for ($pduIndex = 1; $pduIndex <= 4; $pduIndex++) {
            try {
                $result[$pduIndex] = $this->getPduInfo($pduIndex);
            } catch (PduException) {
                // PDU does not exist, stop iterating
                break;
            }
        }

        return $result;
    }

    /**
     * Test connection to PDU.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     */
    public function testConnection(int $pduIndex = 1): bool
    {
        try {
            $this->protocol->getDeviceMetric(DeviceMetric::Power, $pduIndex);
            return true;
        } catch (PduException) {
            return false;
        }
    }

    /**
     * Get the host address.
     */
    public function getHost(): string
    {
        return $this->protocol->getHost();
    }

    /**
     * Get the number of outlets per PDU.
     */
    public function getOutletsPerPdu(): int
    {
        return $this->protocol->getOutletsPerPdu();
    }

    /**
     * Check if the PDU supports write operations.
     */
    public function isWritable(): bool
    {
        if (!$this->protocol instanceof WritableProtocolProviderInterface) {
            return false;
        }

        return $this->protocol->isWritable();
    }

    /**
     * Reset the device peak power value to current load.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     * @throws PduException If write operations are not supported
     */
    public function resetDevicePeakPower(int $pduIndex = 1): void
    {
        $this->getWritableProtocol()->resetDevicePeakPower($pduIndex);
    }

    /**
     * Reset the device energy meter to zero.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     * @throws PduException If write operations are not supported
     */
    public function resetDeviceEnergy(int $pduIndex = 1): void
    {
        $this->getWritableProtocol()->resetDeviceEnergy($pduIndex);
    }

    /**
     * Reset all outlet energy meters to zero.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     * @throws PduException If write operations are not supported
     */
    public function resetOutletsEnergy(int $pduIndex = 1): void
    {
        $this->getWritableProtocol()->resetOutletsEnergy($pduIndex);
    }

    /**
     * Reset all outlet peak power values to current load.
     *
     * @param int $pduIndex PDU index (1-4, default 1)
     * @throws PduException If write operations are not supported
     */
    public function resetOutletsPeakPower(int $pduIndex = 1): void
    {
        $this->getWritableProtocol()->resetOutletsPeakPower($pduIndex);
    }

    /**
     * Get writable protocol provider or throw exception.
     *
     * @throws PduException If write operations are not supported
     */
    private function getWritableProtocol(): WritableProtocolProviderInterface
    {
        if (!$this->protocol instanceof WritableProtocolProviderInterface || !$this->protocol->isWritable()) {
            throw new PduException('Protocol does not support write operations');
        }

        return $this->protocol;
    }
}
