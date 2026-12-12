<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Ssh;

use Sunfox\ApcPdu\PduException;

final class ApcCliParser
{
    /**
     * Parse device power from CLI output.
     * Example output: "devReading power\nE000: Success\n0.5 kW\n\napc>"
     */
    public function parseDevicePower(string $output): float
    {
        // Power is returned in kW, convert to W
        if (preg_match('/E000:\s*Success\s*\n\h*(\d+(?:\.\d+)?)\s*kW\b/im', $output, $matches)) {
            return (float) $matches[1] * 1000;
        }

        // Also try W format
        if (preg_match('/E000:\s*Success\s*\n\h*(\d+(?:\.\d+)?)\s*W\b/im', $output, $matches)) {
            return (float) $matches[1];
        }

        throw new PduException("Could not parse device power from: {$output}");
    }

    /**
     * Parse device energy from CLI output.
     * Example output: "devReading energy\nE000: Success\n123.4 kWh\n\napc>"
     */
    public function parseDeviceEnergy(string $output): float
    {
        if (preg_match('/E000:\s*Success\s*\n\h*(\d+(?:\.\d+)?)\s*kWh\b/im', $output, $matches)) {
            return (float) $matches[1];
        }

        throw new PduException("Could not parse device energy from: {$output}");
    }

    /**
     * Parse apparent power from CLI output.
     * Example output: "devReading appower\nE000: Success\n0.6 kVA\n\napc>"
     */
    public function parseApparentPower(string $output): float
    {
        // Apparent power is returned in kVA, convert to VA
        if (preg_match('/E000:\s*Success\s*\n\h*(\d+(?:\.\d+)?)\s*kVA\b/im', $output, $matches)) {
            return (float) $matches[1] * 1000;
        }

        // Also try VA format
        if (preg_match('/E000:\s*Success\s*\n\h*(\d+(?:\.\d+)?)\s*VA\b/im', $output, $matches)) {
            return (float) $matches[1];
        }

        throw new PduException("Could not parse apparent power from: {$output}");
    }

    /**
     * Parse power factor from CLI output.
     * Example output: "devReading pf\nE000: Success\n0.85\n\napc>"
     */
    public function parsePowerFactor(string $output): float
    {
        if (preg_match('/E000:\s*Success\s*\n\h*(\d+(?:\.\d+)?)\s*\n/i', $output, $matches)) {
            return (float) $matches[1];
        }

        throw new PduException("Could not parse power factor from: {$output}");
    }

    /**
     * Parse outlet name from CLI output.
     * Example output: "olName 1\n 1: sm51\nE000: Success\n\napc>"
     */
    public function parseOutletName(string $output): string
    {
        // Format: " 1: outlet_name"
        if (preg_match('/^\h*\d+:\h*([^\r\n]*)\R\s*E000:\h*Success/im', $output, $matches)) {
            return trim($matches[1]);
        }

        throw new PduException("Could not parse outlet name from: {$output}");
    }

    public function parseOutletCurrent(string $output): float
    {
        return $this->parseOutletReading($output, 'A', 'current');
    }

    public function parseOutletPower(string $output): float
    {
        return $this->parseOutletReading($output, 'W', 'power');
    }

    public function parseOutletEnergy(string $output): float
    {
        return $this->parseOutletReading($output, 'kWh', 'energy');
    }

    private function parseOutletReading(string $output, string $unit, string $metric): float
    {
        // Names may contain colons and numbers. Only the last field before E000 is a reading.
        $pattern = '/^\h*\d+:[^\r\n]*:\h*(\d+(?:\.\d+)?)\h*' . $unit . '\h*\R\s*E000:\h*Success\h*\r?$/im';
        if (preg_match($pattern, $output, $matches)) {
            return (float) $matches[1];
        }

        throw new PduException("Could not parse outlet {$metric} from: {$output}");
    }
}
