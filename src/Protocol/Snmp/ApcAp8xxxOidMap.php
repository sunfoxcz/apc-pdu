<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PduOutletMetric;

final class ApcAp8xxxOidMap
{
    private const OID_DEVICE_STATUS = '.1.3.6.1.4.1.318.1.1.26.4.3.1';
    private const OID_DEVICE_PROPERTIES = '.1.3.6.1.4.1.318.1.1.26.4.2.1';
    private const OID_DEVICE_CONFIG = '.1.3.6.1.4.1.318.1.1.26.4.1.1';
    private const OID_OUTLET_METERED_STATUS = '.1.3.6.1.4.1.318.1.1.26.9.4.3.1';
    private const OID_OUTLET_METERED_CONFIG = '.1.3.6.1.4.1.318.1.1.26.9.4.1.1';
    private const OID_OUTLET_SWITCHED = '.1.3.6.1.4.1.318.1.1.26.9.2.3.1';
    private const OID_OUTLET_CONTROL = '.1.3.6.1.4.1.318.1.1.26.9.2.4.1';

    // Outlet control OID suffix
    private const OUTLET_CONTROL_COMMAND = 5;

    // Device config OID suffixes for reset operations
    private const DEVICE_CONFIG_PEAK_POWER_RESET = 10;
    private const DEVICE_CONFIG_ENERGY_RESET = 11;
    private const DEVICE_CONFIG_OUTLETS_ENERGY_RESET = 12;
    private const DEVICE_CONFIG_OUTLETS_PEAK_POWER_RESET = 13;

    private const DEVICE_OID = [
        'module_index' => self::OID_DEVICE_STATUS . '.1',
        'pdu_index' => self::OID_DEVICE_STATUS . '.2',
        'name' => self::OID_DEVICE_STATUS . '.3',
        'load_status' => self::OID_DEVICE_STATUS . '.4',
        'power' => self::OID_DEVICE_STATUS . '.5',
        'peak_power' => self::OID_DEVICE_STATUS . '.6',
        'peak_power_timestamp' => self::OID_DEVICE_STATUS . '.7',
        'peak_power_start_time' => self::OID_DEVICE_STATUS . '.8',
        'energy' => self::OID_DEVICE_STATUS . '.9',
        'energy_start_time' => self::OID_DEVICE_STATUS . '.10',
        'apparent_power' => self::OID_DEVICE_STATUS . '.16',
        'power_factor' => self::OID_DEVICE_STATUS . '.17',
        'outlet_count' => self::OID_DEVICE_PROPERTIES . '.4',
        'phase_count' => self::OID_DEVICE_PROPERTIES . '.7',
        'low_load_threshold' => self::OID_DEVICE_CONFIG . '.7',
        'near_overload_threshold' => self::OID_DEVICE_CONFIG . '.8',
        'overload_restriction' => self::OID_DEVICE_CONFIG . '.9', // Legacy name for the overload power threshold
    ];

    private const DEVICE_DIVISOR = [
        'module_index' => 1.0,
        'pdu_index' => 1.0,
        'name' => 1.0,
        'load_status' => 1.0,
        'power' => 0.1,           // hundredths kW -> W (x10)
        'peak_power' => 0.1,
        'peak_power_timestamp' => 1.0,
        'peak_power_start_time' => 1.0,
        'energy' => 10.0,         // tenths kWh -> kWh
        'energy_start_time' => 1.0,
        'apparent_power' => 0.1,  // hundredths kVA -> VA (x10)
        'power_factor' => 100.0,  // hundredths -> ratio
        'outlet_count' => 1.0,
        'phase_count' => 1.0,
        'low_load_threshold' => 1.0,
        'near_overload_threshold' => 1.0,
        'overload_restriction' => 1.0,
    ];

    private const OUTLET_OID_SUFFIX = [
        'module_index' => 1,
        'pdu_index' => 2,
        'name' => 3,
        'index' => 4,
        'state' => 5,
        'current' => 6,
        'power' => 7,
        'peak_power' => 8,
        'peak_power_timestamp' => 9,
        'peak_power_start_time' => 10,
        'energy' => 11,
        'outlet_type' => 12,
        'external_link' => 13,
    ];

    private const OUTLET_DIVISOR = [
        'module_index' => 1.0,
        'pdu_index' => 1.0,
        'name' => 1.0,
        'index' => 1.0,
        'state' => 1.0,
        'current' => 10.0,        // tenths A -> A
        'power' => 1.0,
        'peak_power' => 1.0,
        'peak_power_timestamp' => 1.0,
        'peak_power_start_time' => 1.0,
        'energy' => 10.0,         // tenths kWh -> kWh
        'energy_start_time' => 1.0,
        'outlet_type' => 1.0,
        'external_link' => 1.0,
    ];

    public function deviceOid(DeviceMetric $metric, int $pduIndex): string
    {
        self::validatePduIndex($pduIndex);
        return self::DEVICE_OID[$metric->value] . ".{$pduIndex}";
    }

    public function devicePeakPowerResetOid(int $pduIndex): string
    {
        self::validatePduIndex($pduIndex);
        return self::OID_DEVICE_CONFIG . '.' . self::DEVICE_CONFIG_PEAK_POWER_RESET . ".{$pduIndex}";
    }

    public function deviceEnergyResetOid(int $pduIndex): string
    {
        self::validatePduIndex($pduIndex);
        return self::OID_DEVICE_CONFIG . '.' . self::DEVICE_CONFIG_ENERGY_RESET . ".{$pduIndex}";
    }

    public function outletsEnergyResetOid(int $pduIndex): string
    {
        self::validatePduIndex($pduIndex);
        return self::OID_DEVICE_CONFIG . '.' . self::DEVICE_CONFIG_OUTLETS_ENERGY_RESET . ".{$pduIndex}";
    }

    public function outletsPeakPowerResetOid(int $pduIndex): string
    {
        self::validatePduIndex($pduIndex);
        return self::OID_DEVICE_CONFIG . '.' . self::DEVICE_CONFIG_OUTLETS_PEAK_POWER_RESET . ".{$pduIndex}";
    }

    public function outletStateControlOid(int $snmpIndex): string
    {
        return self::OID_OUTLET_CONTROL . '.' . self::OUTLET_CONTROL_COMMAND . ".{$snmpIndex}";
    }

    public function outletOid(PduOutletMetric $metric, int $snmpIndex, int $pduIndex = 1): string
    {
        // EnergyStartTime for outlets comes from device status table
        if ($metric->value() === 'energy_start_time') {
            return self::OID_DEVICE_STATUS . ".15.{$pduIndex}";
        }

        $suffix = self::OUTLET_OID_SUFFIX[$metric->value()];

        // State is in switched outlet status table, not metered
        $base = $metric->value() === 'state'
            ? self::OID_OUTLET_SWITCHED
            : self::OID_OUTLET_METERED_STATUS;

        return $base . ".{$suffix}.{$snmpIndex}";
    }

    public function outletNameConfigOid(int $snmpIndex): string
    {
        return self::OID_OUTLET_METERED_CONFIG . '.' . self::OUTLET_OID_SUFFIX['name'] . ".{$snmpIndex}";
    }

    public function outletLowLoadThresholdConfigOid(int $snmpIndex): string
    {
        return self::OID_OUTLET_METERED_CONFIG . '.5.' . $snmpIndex;
    }

    public function outletNearOverloadThresholdConfigOid(int $snmpIndex): string
    {
        return self::OID_OUTLET_METERED_CONFIG . '.6.' . $snmpIndex;
    }

    public function outletOverloadThresholdConfigOid(int $snmpIndex): string
    {
        return self::OID_OUTLET_METERED_CONFIG . '.7.' . $snmpIndex;
    }

    public function outletExternalLinkConfigOid(int $snmpIndex): string
    {
        return self::OID_OUTLET_METERED_CONFIG . '.8.' . $snmpIndex;
    }

    public function outletToSnmpIndex(int $pduIndex, int $outletNumber, int $outletsPerPdu): int
    {
        self::validatePduIndex($pduIndex);
        if ($outletNumber < 1 || $outletNumber > $outletsPerPdu) {
            throw new PduException("Outlet number must be between 1 and {$outletsPerPdu}");
        }

        return (($pduIndex - 1) * $outletsPerPdu) + $outletNumber;
    }

    private static function validatePduIndex(int $pduIndex): void
    {
        if ($pduIndex < 1 || $pduIndex > 4) {
            throw new PduException('PDU index must be between 1 and 4');
        }
    }

    public function getDeviceDivisor(DeviceMetric $metric): float
    {
        return self::DEVICE_DIVISOR[$metric->value];
    }

    public function getOutletDivisor(PduOutletMetric $metric): float
    {
        return self::OUTLET_DIVISOR[$metric->value()];
    }
}
