<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Protocol\Snmp;

use Sunfox\ApcPdu\AccessDeniedException;
use Sunfox\ApcPdu\AuthenticationException;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\Dto\PduCapabilities;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\OutletCommand;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\Protocol\AmbiguousOutletAddressException;
use Sunfox\ApcPdu\Protocol\ConfiguredProvider;
use Sunfox\ApcPdu\Protocol\Property;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Reset;
use Sunfox\ApcPdu\Protocol\WritableProtocolProviderInterface;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\UnsupportedOperationException;
use Sunfox\ApcPdu\WriteRejectedException;
use Sunfox\ApcPdu\WriteUnconfirmedException;

final class SnmpProvider implements ConfiguredProvider, WritableProtocolProviderInterface
{
    /** @var array<int, int> Evidence of mixed NPS rows, never used to supply capabilities. */
    private array $observedCounts = [];

    public function __construct(
        private readonly string $host,
        private readonly Transport $transport,
        private readonly ReadOptions $options,
        private readonly ApcAp8xxxOidMap $map = new ApcAp8xxxOidMap(),
        private readonly SnmpResponseParser $parser = new SnmpResponseParser(),
    ) {
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function readOptions(): ReadOptions
    {
        return $this->options;
    }

    public function lastRequests(): array
    {
        return $this->transport->lastRequests();
    }

    public function read(ReadBatch $batch): array
    {
        $row = $batch->pduIndex;
        $expected = $roots = [];
        $countOffset = null;
        foreach ($batch->fields as $offset => $field) {
            $metric = $field->metric;
            if ($metric instanceof Property) {
                $oid = $this->map->propertyOid($metric, $row);
            } elseif ($metric instanceof DeviceMetric) {
                $oid = $this->map->deviceOid($metric, $row);
                if ($metric === DeviceMetric::OutletCount) {
                    $countOffset = $offset;
                }
            } else {
                $index = $field->outletNumber === null ? $row
                    : $this->outletIndex($row, $field->outletNumber, $batch->outletCount);
                $oid = $this->map->outletOid($metric, $index, $row);
                if ($batch->bulkRows && !isset($roots[$metric->value])) {
                    $roots[$metric->value] = $this->map->outletOid($metric, $index - 1, $row);
                }
            }
            $expected[$oid] = $offset;
        }
        $limit = in_array($batch->operation, ['inventory', 'snapshot'], true) ? 29 : 24;
        $operation = "$batch->operation on PDU $row";
        try {
            $bindings = $this->transport->get(
                array_keys($expected),
                array_values($roots),
                $batch->bulkRows,
                $limit,
                function () use ($batch): void {
                    // Setup and each SNMPv3 discovery exchange consume the same operation budget.
                    if (!$this->options->canStart($batch->deadlineMs)) {
                        throw new TimeoutException('Read budget exhausted before send.');
                    }
                },
            );
        } catch (PduException $cause) {
            $target = $batch->fields[0]->label() . ' ' . array_key_first($expected);
            throw new ($cause::class)("$operation starting at $target failed.", 0, $cause);
        }
        $values = $seen = [];
        $unexpected = false;
        foreach ($bindings as [$oid, $raw]) {
            $oid = '.' . ltrim($oid, '.');
            if (!isset($expected[$oid])) {
                $unexpected = true;
                continue;
            }
            $offset = $expected[$oid];
            $field = $batch->fields[$offset];
            $label = "$operation " . $field->label() . " ($oid)";
            if (isset($seen[$oid])) {
                $values[$offset] = new InvalidResponseException("Duplicate response for $label.");
                continue;
            }
            $seen[$oid] = true;
            if ($raw === null) {
                continue;
            }
            try {
                $values[$offset] = $raw instanceof PduException
                    ? $raw : $this->parser->parseMetric($field->metric, $raw, $this->map);
            } catch (InvalidResponseException $cause) {
                $values[$offset] = new InvalidResponseException("Invalid response for $label.", 0, $cause);
            }
        }
        // A column transition or foreign instance cannot fill a gap. Let the reader repair it.
        if ($unexpected && count($values) === count($expected)) {
            throw new InvalidResponseException("Unexpected additional OID during $operation.");
        }
        if ($countOffset !== null && is_int($values[$countOffset] ?? null)) {
            $this->observedCounts[$row] = $values[$countOffset];
        }
        return $values;
    }

    public function reset(int $pduIndex, Reset $reset): void
    {
        $oid = match ($reset) {
            Reset::PeakPower => $this->map->devicePeakPowerResetOid($pduIndex),
            Reset::Energy => $this->map->deviceEnergyResetOid($pduIndex),
            Reset::OutletsEnergy => $this->map->outletsEnergyResetOid($pduIndex),
            Reset::OutletsPeakPower => $this->map->outletsPeakPowerResetOid($pduIndex),
        };
        $this->set($oid, 2, "PDU $pduIndex reset $reset->name");
    }

    public function writeOutlet(
        PduCapabilities $capabilities,
        int $number,
        OutletMetric $metric,
        int|string|OutletCommand $value,
    ): void {
        $row = $capabilities->pduIndex;
        $index = $this->outletIndex($row, $number, $capabilities->outletCount);
        $oid = match ($metric) {
            OutletMetric::State => $this->map->outletStateControlOid($index),
            OutletMetric::Name => $this->map->outletNameConfigOid($index),
            OutletMetric::ExternalLink => $this->map->outletExternalLinkConfigOid($index),
            OutletMetric::LowLoadThreshold => $this->map->outletLowLoadThresholdConfigOid($index),
            OutletMetric::NearOverloadThreshold => $this->map->outletNearOverloadThresholdConfigOid($index),
            OutletMetric::OverloadThreshold => $this->map->outletOverloadThresholdConfigOid($index),
            default => throw new UnsupportedOperationException("Read-only outlet metric $metric->value."),
        };
        $raw = $value instanceof OutletCommand ? $value->value : $value;
        $this->set($oid, $raw, "PDU $row outlet $number $metric->value");
    }

    private function outletIndex(int $row, int $number, int $outletCount): int
    {
        foreach ($this->observedCounts as $observedRow => $count) {
            if ($observedRow <= $row && $count !== $outletCount) {
                throw new AmbiguousOutletAddressException("Ambiguous address for PDU $row outlet $number.");
            }
        }
        return $this->map->outletToSnmpIndex($row, $number, $outletCount);
    }

    private function set(string $oid, int|string $value, string $target): void
    {
        try {
            $this->transport->set($oid, $value);
        } catch (AccessDeniedException | AuthenticationException | WriteRejectedException $cause) {
            throw new ($cause::class)("SET $target ($oid) rejected.", 0, $cause);
        } catch (PduException $cause) {
            throw new WriteUnconfirmedException("SET $target ($oid) unconfirmed.", 0, $cause);
        }
    }
}
