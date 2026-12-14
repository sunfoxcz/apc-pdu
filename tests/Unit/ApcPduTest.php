<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\ConnectionException;
use Sunfox\ApcPdu\DeviceMetric as D;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\InventoryMismatchException;
use Sunfox\ApcPdu\OutletMetric as O;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\ReadBatch;
use Sunfox\ApcPdu\UnsupportedOperationException;

final class ApcPduTest extends TestCase
{
    public function testLocalSelectionAndCapabilitiesLifetime(): void
    {
        $provider = new FakeProvider(8);
        $client = ApcPduClient::fromProvider($provider);
        self::assertSame($provider->getHost(), $client->host);
        self::assertSame('test.invalid', $client->host);
        $pdu = $client->pdu(2);
        $outlet = $pdu->outlet(5);
        self::assertSame(2, $pdu->index);
        self::assertSame(2, $outlet->pduIndex);
        self::assertSame(5, $outlet->number);
        self::assertFalse($pdu->supportsWriting);
        self::assertFalse($outlet->supportsWriting);
        self::assertCount(0, $provider->reads);
        self::assertSame(0.0, $pdu->getPower());
        self::assertSame('deviceMetrics', $provider->reads[0]->operation);
        self::assertCount(1, $provider->reads);
        self::assertSame('', $outlet->getName());
        self::assertSame('capabilities', $provider->reads[1]->operation);
        self::assertCount(3, $provider->reads);
        $caps = $pdu->getCapabilities();
        self::assertSame(range(1, 8), array_keys($pdu->outlets()));
        self::assertSame($caps, $pdu->getCapabilities());
        self::assertCount(3, $provider->reads);
        $sample = $pdu->getTelemetry();
        self::assertTrue($sample->isComplete);
        self::assertSame(PowerState::Off, $sample->outlets[5]->state);
        self::assertNotSame($sample, $pdu->getTelemetry());
        $status = $outlet->getStatus();
        self::assertSame(13, $status->rowIndex);
        self::assertSame(77, $status->moduleId);
        self::assertSame(5, $status->reportedNumber);
        self::assertSame(2, $status->pduIndex);
        self::assertSame(77, $pdu->getStatus()->moduleId);
        self::assertSame(1, array_count_values(array_column($provider->reads, 'operation'))['capabilities']);
        self::assertNotSame($caps, $client->pdu(2)->getCapabilities());
        self::assertCount(8, $client->pdu()->outlets());
        self::assertSame(3, array_count_values(array_column($provider->reads, 'operation'))['capabilities']);
        $this->expectException(UnsupportedOperationException::class);
        $outlet->turnOff();
    }

    public function testCapabilitiesFailureIsNotCached(): void
    {
        $provider = new FakeProvider(4);
        $provider->respond = static fn() => throw new ConnectionException();
        $pdu = ApcPduClient::fromProvider($provider)->pdu();
        try {
            $pdu->getTelemetry(allowPartial: true);
            self::fail();
        } catch (ConnectionException) {
            self::assertCount(1, $provider->reads);
        }
        $provider->respond = null;
        self::assertCount(4, $pdu->outlets());
        self::assertCount(2, $provider->reads);
        $this->expectException(InvalidArgumentException::class);
        $pdu->outlet(5);
    }

    public function testUnavailableCountNeverGuesses(): void
    {
        $pdu = ApcPduClient::fromProvider(new FakeProvider(null))->pdu();
        $outlet = $pdu->outlet(1);
        self::assertNull($pdu->getCapabilities()->outletCount);
        $this->expectException(InvalidResponseException::class);
        $outlet->getPower();
    }

    public function testUnknownUpperBoundDiscoveredBeforeOutletRead(): void
    {
        $provider = new FakeProvider(3);
        $outlet = ApcPduClient::fromProvider($provider)->pdu()->outlet(4);
        try {
            $outlet->getStatus();
            self::fail();
        } catch (InvalidArgumentException) {
            self::assertCount(1, $provider->reads);
        }
    }

    public function testLocalValidation(): void
    {
        $provider = new FakeProvider();
        $client = ApcPduClient::fromProvider($provider);
        $pdu = $client->pdu();
        foreach (
            [
            fn() => $client->pdu(0), fn() => $client->pdu(5), fn() => $pdu->outlet(-1),
            fn() => $pdu->getMetrics([]), fn() => $pdu->getMetrics([O::Power]), // @phpstan-ignore-line
            fn() => $pdu->getOutletMetrics([D::Name]), // @phpstan-ignore-line
            fn() => $pdu->outlet(1)->getMetrics([]),
            fn() => $pdu->getTelemetry([]), fn() => $pdu->getTelemetry(["1"]), // @phpstan-ignore-line
            fn() => $pdu->getOutletMetrics([O::Name], [1, 0]), fn() => $pdu->getSnapshot(0),
            fn() => $pdu->getInventory(-1), fn() => $pdu->getOutletMetrics([O::Power], timeBudgetMs: 0),
            ] as $call
        ) {
            try {
                $call();
                self::fail();
            } catch (InvalidArgumentException) {
                self::assertCount(0, $provider->reads);
            }
        }
    }

    public function testTwoAddressesAndExplicitSelections(): void
    {
        foreach ([new FakeProvider(), new FakeProvider()] as $provider) {
            $pdu = ApcPduClient::fromProvider($provider)->pdu();
            $feeds = $pdu->getTelemetry(outlets: [2, 6, 2], includeDevice: false);
            self::assertNull($feeds->device);
            self::assertSame([2, 6], array_keys($feeds->outlets));
            self::assertCount(9, $provider->reads[1]->fields);
            $wiring = $pdu->getOutletMetrics([O::Name, O::ReportedNumber, O::Name], [6, 2, 6]);
            self::assertSame([6, 2], array_keys($wiring));
            self::assertSame(['name' => '', 'reported_number' => 6], $wiring[6]);
            self::assertCount(4, $provider->reads[2]->fields);
            self::assertSame(['current' => 0.0], $pdu->outlet(2)->getMetrics([O::Current]));
            self::assertSame(['power' => 0.0, 'energy' => 0.0], $pdu->getMetrics([D::Power, D::Energy, D::Power]));
            self::assertCount(2, $provider->reads[4]->fields);
        }
    }

    #[TestWith(['getOutletCount'])]
    #[TestWith(['getSnapshot'])]
    #[TestWith(['getStatus'])]
    #[TestWith(['getInventory'])]
    #[TestWith(['getMetrics'])]
    public function testCountMismatchInvalidatesExistingHandles(string $method): void
    {
        $provider = new FakeProvider();
        $client = ApcPduClient::fromProvider($provider);
        $pdu = $client->pdu();
        $outlet = $pdu->outlet(5);
        $caps = $pdu->getCapabilities();
        $provider->count = 12;
        try {
            $method === 'getMetrics' ? $pdu->getMetrics([D::OutletCount]) : $pdu->$method();
            self::fail();
        } catch (InventoryMismatchException $initial) {
            self::assertSame(24, $initial->expected);
            self::assertSame(12, $initial->actual);
        }
        foreach (
            [
            $pdu->getPower(...), $pdu->getCapabilities(...), $outlet->getStatus(...),
            $outlet->turnOn(...), $pdu->resetEnergy(...), $pdu->getTelemetry(...),
            ] as $call
        ) {
            try {
                $call();
                self::fail();
            } catch (InventoryMismatchException $error) {
                self::assertSame($initial, $error);
            }
        }
        self::assertCount(2, $provider->reads);
        self::assertSame(24, $caps->outletCount);
        self::assertSame(12, $client->pdu()->getCapabilities()->outletCount);
    }

    public function testInventoryNumberMismatch(): void
    {
        $provider = new FakeProvider();
        $provider->respond = static function (ReadBatch $batch, array $values) {
            if ($batch->operation === 'inventory') {
                $values[0] = 9;
            }
            return $values;
        };
        try {
            ApcPduClient::fromProvider($provider)->pdu()->getInventory();
            self::fail();
        } catch (InventoryMismatchException $error) {
            self::assertSame(1, $error->expected);
            self::assertSame(9, $error->actual);
        }
    }
}
