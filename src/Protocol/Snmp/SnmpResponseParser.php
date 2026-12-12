<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PduOutletMetric;

final class SnmpResponseParser
{
    public function parseNumeric(string $raw): float
    {
        $value = trim($raw, " \t\n\r\0\x0B\"");
        $value = preg_replace('/^(?:INTEGER|Gauge32|Counter32|Counter64|Unsigned32):\s*/i', '', $value) ?? '';
        if (preg_match('/^[a-zA-Z][\w-]*\((-?\d+)\)$/', $value, $matches)) {
            return (float) $matches[1];
        }
        if (is_numeric($value)) {
            return (float) $value;
        }

        throw new PduException("Could not parse SNMP value: {$raw}");
    }

    public function parseNumericBatch(string $raw): float
    {
        return $this->parseNumeric($raw);
    }

    public function parseString(string $raw): string
    {
        $value = trim($raw);
        if (str_starts_with($value, 'STRING:')) {
            $value = trim(substr($value, 7));
        }

        return trim($value, '"');
    }

    public function parseStringBatch(string $raw): string
    {
        return $this->parseString($raw);
    }

    public function parseMetric(
        DeviceMetric|PduOutletMetric $metric,
        string $raw,
        ApcAp8xxxOidMap $map,
    ): float|int|string {
        if ($metric->isString()) {
            return $this->parseString($raw);
        }

        $value = $this->parseNumeric($raw);
        if ($metric->isInteger()) {
            return (int) $value;
        }

        if ($metric instanceof DeviceMetric) {
            // PowerNet uses -1 for unsupported readings, independent of the measurement unit.
            return $value === -1.0 ? $value : $value / $map->getDeviceDivisor($metric);
        }

        return $value / $map->getOutletDivisor($metric);
    }

    /**
     * @param array<string, DeviceMetric|PduOutletMetric> $metrics
     * @param array<string, string> $rawResults
     * @return array<string, float|int|string>
     */
    public function parseBatch(array $metrics, array $rawResults, ApcAp8xxxOidMap $map): array
    {
        $results = [];
        foreach ($metrics as $oid => $metric) {
            $raw = $rawResults[$oid] ?? throw new PduException("Missing SNMP response for OID: {$oid}");
            $key = $metric instanceof DeviceMetric ? $metric->value : $metric->value();
            $results[$key] = $this->parseMetric($metric, $raw, $map);
        }

        return $results;
    }
}
