<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPduClient;
use Sunfox\ApcPdu\DeviceMetric as D;
use Sunfox\ApcPdu\InvalidResponseException;
use Sunfox\ApcPdu\InventoryMismatchException;
use Sunfox\ApcPdu\OutletMetric as O;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\ReadOptions;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpProvider;
use Sunfox\ApcPdu\Protocol\TooBigException;
use Sunfox\ApcPdu\TimeoutException;
use Sunfox\ApcPdu\WriteRejectedException;
use Sunfox\ApcPdu\WriteUnconfirmedException;

final class RequestTest extends TestCase
{
    #[TestWith([12, [6, 48, 48, 1]])]
    #[TestWith([0, [5, 17, 17, 17, 17, 17, 17]])]
    public function testTelemetryShape(int $rows, array $sizes): void
    {
        $transport = new SimulatedTransport();
        $pdu = $transport->pdu($rows, 2);
        $sample = $pdu->getTelemetry();
        self::assertSame([3, ...$sizes], $transport->sizes());
        self::assertSame(105, $transport->unique());
        self::assertSame(1, array_sum(array_column($sample->batches, 'discoveryRequests')));
        self::assertSame(count($sizes) + 1, array_sum(array_column($sample->batches, 'dataRequests')));
        self::assertSame(range(1, 24), array_keys($sample->outlets));
        self::assertSame(290.0, $sample->device->powerW);
        self::assertSame(290.0, $sample->device->apparentPowerVa);
        self::assertSame(0.29, $sample->device->powerFactor);
        self::assertSame(2.9, $sample->outlets[5]->currentA);
        self::assertSame(29.0, $sample->outlets[5]->powerW);
        self::assertSame(PowerState::Off, $sample->outlets[5]->state);
        self::assertSame('UTC', $sample->startedAt->getTimezone()->getName());
        self::assertSame('time', $sample->outletsEnergyStartTime);
        if ($rows) {
            foreach ([2 => 24, 3 => 36] as $i => $start) {
                $base = SimulatedTransport::BASE . '9.';
                self::assertSame([
                    $base . "4.3.1.7.$start", $base . "4.3.1.6.$start",
                    $base . "4.3.1.11.$start", $base . "2.3.1.5.$start",
                ], $transport->calls[$i]['roots']);
            }
        }
        $transport->clear();
        $pdu->getTelemetry();
        self::assertSame($sizes, $transport->sizes());
        self::assertSame(102, $transport->unique());
        $transport->clear();
        $pdu->getTelemetry([2, 6], false);
        self::assertSame([9], $transport->sizes());
        self::assertSame([], $transport->calls[0]['roots']);
        self::assertContains(SimulatedTransport::BASE . '4.3.1.15.2', $transport->calls[0]['oids']);
        self::assertContains(SimulatedTransport::BASE . '9.2.3.1.5.30', $transport->calls[0]['oids']);
    }

    public function testInventoryNumberMismatchBlocksFurtherRequestsOnThatInstance(): void
    {
        $transport = new SimulatedTransport();
        $transport->overrides['9.4.3.1.4.1'] = 9;
        $client = ApcPduClient::fromProvider(new SnmpProvider('test.invalid', $transport, new ReadOptions()));
        $pdu = $client->pdu();
        $existing = $pdu->outlet(1);
        try {
            $pdu->getInventory();
            self::fail('Expected an inventory mismatch.');
        } catch (InventoryMismatchException $initial) {
            self::assertSame(1, $initial->outletNumber);
            self::assertSame(1, $initial->expected);
            self::assertSame(9, $initial->actual);
        }

        $transport->clear();
        $new = $pdu->outlet(2);
        $operations = [
            fn() => $existing->setName('Server'),
            $new->turnOff(...),
            $pdu->resetEnergy(...),
            $existing->getStatus(...),
            $new->getPower(...),
            $pdu->getPower(...),
            $pdu->getCapabilities(...),
            fn() => $pdu->getTelemetry(allowPartial: true),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Expected the invalidated PDU to reject the operation.');
            } catch (InventoryMismatchException $error) {
                self::assertSame($initial, $error);
            }
        }
        self::assertSame([], $transport->calls);
        self::assertSame([], $transport->writes);

        $transport->overrides = [];
        self::assertSame(1, $client->pdu()->getInventory()->outlets[1]->reportedNumber);
    }

    public function testIdentityInventorySnapshotAndUnits(): void
    {
        $t = new SimulatedTransport();
        $pdu = $t->pdu();
        $identity = $pdu->getIdentity();
        self::assertSame('AP8653', $identity->modelNumber);
        self::assertSame('7.1.4', $identity->firmwareRevision);
        self::assertSame('pdu-serial', $identity->serialNumber);
        self::assertSame('card-serial', $identity->nmcSerialNumber);
        self::assertSame([4], $t->sizes());
        $t->clear();
        $inventory = $pdu->getInventory();
        self::assertSame([3, 28, 28, 28, 28, 28, 28], $t->sizes());
        self::assertSame(29, $inventory->outlets[1]->lowLoadThresholdW);
        self::assertSame('link', $inventory->outlets[24]->externalLink);
        $t->clear();
        $pdu->getInventory();
        self::assertSame([29, 28, 28, 28, 28, 28], $t->sizes());
        self::assertSame(169, $t->unique());
        self::assertSame([29], array_unique(array_column($t->calls, 'maxOids')));
        $t->clear();
        $snapshot = $pdu->getSnapshot();
        self::assertSame([17, ...array_fill(0, 12, 27)], $t->sizes());
        self::assertSame(330, $t->unique());
        self::assertSame(341, array_sum($t->sizes()));
        self::assertSame(2900, $snapshot->device->overloadThresholdW);
        self::assertSame('', $snapshot->device->name);
        self::assertSame(24, $snapshot->outlets[24]->reportedNumber);
        self::assertSame('time', $snapshot->outlets[24]->energyStartTime);
        $t->clear();
        $pdu->getOutletMetrics([O::Power]);
        $pdu->getOutletMetrics([O::State]);
        self::assertSame([24, 24], $t->sizes());
    }

    #[TestWith([1])]
    #[TestWith([3])]
    public function testEnergyIsDeviceCounterOnEveryPhaseCount(int $phases): void
    {
        $t = new SimulatedTransport();
        $t->overrides['4.2.1.7.2'] = $phases;
        $pdu = $t->pdu(index: 2);
        self::assertSame($phases, $pdu->getStatus()->phaseCount);
        self::assertSame(2.9, $pdu->getEnergy());
        self::assertSame([SimulatedTransport::BASE . '4.3.1.9.2'], $t->calls[1]['oids']);
        $t->overrides['4.3.1.9.2'] = -1;
        self::assertNull($pdu->getEnergy());
        self::assertNull($pdu->getMetrics([D::Energy])['energy']);
        self::assertSame([17, 1, 1, 1], $t->sizes());
    }

    public function testUnavailableMarkersAndUnknownCodes(): void
    {
        $t = new SimulatedTransport();
        $t->overrides = [
            '4.3.1.4.1' => 5, '4.3.1.7.1' => 'notsupported', '4.3.1.5.1' => 0, '4.3.1.17.1' => -1,
            '4.1.1.7.1' => -1, '9.4.3.1.3.1' => 'notsupported', '9.2.3.1.5.1' => -1,
        ];
        $pdu = $t->pdu();
        $status = $pdu->getStatus();
        self::assertNull($status->lowLoadThresholdW);
        self::assertNull($status->loadStatus);
        self::assertNull($status->powerFactor);
        self::assertNull($status->peakPowerTimestamp);
        self::assertSame(0.0, $status->powerW);
        self::assertSame('notsupported', $pdu->outlet(1)->getName());
        self::assertNull($pdu->outlet(1)->getState());
        $t->overrides['9.2.3.1.5.1'] = 7;
        $sample = $pdu->getTelemetry(allowPartial: true);
        self::assertNull($sample->outlets[1]->state);
        self::assertFalse($sample->isComplete);
        self::assertInstanceOf(InvalidResponseException::class, $sample->errors[0]->cause);
        $t->overrides['4.3.1.5.1'] = 'bad';
        $this->expectException(InvalidResponseException::class);
        $pdu->getPower();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testShortBulkDoesNotTriggerMoreOutletReads(bool $partial): void
    {
        $t = new SimulatedTransport();
        $t->respond = static fn($pairs, $n) => $n === 3 ? array_slice($pairs, 0, 52) : $pairs;
        try {
            $sample = $t->pdu(24, retries: 2)->getTelemetry(allowPartial: $partial);
        } catch (InvalidResponseException) {
            self::assertFalse($partial);
            self::assertSame([3, 6, 96], $t->sizes());
            return;
        }
        self::assertTrue($partial);
        self::assertFalse($sample->isComplete);
        self::assertSame([3, 6, 96, 1], $t->sizes());
        self::assertCount(44, $sample->errors);
        self::assertSame(29.0, $sample->outlets[13]->powerW);
        self::assertNull($sample->outlets[14]->measuredAt);
        self::assertCount(52, $sample->batches[2]->accepted);
    }

    public function testForeignInstanceEndOfViewAndConflictingDuplicate(): void
    {
        $t = new SimulatedTransport();
        $t->respond = static function ($pairs, $n) {
            if ($n === 3) {
                $pairs[0][0] .= '.99';
                $pairs[1][1] = null;
                $pairs[] = [$pairs[2][0], 193];
            }
            return $pairs;
        };
        $sample = $t->pdu(12)->getTelemetry(allowPartial: true);
        self::assertFalse($sample->isComplete);
        self::assertCount(3, $sample->errors);
        self::assertNull($sample->outlets[1]->powerW);
        self::assertNull($sample->outlets[1]->currentA);
        self::assertNull($sample->outlets[1]->energyKwh);
        self::assertSame(PowerState::Off, $sample->outlets[1]->state);
        self::assertSame($sample->batches[2]->measuredAt, $sample->outlets[1]->measuredAt);
        self::assertSame([3, 6, 48, 48, 1], $t->sizes());
    }

    #[TestWith(['getInventory', [3, 28]])]
    #[TestWith(['getSnapshot', [3, 17, 27]])]
    public function testTooBigDoesNotSplitOrRepeatTheRequest(string $method, array $sizes): void
    {
        $t = new SimulatedTransport();
        $pdu = $t->pdu(retries: 3);
        $t->respond = static fn($pairs) => count($pairs) > 20 ? throw new TooBigException() : $pairs;
        try {
            $pdu->$method();
            self::fail('Expected tooBig.');
        } catch (TooBigException) {
            self::assertSame($sizes, $t->sizes());
        }
    }

    public function testPartialTelemetryKeepsOtherBatchesAfterTooBig(): void
    {
        $t = new SimulatedTransport();
        $t->respond = static fn($pairs, $n) => $n === 3 ? throw new TooBigException() : $pairs;
        $sample = $t->pdu(12, retries: 3)->getTelemetry(allowPartial: true);
        self::assertFalse($sample->isComplete);
        self::assertSame([3, 6, 48, 48, 1], $t->sizes());
        self::assertCount(48, $sample->errors);
        self::assertInstanceOf(TooBigException::class, $sample->errors[0]->cause);
        self::assertNull($sample->outlets[1]->powerW);
        self::assertSame(29.0, $sample->outlets[13]->powerW);
    }

    #[TestWith(['getInventory', 7])]
    #[TestWith(['getSnapshot', 14])]
    public function testObservedLongStringsReduceLaterBatches(string $method, int $normal): void
    {
        $t = new SimulatedTransport();
        $t->overrides['9.4.3.1.3.1'] = str_repeat('N', 150);
        $t->overrides['9.4.3.1.13.1'] = str_repeat('L', 250);
        $reading = $t->pdu()->$method();
        self::assertSame(250, strlen($reading->outlets[1]->externalLink));
        self::assertCount(24, $reading->outlets);
        self::assertGreaterThan($normal, count($t->calls));
    }

    public function testWritesAreBoundToSelectedDeviceAndOutlet(): void
    {
        $t = new SimulatedTransport();
        $pdu = $t->pdu(index: 2);
        $outlet = $pdu->outlet(5);
        self::assertTrue($pdu->supportsWriting && $outlet->supportsWriting);
        $pdu->resetEnergy();
        $pdu->resetPeakPower();
        $pdu->resetOutletsEnergy();
        $pdu->resetOutletsPeakPower();
        $outlet->turnOn();
        $outlet->turnOff();
        $outlet->reboot();
        $outlet->setName('a');
        $outlet->setExternalLink('link');
        $outlet->setLowLoadThreshold(0);
        $outlet->setNearOverloadThreshold(90);
        $outlet->setOverloadThreshold(100);
        self::assertSame([
            ['4.1.1.11.2', 2], ['4.1.1.10.2', 2], ['4.1.1.12.2', 2], ['4.1.1.13.2', 2],
            ['9.2.4.1.5.29', 1], ['9.2.4.1.5.29', 2], ['9.2.4.1.5.29', 3],
            ['9.4.1.1.3.29', 'a'], ['9.4.1.1.8.29', 'link'],
            ['9.4.1.1.5.29', 0], ['9.4.1.1.6.29', 90], ['9.4.1.1.7.29', 100],
        ], $t->writes);
        self::assertSame([3], $t->sizes());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNoWriteRetry(bool $rejected): void
    {
        $t = new SimulatedTransport();
        $t->failure = $rejected ? new WriteRejectedException() : new TimeoutException();
        try {
            $t->pdu(retries: 3)->outlet(1)->reboot();
            self::fail();
        } catch (WriteRejectedException | WriteUnconfirmedException $e) {
            self::assertSame($rejected, $e instanceof WriteRejectedException);
            self::assertSame($t->failure, $e->getPrevious());
            self::assertCount(1, $t->writes);
        }
    }

    public function testKnownMixedChainBlocksGuestOutletReadsAndWrites(): void
    {
        $transport = new SimulatedTransport();
        $transport->overrides['4.2.1.4.1'] = 12;
        $client = ApcPduClient::fromProvider(new SnmpProvider('test.invalid', $transport, new ReadOptions()));
        $guest = $client->pdu(2);
        $outlet = $guest->outlet(5);
        $guest->getCapabilities();
        self::assertSame(12, $client->pdu()->getOutletCount());
        self::assertSame([3, 1], $transport->sizes());
        $transport->clear();

        $operations = [
            $outlet->getPower(...),
            $outlet->getState(...),
            $guest->getInventory(...),
            $outlet->turnOff(...),
        ];
        foreach ($operations as $call) {
            try {
                $call();
                self::fail('Expected an ambiguous outlet address.');
            } catch (InvalidResponseException) {
                self::assertSame([], $transport->calls);
                self::assertSame([], $transport->writes);
            }
        }

        self::assertSame(290.0, $guest->getPower());
        self::assertSame(['energy_start_time' => 'time'], $outlet->getMetrics([O::EnergyStartTime]));
        self::assertSame([1, 1], $transport->sizes());
    }

    #[TestWith([0])]
    #[TestWith([12])]
    public function testPartialTelemetryRejectsMixedChainBeforeOutletRequests(int $bulkRows): void
    {
        $transport = new SimulatedTransport();
        $transport->overrides['4.2.1.4.1'] = 12;
        $provider = new SnmpProvider('test.invalid', $transport, new ReadOptions(bulkRows: $bulkRows));
        $client = ApcPduClient::fromProvider($provider);
        $client->pdu()->getOutletCount();
        $guest = $client->pdu(2);
        $guest->getCapabilities();
        $transport->clear();
        try {
            $guest->getTelemetry(allowPartial: true);
            self::fail('Partial telemetry must reject ambiguous outlet addresses.');
        } catch (InvalidResponseException) {
            self::assertSame([$bulkRows ? 6 : 5], $transport->sizes());
            self::assertSame([], $transport->calls[0]['roots']);
            foreach ($transport->calls[0]['oids'] as $oid) {
                self::assertStringStartsWith(SimulatedTransport::BASE . '4.3.1.', $oid);
            }
        }
    }

    public function testMatchingEarlierRowsKeepGuestIndexDespiteDifferentLaterRow(): void
    {
        $transport = new SimulatedTransport();
        $transport->overrides['4.2.1.4.3'] = 12;
        $client = ApcPduClient::fromProvider(new SnmpProvider('test.invalid', $transport, new ReadOptions()));
        $client->pdu(1)->getOutletCount();
        $client->pdu(3)->getOutletCount();
        $outlet = $client->pdu(2)->outlet(5);
        self::assertSame(29.0, $outlet->getPower());
        $outlet->turnOff();
        self::assertSame([1, 1, 3, 1], $transport->sizes());
        self::assertSame([SimulatedTransport::BASE . '9.4.3.1.7.29'], $transport->calls[3]['oids']);
        self::assertSame([['9.2.4.1.5.29', 2]], $transport->writes);
    }

    public function testAmbiguousSwitchRowPreventsSet(): void
    {
        $t = new SimulatedTransport();
        $t->overrides['4.2.1.5.1'] = 12;
        try {
            $t->pdu()->outlet(5)->turnOn();
            self::fail();
        } catch (InvalidResponseException) {
            self::assertSame([], $t->writes);
        }
    }
}
