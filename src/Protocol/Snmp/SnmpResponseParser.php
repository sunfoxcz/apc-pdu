<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Property;

final class SnmpResponseParser
{
    public function parseMetric(
        DeviceMetric|OutletMetric|Property $metric,
        mixed $raw,
        ApcAp8xxxOidMap $map,
    ): float|int|string|PowerState|LoadStatus|null {
        $invalid = "Invalid SNMP value for $metric->value.";
        if ($metric->isString()) {
            if (!is_string($raw)) {
                throw new InvalidResponseException($invalid);
            }
            $timestamp = in_array($metric, [
                DeviceMetric::PeakPowerTimestamp, DeviceMetric::PeakPowerStartTime, DeviceMetric::EnergyStartTime,
                OutletMetric::PeakPowerTimestamp, OutletMetric::PeakPowerStartTime, OutletMetric::EnergyStartTime,
            ], true);
            return $timestamp && strtolower($raw) === 'notsupported' ? null : $raw;
        }

        if (!is_int($raw)) {
            throw new InvalidResponseException($invalid);
        }
        if ($metric === DeviceMetric::LoadStatus) {
            return $raw === 5 ? null : (LoadStatus::tryFrom($raw) ?? throw new InvalidResponseException($invalid));
        }
        if ($metric === OutletMetric::State) {
            return $raw === -1 ? null : (PowerState::tryFrom($raw) ?? throw new InvalidResponseException($invalid));
        }
        $allowsUnavailable = $metric instanceof Property || ($metric instanceof DeviceMetric
            && !in_array($metric, [DeviceMetric::RowIndex, DeviceMetric::ModuleId], true));
        if ($raw === -1 && $allowsUnavailable) {
            return null;
        }
        if ($raw < 0) {
            throw new InvalidResponseException($invalid);
        }
        if ($metric instanceof Property || $metric->isInteger()) {
            return in_array($metric, [
                DeviceMetric::LowLoadThreshold,
                DeviceMetric::NearOverloadThreshold,
                DeviceMetric::OverloadThreshold,
            ], true) ? $raw * 100 : $raw;
        }
        return $raw / ($metric instanceof DeviceMetric
            ? $map->getDeviceDivisor($metric) : $map->getOutletDivisor($metric));
    }
}
