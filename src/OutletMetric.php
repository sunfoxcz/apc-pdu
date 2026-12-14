<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu;

/**
 * Outlet metrics (common for all PDUs)
 */
enum OutletMetric: string
{
    case RowIndex = 'row_index';
    case ModuleId = 'module_id';
    case Name = 'name';
    case ReportedNumber = 'reported_number';
    case State = 'state';
    case Current = 'current';
    case Power = 'power';
    case PeakPower = 'peak_power';
    case PeakPowerTimestamp = 'peak_power_timestamp';
    case PeakPowerStartTime = 'peak_power_start_time';
    case Energy = 'energy';
    case EnergyStartTime = 'energy_start_time';
    case OutletType = 'outlet_type';
    case ExternalLink = 'external_link';

    case LowLoadThreshold = 'low_load_threshold';
    case NearOverloadThreshold = 'near_overload_threshold';
    case OverloadThreshold = 'overload_threshold';

    public function unit(): string
    {
        return match ($this) {
            self::RowIndex,
            self::ModuleId,
            self::Name,
            self::ReportedNumber,
            self::State,
            self::PeakPowerTimestamp,
            self::PeakPowerStartTime,
            self::EnergyStartTime,
            self::OutletType,
            self::ExternalLink => '',
            self::LowLoadThreshold,
            self::NearOverloadThreshold,
            self::OverloadThreshold => 'W',
            self::Current => 'A',
            self::Power,
            self::PeakPower => 'W',
            self::Energy => 'kWh',
        };
    }

    public function isString(): bool
    {
        return match ($this) {
            self::Name,
            self::PeakPowerTimestamp,
            self::PeakPowerStartTime,
            self::EnergyStartTime,
            self::OutletType,
            self::ExternalLink => true,
            default => false,
        };
    }

    public function isEnum(): bool
    {
        return $this === self::State;
    }

    public function isInteger(): bool
    {
        return match ($this) {
            self::RowIndex,
            self::ModuleId,
            self::ReportedNumber,
            self::LowLoadThreshold,
            self::NearOverloadThreshold,
            self::OverloadThreshold,
            self::State => true,
            default => false,
        };
    }
}
