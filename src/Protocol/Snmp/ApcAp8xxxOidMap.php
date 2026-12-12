<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PduOutletMetric;
use Sunfox\ApcPdu\Protocol\Snmp\Mib\Rpdu2Oid;

final class ApcAp8xxxOidMap
{
    public function deviceOid(DeviceMetric $metric, int $pduIndex): string
    {
        $oid = match ($metric) {
            DeviceMetric::ModuleIndex => Rpdu2Oid::DeviceStatusIndex,
            DeviceMetric::PduIndex => Rpdu2Oid::DeviceStatusModule,
            DeviceMetric::Name => Rpdu2Oid::DeviceStatusName,
            DeviceMetric::LoadStatus => Rpdu2Oid::DeviceStatusLoadState,
            DeviceMetric::Power => Rpdu2Oid::DeviceStatusPower,
            DeviceMetric::PeakPower => Rpdu2Oid::DeviceStatusPeakPower,
            DeviceMetric::PeakPowerTimestamp => Rpdu2Oid::DeviceStatusPeakPowerTimestamp,
            DeviceMetric::PeakPowerStartTime => Rpdu2Oid::DeviceStatusPeakPowerStartTime,
            DeviceMetric::Energy => Rpdu2Oid::DeviceStatusEnergy,
            DeviceMetric::EnergyStartTime => Rpdu2Oid::DeviceStatusEnergyStartTime,
            DeviceMetric::ApparentPower => Rpdu2Oid::DeviceStatusApparentPower,
            DeviceMetric::PowerFactor => Rpdu2Oid::DeviceStatusPowerFactor,
            DeviceMetric::OutletCount => Rpdu2Oid::DevicePropertiesNumOutlets,
            DeviceMetric::PhaseCount => Rpdu2Oid::DevicePropertiesNumPhases,
            DeviceMetric::LowLoadThreshold => Rpdu2Oid::DeviceConfigLowLoadPowerThreshold,
            DeviceMetric::NearOverloadThreshold => Rpdu2Oid::DeviceConfigNearOverloadPowerThreshold,
            DeviceMetric::OverloadRestriction => Rpdu2Oid::DeviceConfigOverloadPowerThreshold,
        };

        return self::deviceRow($oid, $pduIndex);
    }

    public function devicePeakPowerResetOid(int $pduIndex): string
    {
        return self::deviceRow(Rpdu2Oid::DeviceConfigDevicePeakPowerReset, $pduIndex);
    }

    public function deviceEnergyResetOid(int $pduIndex): string
    {
        return self::deviceRow(Rpdu2Oid::DeviceConfigDeviceEnergyReset, $pduIndex);
    }

    public function outletsEnergyResetOid(int $pduIndex): string
    {
        return self::deviceRow(Rpdu2Oid::DeviceConfigOutletsEnergyReset, $pduIndex);
    }

    public function outletsPeakPowerResetOid(int $pduIndex): string
    {
        return self::deviceRow(Rpdu2Oid::DeviceConfigOutletsPeakLoadReset, $pduIndex);
    }

    public function outletStateControlOid(int $snmpIndex): string
    {
        return Rpdu2Oid::OutletSwitchedControlCommand->value . '.' . $snmpIndex;
    }

    public function outletOid(PduOutletMetric $metric, int $snmpIndex, int $pduIndex = 1): string
    {
        $outletMetric = OutletMetric::tryFrom($metric->value())
            ?? throw new PduException('Unknown outlet metric: ' . $metric->value());
        $oid = match ($outletMetric) {
            OutletMetric::ModuleIndex => Rpdu2Oid::OutletMeteredStatusIndex,
            OutletMetric::PduIndex => Rpdu2Oid::OutletMeteredStatusModule,
            OutletMetric::Name => Rpdu2Oid::OutletMeteredStatusName,
            OutletMetric::Index => Rpdu2Oid::OutletMeteredStatusNumber,
            OutletMetric::State => Rpdu2Oid::OutletSwitchedStatusState,
            OutletMetric::Current => Rpdu2Oid::OutletMeteredStatusCurrent,
            OutletMetric::Power => Rpdu2Oid::OutletMeteredStatusPower,
            OutletMetric::PeakPower => Rpdu2Oid::OutletMeteredStatusPeakPower,
            OutletMetric::PeakPowerTimestamp => Rpdu2Oid::OutletMeteredStatusPeakPowerTimestamp,
            OutletMetric::PeakPowerStartTime => Rpdu2Oid::OutletMeteredStatusPeakPowerStartTime,
            OutletMetric::Energy => Rpdu2Oid::OutletMeteredStatusEnergy,
            OutletMetric::EnergyStartTime => Rpdu2Oid::DeviceStatusOutletsEnergyStartTime,
            OutletMetric::OutletType => Rpdu2Oid::OutletMeteredStatusReceptacleType,
            OutletMetric::ExternalLink => Rpdu2Oid::OutletMeteredStatusExternalLink,
        };

        // All outlets share the reset timestamp stored in the device table.
        if ($oid === Rpdu2Oid::DeviceStatusOutletsEnergyStartTime) {
            return self::deviceRow($oid, $pduIndex);
        }

        return $oid->value . '.' . $snmpIndex;
    }

    public function outletNameConfigOid(int $snmpIndex): string
    {
        return Rpdu2Oid::OutletMeteredConfigName->value . '.' . $snmpIndex;
    }

    public function outletLowLoadThresholdConfigOid(int $snmpIndex): string
    {
        return Rpdu2Oid::OutletMeteredConfigLowLoadCurrentThreshold->value . '.' . $snmpIndex;
    }

    public function outletNearOverloadThresholdConfigOid(int $snmpIndex): string
    {
        return Rpdu2Oid::OutletMeteredConfigNearOverloadCurrentThreshold->value . '.' . $snmpIndex;
    }

    public function outletOverloadThresholdConfigOid(int $snmpIndex): string
    {
        return Rpdu2Oid::OutletMeteredConfigOverloadCurrentThreshold->value . '.' . $snmpIndex;
    }

    public function outletExternalLinkConfigOid(int $snmpIndex): string
    {
        return Rpdu2Oid::OutletMeteredConfigExternalLink->value . '.' . $snmpIndex;
    }

    public function outletToSnmpIndex(int $pduIndex, int $outletNumber, int $outletsPerPdu): int
    {
        self::validatePduIndex($pduIndex);
        if ($outletNumber < 1 || $outletNumber > $outletsPerPdu) {
            throw new PduException("Outlet number must be between 1 and {$outletsPerPdu}");
        }

        return (($pduIndex - 1) * $outletsPerPdu) + $outletNumber;
    }

    private static function deviceRow(Rpdu2Oid $oid, int $pduIndex): string
    {
        self::validatePduIndex($pduIndex);

        return $oid->value . '.' . $pduIndex;
    }

    private static function validatePduIndex(int $pduIndex): void
    {
        if ($pduIndex < 1 || $pduIndex > 4) {
            throw new PduException('PDU index must be between 1 and 4');
        }
    }

    public function getDeviceDivisor(DeviceMetric $metric): float
    {
        return match ($metric) {
            DeviceMetric::Power, DeviceMetric::PeakPower, DeviceMetric::ApparentPower => 0.1,
            DeviceMetric::Energy => 10.0,
            DeviceMetric::PowerFactor => 100.0,
            default => 1.0,
        };
    }

    public function getOutletDivisor(PduOutletMetric $metric): float
    {
        return match ($metric->value()) {
            OutletMetric::Current->value, OutletMetric::Energy->value => 10.0,
            default => 1.0,
        };
    }
}
