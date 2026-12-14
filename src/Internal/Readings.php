<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Internal;

use Sunfox\ApcPdu\Dto\DeviceStatus;
use Sunfox\ApcPdu\Dto\DeviceTelemetry;
use Sunfox\ApcPdu\Dto\OutletInventory;
use Sunfox\ApcPdu\Dto\OutletStatus;
use Sunfox\ApcPdu\Dto\OutletTelemetry;
use Sunfox\ApcPdu\OutletMetric;

/** @internal */
final class Readings
{
    public static function selection(
        DeviceContext $context,
        array $metrics,
        ?array $outlets,
        ?int $timeBudgetMs,
    ): array {
        $series = new Series($context, $timeBudgetMs);
        $metrics = DeviceContext::selection($metrics, OutletMetric::class);
        $numbers = $context->positions($outlets, $series);
        $context->supported($metrics, $series, true);
        $series->run($context->planner->plan('outletMetrics', $context->count($series), $numbers, $metrics));
        $result = [];
        foreach ($numbers as $number) {
            foreach ($metrics as $metric) {
                $result[$number][$metric->value] = $metric === OutletMetric::EnergyStartTime
                    ? $series->resetTime() : $series->outlets[$number][$metric->value];
            }
        }
        return $result;
    }

    public static function deviceStatus(int $pduIndex, Series $series): DeviceStatus
    {
        $values = $series->device;
        return new DeviceStatus(
            pduIndex: $pduIndex,
            rowIndex: $values['row_index'] ?? null,
            moduleId: $values['module_id'] ?? null,
            name: $values['name'] ?? null,
            loadStatus: $values['load_status'] ?? null,
            powerW: $values['power'] ?? null,
            energyKwh: $values['energy'] ?? null,
            energyStartTime: $values['energy_start_time'] ?? null,
            apparentPowerVa: $values['apparent_power'] ?? null,
            powerFactor: $values['power_factor'] ?? null,
            peakPowerW: $values['peak_power'] ?? null,
            peakPowerTimestamp: $values['peak_power_timestamp'] ?? null,
            peakPowerStartTime: $values['peak_power_start_time'] ?? null,
            outletCount: $values['outlet_count'] ?? null,
            phaseCount: $values['phase_count'] ?? null,
            lowLoadThresholdW: $values['low_load_threshold'] ?? null,
            nearOverloadThresholdW: $values['near_overload_threshold'] ?? null,
            overloadThresholdW: $values['overload_threshold'] ?? null,
            unsupportedMetrics: [],
        );
    }

    public static function outletStatus(int $pduIndex, int $number, Series $series): OutletStatus
    {
        $values = $series->outlets[$number] ?? [];
        return new OutletStatus(
            pduIndex: $pduIndex,
            number: $number,
            powerW: $values['power'] ?? null,
            currentA: $values['current'] ?? null,
            energyKwh: $values['energy'] ?? null,
            state: $values['state'] ?? null,
            rowIndex: $values['row_index'] ?? null,
            moduleId: $values['module_id'] ?? null,
            reportedNumber: $values['reported_number'] ?? null,
            name: $values['name'] ?? null,
            outletType: $values['outlet_type'] ?? null,
            externalLink: $values['external_link'] ?? null,
            peakPowerW: $values['peak_power'] ?? null,
            peakPowerTimestamp: $values['peak_power_timestamp'] ?? null,
            peakPowerStartTime: $values['peak_power_start_time'] ?? null,
            energyStartTime: $series->resetTime(),
            unsupportedMetrics: $series->unsupported,
        );
    }

    public static function inventory(int $pduIndex, int $number, Series $series): OutletInventory
    {
        $values = $series->outlets[$number] ?? [];
        return new OutletInventory(
            pduIndex: $pduIndex,
            number: $number,
            reportedNumber: $values['reported_number'] ?? null,
            name: $values['name'] ?? null,
            outletType: $values['outlet_type'] ?? null,
            externalLink: $values['external_link'] ?? null,
            lowLoadThresholdW: $values['low_load_threshold'] ?? null,
            nearOverloadThresholdW: $values['near_overload_threshold'] ?? null,
            overloadThresholdW: $values['overload_threshold'] ?? null,
            unsupportedMetrics: $series->unsupported,
        );
    }

    public static function deviceTelemetry(Series $series): DeviceTelemetry
    {
        $values = $series->device;
        return new DeviceTelemetry(
            powerW: $values['power'] ?? null,
            energyKwh: $values['energy'] ?? null,
            energyStartTime: $values['energy_start_time'] ?? null,
            apparentPowerVa: $values['apparent_power'] ?? null,
            powerFactor: $values['power_factor'] ?? null,
            measuredAt: $series->measuredAt(),
            unsupportedMetrics: [],
        );
    }

    public static function outletTelemetry(int $number, Series $series): OutletTelemetry
    {
        $values = $series->outlets[$number] ?? [];
        return new OutletTelemetry(
            number: $number,
            powerW: $values['power'] ?? null,
            currentA: $values['current'] ?? null,
            energyKwh: $values['energy'] ?? null,
            state: $values['state'] ?? null,
            measuredAt: $series->measuredAt($number),
            unsupportedMetrics: $series->unsupported,
        );
    }
}
