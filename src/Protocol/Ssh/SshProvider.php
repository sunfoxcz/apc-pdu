<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Ssh;

use Closure;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PduOutletMetric;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;

final class SshProvider implements ProtocolProviderInterface
{
    /** @var Closure(string): string */
    private Closure $execute;
    private ApcCliParser $parser;

    /** @param null|Closure(string): string $execute */
    public function __construct(
        private string $host,
        string $username,
        string $password,
        private int $outletsPerPdu = 24,
        int $port = 22,
        ?Closure $execute = null,
    ) {
        $this->execute = $execute ?? (new SshClient($host, $username, $password, $port))->execute(...);
        $this->parser = new ApcCliParser();
    }

    public function getDeviceMetric(DeviceMetric $metric, int $pduIndex): float|int|string
    {
        self::validatePduIndex($pduIndex);

        // APC CLI commands for device metrics
        // Format: devReading [id#:]<power | energy | appower | pf>
        $prefix = $pduIndex > 1 ? "{$pduIndex}:" : '';

        [$key, $parse] = match ($metric) {
            DeviceMetric::Power => ['power', $this->parser->parseDevicePower(...)],
            DeviceMetric::Energy => ['energy', $this->parser->parseDeviceEnergy(...)],
            DeviceMetric::ApparentPower => ['appower', $this->parser->parseApparentPower(...)],
            DeviceMetric::PowerFactor => ['pf', $this->parser->parsePowerFactor(...)],
            default => throw new PduException("Device metric {$metric->value} not available via SSH"),
        };

        return $parse(($this->execute)("devReading {$prefix}{$key}"));
    }

    public function getDeviceMetricsBatch(int $pduIndex): array
    {
        return $this->readAvailable(
            [DeviceMetric::Power, DeviceMetric::Energy, DeviceMetric::ApparentPower, DeviceMetric::PowerFactor],
            fn(DeviceMetric $metric) => $this->getDeviceMetric($metric, $pduIndex),
        );
    }

    public function getOutletMetric(PduOutletMetric $metric, int $pduIndex, int $outletNumber): float|int|string
    {
        self::validatePduIndex($pduIndex);
        if ($outletNumber < 1 || $outletNumber > $this->outletsPerPdu) {
            throw new PduException("Outlet number must be between 1 and {$this->outletsPerPdu}");
        }

        // Calculate global outlet number for NPS
        $globalOutlet = (($pduIndex - 1) * $this->outletsPerPdu) + $outletNumber;

        [$command, $parse] = match ($metric) {
            OutletMetric::Name => ["olName {$globalOutlet}", $this->parser->parseOutletName(...)],
            OutletMetric::Current => ["olReading {$globalOutlet} current", $this->parser->parseOutletCurrent(...)],
            OutletMetric::Power => ["olReading {$globalOutlet} power", $this->parser->parseOutletPower(...)],
            OutletMetric::Energy => ["olReading {$globalOutlet} energy", $this->parser->parseOutletEnergy(...)],
            default => throw new PduException('Outlet metric not available via SSH'),
        };

        return $parse(($this->execute)($command));
    }

    public function getOutletMetricsBatch(int $pduIndex, int $outletNumber): array
    {
        return $this->readAvailable(
            [OutletMetric::Name, OutletMetric::Current, OutletMetric::Power, OutletMetric::Energy],
            fn(OutletMetric $metric) => $this->getOutletMetric($metric, $pduIndex, $outletNumber),
        );
    }

    /**
     * @template T of DeviceMetric|OutletMetric
     * @param non-empty-list<T> $metrics
     * @param Closure(T): (float|int|string) $read
     * @return array<string, float|int|string>
     */
    private function readAvailable(array $metrics, Closure $read): array
    {
        $results = [];
        foreach ($metrics as $metric) {
            try {
                $results[$metric->value] = $read($metric);
            } catch (PduException $e) {
                $lastError = $e;
            }
        }

        if ($results === [] && isset($lastError)) {
            throw $lastError;
        }

        return $results;
    }

    private static function validatePduIndex(int $pduIndex): void
    {
        if ($pduIndex < 1 || $pduIndex > 4) {
            throw new PduException('PDU index must be between 1 and 4');
        }
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getOutletsPerPdu(): int
    {
        return $this->outletsPerPdu;
    }
}
