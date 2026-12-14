<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Internal;

use InvalidArgumentException;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\Dto\PduCapabilities;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\InventoryMismatchException;
use Sunfox\ApcPdu\OutletMetric;
use Sunfox\ApcPdu\Protocol\ConfiguredProvider;
use Sunfox\ApcPdu\Protocol\ProtocolProviderInterface;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\WritableProtocolProviderInterface;
use Sunfox\ApcPdu\UnsupportedOperationException;

/** @internal Shared by one PDU instance and its handles. */
final class DeviceContext
{
    private ?PduCapabilities $cached = null;
    private ?InventoryMismatchException $mismatch = null;
    public readonly ReadOptions $options;
    public readonly Planner $planner;
    public readonly bool $supportsWriting;

    public function __construct(
        public readonly ProtocolProviderInterface $provider,
        public readonly int $index,
    ) {
        if ($index < 1 || $index > 4) {
            throw new InvalidArgumentException('PDU index must be between 1 and 4.');
        }
        $this->supportsWriting = $provider instanceof WritableProtocolProviderInterface;
        $this->options = $provider instanceof ConfiguredProvider ? $provider->readOptions() : new ReadOptions();
        $this->planner = new Planner($index, $this->options->bulkRows);
    }

    public function guard(): void
    {
        if ($this->mismatch !== null) {
            throw $this->mismatch;
        }
    }

    public function checkNumber(int $number): void
    {
        $count = $this->cached?->outletCount;
        if ($number < 1 || ($count !== null && $number > $count)) {
            throw new InvalidArgumentException("Invalid outlet $number on PDU $this->index.");
        }
    }

    public function checkCount(?int $actual): void
    {
        $expected = $this->cached?->outletCount;
        if ($expected !== null && $actual !== null && $expected !== $actual) {
            $this->mismatch = new InventoryMismatchException($this->index, $expected, $actual);
            throw $this->mismatch;
        }
    }

    public function checkReportedNumber(int $number, ?int $actual): void
    {
        if ($number !== $actual) {
            $this->mismatch = new InventoryMismatchException($this->index, $number, $actual, $number);
            throw $this->mismatch;
        }
    }

    public function loaded(): bool
    {
        return $this->cached !== null;
    }

    public function capabilities(Series $series): PduCapabilities
    {
        $this->guard();
        if ($this->cached === null) {
            $series->run([$this->planner->device('capabilities', Profiles::CAPABILITIES)]);
            $values = $series->device;
            $this->cached = new PduCapabilities(
                $this->index,
                $values[DeviceMetric::OutletCount->value],
                $values['meteredOutletCount'],
                $values['switchedOutletCount'],
            );
        }
        return $this->cached;
    }

    public function count(Series $series): int
    {
        return $this->capabilities($series)->outletCount
            ?? throw new InvalidResponseException("Unknown outlet count on PDU $this->index.");
    }

    /** @return list<int> */
    public function positions(?array $outlets, Series $series): array
    {
        $this->guard();
        if ($outlets !== null) {
            if (!$outlets || !array_is_list($outlets)) {
                throw new InvalidArgumentException('Expected a non-empty list of outlets.');
            }
            foreach ($outlets as $number) {
                if (!is_int($number)) {
                    throw new InvalidArgumentException('Outlet numbers must be integers.');
                }
                $this->checkNumber($number);
            }
        }
        $count = $this->count($series);
        if ($outlets === null) {
            return $count === 0 ? [] : range(1, $count);
        }
        foreach ($outlets as $number) {
            $this->checkNumber($number);
        }
        return array_values(array_unique($outlets));
    }

    /** @return list<DeviceMetric|OutletMetric> */
    public static function selection(array $metrics, string $type): array
    {
        if (!$metrics || !array_is_list($metrics)) {
            throw new InvalidArgumentException('Expected a non-empty list of metrics.');
        }
        $unique = [];
        foreach ($metrics as $metric) {
            if (!$metric instanceof $type) {
                throw new InvalidArgumentException("Expected $type metrics.");
            }
            $unique[$metric->value] = $metric;
        }
        return array_values($unique);
    }

    /** @return list<OutletMetric> */
    public function supported(array $metrics, Series $series, bool $explicit = false): array
    {
        $caps = $this->capabilities($series);
        $supported = [];
        foreach ($metrics as $metric) {
            if ($metric === OutletMetric::EnergyStartTime) {
                // Shared device control, never indexed through either outlet table.
                $supported[] = $metric;
                continue;
            }
            $count = $metric === OutletMetric::State ? $caps->switchedOutletCount : $caps->meteredOutletCount;
            if ($count === 0) {
                if ($explicit) {
                    throw new UnsupportedOperationException("PDU $this->index does not support $metric->value.");
                }
                $series->unsupported[] = $metric;
            } elseif ($count !== $caps->outletCount) {
                throw new InvalidResponseException("Ambiguous $metric->value addressing on PDU $this->index.");
            } else {
                $supported[] = $metric;
            }
        }
        return $supported;
    }

    public function writer(): WritableProtocolProviderInterface
    {
        $this->guard();
        if (!$this->provider instanceof WritableProtocolProviderInterface) {
            throw new UnsupportedOperationException("Read-only provider for PDU $this->index.");
        }
        return $this->provider;
    }

    public function __debugInfo(): array
    {
        return ['index' => $this->index, 'capabilities' => $this->cached];
    }
}
