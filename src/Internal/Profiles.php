<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Internal;

use Sunfox\ApcPdu\DeviceMetric as D;
use Sunfox\ApcPdu\OutletMetric as O;
use Sunfox\ApcPdu\Protocol\Property;

/** @internal */
final class Profiles
{
    public const IDENTITY = [
        Property::ModelNumber, Property::FirmwareRevision, Property::SerialNumber, Property::NmcSerialNumber,
    ];
    public const CAPABILITIES = [D::OutletCount, Property::MeteredOutletCount, Property::SwitchedOutletCount];
    public const DEVICE_SAMPLE = [D::Power, D::Energy, D::EnergyStartTime, D::ApparentPower, D::PowerFactor];
    public const OUTLET_SAMPLE = [O::Power, O::Current, O::Energy, O::State];
    public const DEVICE = [
        D::RowIndex, D::ModuleId, D::Name, D::LoadStatus, ...self::DEVICE_SAMPLE,
        D::PeakPower, D::PeakPowerTimestamp, D::PeakPowerStartTime, D::OutletCount, D::PhaseCount,
        D::LowLoadThreshold, D::NearOverloadThreshold, D::OverloadThreshold,
    ];
    public const OUTLET = [
        ...self::OUTLET_SAMPLE, O::RowIndex, O::ModuleId, O::ReportedNumber, O::Name,
        O::OutletType, O::ExternalLink, O::PeakPower, O::PeakPowerTimestamp, O::PeakPowerStartTime,
        O::EnergyStartTime,
    ];
    public const INVENTORY = [
        O::ReportedNumber, O::Name, O::OutletType, O::ExternalLink,
        O::LowLoadThreshold, O::NearOverloadThreshold, O::OverloadThreshold,
    ];
}
