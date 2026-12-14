<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

/**
 * Device-level metrics for APC PDU
 */
enum DeviceMetric: string
{
    case RowIndex = 'row_index';
    case ModuleId = 'module_id';
    case Name = 'name';
    case LoadStatus = 'load_status';
    case Power = 'power';
    case PeakPower = 'peak_power';
    case PeakPowerTimestamp = 'peak_power_timestamp';
    case PeakPowerStartTime = 'peak_power_start_time';
    case Energy = 'energy';
    case EnergyStartTime = 'energy_start_time';
    case ApparentPower = 'apparent_power';
    case PowerFactor = 'power_factor';
    case OutletCount = 'outlet_count';
    case PhaseCount = 'phase_count';
    case LowLoadThreshold = 'low_load_threshold';
    case NearOverloadThreshold = 'near_overload_threshold';
    case OverloadThreshold = 'overload_threshold';

    public function unit(): string
    {
        return match ($this) {
            self::RowIndex,
            self::ModuleId,
            self::Name,
            self::LoadStatus,
            self::PeakPowerTimestamp,
            self::PeakPowerStartTime,
            self::EnergyStartTime,
            self::OutletCount,
            self::PhaseCount => '',
            self::Power,
            self::PeakPower => 'W',
            self::Energy => 'kWh',
            self::ApparentPower => 'VA',
            self::PowerFactor => '',
            self::LowLoadThreshold,
            self::NearOverloadThreshold,
            self::OverloadThreshold => 'W',
        };
    }

    public function isString(): bool
    {
        return match ($this) {
            self::Name,
            self::PeakPowerTimestamp,
            self::PeakPowerStartTime,
            self::EnergyStartTime => true,
            default => false,
        };
    }

    public function isEnum(): bool
    {
        return $this === self::LoadStatus;
    }

    public function isInteger(): bool
    {
        return match ($this) {
            self::RowIndex,
            self::ModuleId,
            self::LoadStatus,
            self::OutletCount,
            self::PhaseCount,
            self::LowLoadThreshold,
            self::NearOverloadThreshold,
            self::OverloadThreshold => true,
            default => false,
        };
    }
}
