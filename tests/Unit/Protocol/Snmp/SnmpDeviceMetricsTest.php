<?php

declare(strict_types=1);

namespace Sunfox\ApcPdu\Tests\Unit\Protocol\Snmp;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sunfox\ApcPdu\ApcPdu;
use Sunfox\ApcPdu\DeviceMetric;
use Sunfox\ApcPdu\LoadStatus;
use Sunfox\ApcPdu\PduException;
use Sunfox\ApcPdu\PowerState;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpWritableClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpClientInterface;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV1Provider;
use Sunfox\ApcPdu\Protocol\Snmp\SnmpV3Provider;

class SnmpDeviceMetricsTest extends TestCase
{
    #[TestWith(['getV1'])]
    #[TestWith(['getV3'])]
    public function testSingleAndBatchReadsForGuestPdu(string $method): void
    {
        $base = '.1.3.6.1.4.1.318.1.1.26.4';
        $values = [
            $base . '.3.1.1.3' => '3',
            $base . '.3.1.2.3' => '42',
            $base . '.3.1.3.3' => 'STRING: ""',
            $base . '.3.1.4.3' => 'normal(2)',
            $base . '.3.1.5.3' => '139',
            $base . '.3.1.6.3' => '151',
            $base . '.3.1.7.3' => 'today',
            $base . '.3.1.8.3' => 'yesterday',
            $base . '.3.1.9.3' => '1234',
            $base . '.3.1.10.3' => 'last week',
            $base . '.3.1.16.3' => '142',
            $base . '.3.1.17.3' => '98',
            $base . '.2.1.4.3' => '24',
            $base . '.2.1.7.3' => '1',
            $base . '.1.1.7.3' => '2',
            $base . '.1.1.8.3' => '29',
            $base . '.1.1.9.3' => '33',
        ];

        $client = $this->createMock(SnmpClientInterface::class);
        $client->expects($this->exactly(17))->method($method)
            ->willReturnCallback(static function (string $oid) use ($values): string {
                $raw = $values[$oid];
                return is_numeric($raw) ? 'INTEGER: ' . $raw : $raw;
            });
        $client->expects($this->once())->method($method . 'Batch')
            ->with($this->identicalTo(array_keys($values)))
            ->willReturn(array_reverse($values));

        $pdu = new ApcPdu($method === 'getV1'
            ? new SnmpV1Provider($client)
            : new SnmpV3Provider($client, 'monitor', 'authpass', 'privpass'));

        $status = $pdu->getDeviceStatus(3);
        $this->assertSame(3, $status->moduleIndex);
        $this->assertSame(42, $status->pduIndex);
        $this->assertSame('', $status->name);
        $this->assertSame(LoadStatus::Normal, $status->loadStatus);
        $this->assertSame(1510.0, $status->peakPowerW);
        $this->assertSame('today', $status->peakPowerTimestamp);
        $this->assertSame('yesterday', $status->peakPowerStartTime);
        $this->assertSame('last week', $status->energyStartTime);
        $this->assertSame(24, $status->outletCount);
        $this->assertSame(1, $status->phaseCount);
        $this->assertSame(1420.0, $status->apparentPowerVa);
        $this->assertSame(0.98, $status->powerFactor);
        $this->assertSame(2, $status->lowLoadThreshold);
        $this->assertSame(29, $status->nearOverloadThreshold);
        $this->assertSame(33, $status->overloadRestriction);
        $this->assertSame(1390.0, $status->powerW);
        $this->assertSame(123.4, $status->energyKwh);

        $this->assertSame($status->moduleIndex, $pdu->getDevice(DeviceMetric::ModuleIndex, 3));
        $this->assertSame($status->pduIndex, $pdu->getDevice(DeviceMetric::PduIndex, 3));
        $this->assertSame($status->name, $pdu->getDevice(DeviceMetric::Name, 3));
        $this->assertSame($status->loadStatus->value, $pdu->getDevice(DeviceMetric::LoadStatus, 3));
        $this->assertSame($status->powerW, $pdu->getDevice(DeviceMetric::Power, 3));
        $this->assertSame($status->peakPowerW, $pdu->getDevice(DeviceMetric::PeakPower, 3));
        $this->assertSame($status->peakPowerTimestamp, $pdu->getDevice(DeviceMetric::PeakPowerTimestamp, 3));
        $this->assertSame($status->peakPowerStartTime, $pdu->getDevice(DeviceMetric::PeakPowerStartTime, 3));
        $this->assertSame($status->energyKwh, $pdu->getDevice(DeviceMetric::Energy, 3));
        $this->assertSame($status->energyStartTime, $pdu->getDevice(DeviceMetric::EnergyStartTime, 3));
        $this->assertSame($status->apparentPowerVa, $pdu->getDevice(DeviceMetric::ApparentPower, 3));
        $this->assertSame($status->powerFactor, $pdu->getDevice(DeviceMetric::PowerFactor, 3));
        $this->assertSame($status->outletCount, $pdu->getDevice(DeviceMetric::OutletCount, 3));
        $this->assertSame($status->phaseCount, $pdu->getDevice(DeviceMetric::PhaseCount, 3));
        $this->assertSame($status->lowLoadThreshold, $pdu->getDevice(DeviceMetric::LowLoadThreshold, 3));
        $this->assertSame($status->nearOverloadThreshold, $pdu->getDevice(DeviceMetric::NearOverloadThreshold, 3));
        $this->assertSame($status->overloadRestriction, $pdu->getDevice(DeviceMetric::OverloadRestriction, 3));
    }

    #[TestWith(['getV1'])]
    #[TestWith(['getV3'])]
    public function testUnsupportedAndTypedValuesInBatch(string $method): void
    {
        $client = $this->createMock(SnmpClientInterface::class);
        $client->method($method)->willReturn('INTEGER: -1');
        $client->method($method . 'Batch')->willReturnCallback(static function (array $oids): array {
            $base = '.1.3.6.1.4.1.318.1.1.26';
            return [
                $base . '.4.3.1.3.2' => 'STRING: "Guest"',
                $base . '.4.3.1.4.2' => 'INTEGER: notsupported(5)',
                $base . '.4.3.1.5.2' => 'INTEGER: 67',
                $base . '.4.3.1.15.2' => 'STRING: "notsupported"',
                $base . '.9.4.3.1.3.25' => 'STRING: "Server"',
                $base . '.9.4.3.1.6.25' => 'INTEGER: 12',
                $base . '.9.2.3.1.5.25' => 'on(2)',
            ] + array_fill_keys($oids, '-1');
        });

        $pdu = new ApcPdu($method === 'getV1'
            ? new SnmpV1Provider($client)
            : new SnmpV3Provider($client, 'monitor', 'authpass', 'privpass'));

        $unsupported = [
            DeviceMetric::Power,
            DeviceMetric::PeakPower,
            DeviceMetric::ApparentPower,
            DeviceMetric::Energy,
            DeviceMetric::PowerFactor,
        ];
        foreach ($unsupported as $metric) {
            $this->assertSame(-1.0, $pdu->getDevice($metric, 2), $metric->value);
        }
        $device = $pdu->getDeviceStatus(2);
        $this->assertSame('Guest', $device->name);
        $this->assertSame(LoadStatus::NotSupported, $device->loadStatus);
        $this->assertSame(-1.0, $device->powerFactor);
        $this->assertSame(-1.0, $device->apparentPowerVa);
        $this->assertSame(-1.0, $device->energyKwh);
        $this->assertSame(-1.0, $device->peakPowerW);
        $this->assertSame(-1, $device->lowLoadThreshold);
        $this->assertSame(670.0, $device->powerW);

        $outlet = $pdu->getOutlet(1, 2)->getStatus();
        $this->assertSame('Server', $outlet->name);
        $this->assertSame('notsupported', $outlet->energyStartTime);
        $this->assertSame(PowerState::On, $outlet->state);
        $this->assertSame(1.2, $outlet->currentA);
    }

    #[TestWith(['setV1'])]
    #[TestWith(['setV3'])]
    public function testUnconfirmedResetThrows(string $method): void
    {
        $client = $this->createMock(SnmpWritableClientInterface::class);
        $client->expects($this->once())->method($method)
            ->willThrowException(new PduException('No message received from host'));
        $provider = $method === 'setV1'
            ? new SnmpV1Provider($client)
            : new SnmpV3Provider($client, 'monitor', 'authpass', 'privpass');

        $this->expectException(PduException::class);
        $provider->resetDeviceEnergy(1);
    }

    public function testOutOfRangeOutletCannotAddressNextPdu(): void
    {
        $client = $this->createMock(SnmpWritableClientInterface::class);
        $client->expects($this->never())->method('setV3');
        $provider = new SnmpV3Provider($client, 'monitor', 'authpass', 'privpass');

        $this->expectException(PduException::class);
        $provider->setOutletName(1, 25, 'Invalid');
    }

    public function testMissingResponseIsAnException(): void
    {
        $client = $this->createMock(SnmpClientInterface::class);
        $client->method('getV1Batch')->willReturn([]);
        $this->expectException(PduException::class);
        (new SnmpV1Provider($client))->getDeviceMetricsBatch(1);
    }
}
